<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\FranchiseStaff;
use App\Models\FranchiseStaffPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Franchises: an owner account (created by the admin) whose staff make cards.
 *
 * A franchise's cards are stored as agent cards owned by the franchise owner, so the admin's card
 * limit, pricing and finance reports apply unchanged. On top of that each card records who made it
 * (created_by_id) and that person's commission (staff_commission), which the owner decides per
 * staff member and pays out themselves.
 */
class FranchiseService
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly AgentCardService $cards,
    ) {
    }

    // ── Admin: franchises ────────────────────────────────────────────────────

    /** @param array{search?: string, status?: string, per_page?: int} $filters */
    public function listFranchises(array $filters = []): LengthAwarePaginator
    {
        $page = $this->agents->listAgents($filters, UserRole::Franchise);
        $page->getCollection()->loadCount([
            'franchiseStaffUsers as staff_count',
            'agentCards as cards_count',
        ]);
        $billing = app(FranchiseBillingService::class)->summaries($page->getCollection());
        $page->getCollection()->each(fn (User $f) => $f->setAttribute('billing', $billing[$f->id] ?? null));

        return $page;
    }

    public function createFranchise(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $owner = $this->agents->createAgent($data, UserRole::Franchise);
            $this->syncFeeSale($owner);

            return $owner;
        });
    }

    /**
     * The one-time franchise fee is billed once as an `is_fee` package purchase. It is not admin
     * revenue until the franchise pays (see FranchiseBillingService::record).
     */
    public function syncFeeSale(User $owner): void
    {
        app(FranchisePackageService::class)->syncFee($owner);
    }

    public function findFranchise(string $id): User
    {
        return User::where('role', UserRole::Franchise)->findOrFail($id);
    }

    /** Admin view of one franchise: account, limits, money and each staff member's numbers. */
    public function franchiseDetail(User $owner): array
    {
        $owner->load(['agentQuota', 'commissionConfig']);

        return [
            'franchise' => $owner,
            'performance' => $this->agents->getAgentPerformance($owner),
            'billing' => app(FranchiseBillingService::class)->summary($owner),
            'staff' => $this->staffSummaries($owner),
        ];
    }

    /** Soft-deletes the franchise, its staff accounts and their settings (application-managed cascade). */
    public function deleteFranchise(User $owner): void
    {
        DB::transaction(function () use ($owner) {
            foreach ($owner->franchiseStaffUsers()->get() as $staff) {
                $this->removeStaffAccount($staff);
            }
            FranchiseStaffPayment::where('franchise_id', $owner->id)->delete();
            \App\Models\FranchisePlan::where('franchise_id', $owner->id)->delete();
            \App\Models\FranchiseCashHandover::where('franchise_id', $owner->id)->delete();
            \App\Models\FranchiseCardRenewal::where('franchise_id', $owner->id)->delete();
            \App\Models\FranchisePayment::where('franchise_id', $owner->id)->delete();
            // Money already received stays in admin revenue (admin_sales); open bills and plans go.
            \App\Models\FranchisePackagePurchase::where('franchise_id', $owner->id)->delete();
            \App\Models\FranchiseCardPlan::where('franchise_id', $owner->id)->delete();
            $this->agents->deleteAgent($owner);
        });
    }

    // ── Who is asking ────────────────────────────────────────────────────────

    public static function isOwner(User $actor): bool
    {
        return self::roleOf($actor) === UserRole::Franchise;
    }

    public static function roleOf(User $user): ?UserRole
    {
        return $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);
    }

    /**
     * Cards this person may see: the owner sees every card of the franchise, a staff member only
     * the cards they made.
     */
    public function cardScope(User $owner, User $actor): Builder
    {
        $query = AgentCard::query()->where('agent_cards.agent_id', $owner->id);
        if (! self::isOwner($actor)) {
            $query->where('agent_cards.created_by_id', $actor->id);
        }

        return $query;
    }

    public function findCard(User $owner, User $actor, string $id): AgentCard
    {
        return $this->cardScope($owner, $actor)->findOrFail($id);
    }

    // ── Cards ────────────────────────────────────────────────────────────────

    /** @param array{search?: string, status?: string, created_by?: string, per_page?: int} $filters */
    public function listCards(User $owner, User $actor, array $filters = []): LengthAwarePaginator
    {
        $query = $this->cardScope($owner, $actor)->with(['profile', 'customerUser:id,expires_at,validity_label', 'createdBy' => fn ($q) => $q->withTrashed()->select('id', 'name', 'role')]);

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('card_name', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['created_by']) && self::isOwner($actor)) {
            $query->where('created_by_id', $filters['created_by']);
        }

        return $query->orderByDesc('created_at')->paginate(min(100, (int) ($filters['per_page'] ?? 15)));
    }

    /**
     * Creates a customer card from the franchise's card credits and files it under the person who
     * made it, with their commission worked out from the rule the owner set.
     */
    public function createCard(User $owner, User $actor, array $data): AgentCard
    {
        // Who took the order: a staff member is always credited themselves; the owner may credit
        // the order to one of their staff ("Order taken by"). Checked before any credit is used.
        // A card is sold on the franchise's own plan (its price) or on an admin plan (expiry only).
        $ownPlan = null;
        if (! empty($data['franchise_plan_id'])) {
            $ownPlan = app(FranchiseCardPlanService::class)->usablePlan($owner, (string) $data['franchise_plan_id']);
            unset($data['validity_plan_id']);
        } elseif (! empty($data['validity_plan_id'])) {
            app(FranchisePlanService::class)->allowedPlan($owner, (string) $data['validity_plan_id']);
        }

        $creditTo = $actor;
        if (self::isOwner($actor) && ! empty($data['taken_by_id'])) {
            $creditTo = $this->orderTaker($owner, (string) $data['taken_by_id']);
        }

        return DB::transaction(function () use ($owner, $creditTo, $data, $ownPlan) {
            $card = $this->cards->createCard($owner, $data);

            // The franchise's own price is what the customer pays, unless an amount was sent. An
            // amount sent empty (null) means "not paid yet" and stays empty.
            $sale = array_key_exists('sale_amount', $data)
                ? ($data['sale_amount'] === null || $data['sale_amount'] === '' ? null : round((float) $data['sale_amount'], 2))
                : ($ownPlan ? round((float) $ownPlan->price, 2) : null);
            $commission = $this->commissionFor($owner, $creditTo, $sale);

            $card->forceFill([
                'created_by_id' => $creditTo->id,
                'sale_amount' => $sale,
                'staff_commission' => $commission,
                'franchise_card_plan_id' => $ownPlan?->id,
                'plan_label' => $ownPlan?->name,
            ])->save();

            if ($ownPlan) {
                User::whereKey($card->customer_user_id)->first()?->forceFill([
                    'expires_at' => now()->addMonths((int) $ownPlan->months),
                    'validity_months' => (int) $ownPlan->months,
                    'validity_label' => $ownPlan->name,
                    'plan_price_paid' => $sale,
                ])->save();
            }

            return $card->fresh(['profile', 'customerUser:id,expires_at,validity_label', 'createdBy:id,name,role']);
        });
    }

    /**
     * Renew a card with one of the franchise's plans and record what the customer paid. Renewal
     * money is the franchise's in full: no staff commission and nothing to Tapwo. When a staff
     * member renews, the whole amount is added to the cash they hand over.
     */
    public function renewCard(User $owner, User $actor, AgentCard $card, \App\Models\ValidityPlan|\App\Models\FranchiseCardPlan $plan, ?float $amount = null): \Illuminate\Support\Carbon
    {
        return DB::transaction(function () use ($owner, $actor, $card, $plan, $amount) {
            $customer = User::findOrFail($card->customer_user_id);
            $price = round($amount ?? (float) $plan->price, 2);
            $expiry = app(CardExpiryService::class);
            $expiresAt = $plan instanceof \App\Models\ValidityPlan
                ? $expiry->renew($customer, $plan)
                : $expiry->renewFor($customer, (int) $plan->months, $plan->name, $price);

            \App\Models\FranchiseCardRenewal::create([
                'franchise_id' => $owner->id,
                'agent_card_id' => $card->id,
                'renewed_by_id' => $actor->id,
                'validity_plan_id' => $plan instanceof \App\Models\ValidityPlan ? $plan->id : null,
                'plan_label' => $plan->name,
                'amount' => $price,
                'renewed_on' => now()->toDateString(),
            ]);

            return $expiresAt;
        });
    }

    /** Renewal money per person who renewed: [user_id => amount]. */
    public function renewalTotals(User $owner): array
    {
        return \App\Models\FranchiseCardRenewal::where('franchise_id', $owner->id)
            ->selectRaw('renewed_by_id, COALESCE(SUM(amount), 0) as total')
            ->groupBy('renewed_by_id')
            ->pluck('total', 'renewed_by_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** Card details anyone with access may change; the owner may also correct the money fields. */
    public function updateCard(AgentCard $card, User $actor, array $data): AgentCard
    {
        $this->cards->updateCard($card, $data);

        // Staff: may fill in the amount collected on their own card once, when it was left empty
        // (their commission is worked out again for a percentage rule). Changing it later is the owner's job.
        if (! self::isOwner($actor) && $card->sale_amount === null && isset($data['sale_amount']) && $data['sale_amount'] !== '') {
            $sale = round((float) $data['sale_amount'], 2);
            $owner = User::findOrFail($card->agent_id);
            $card->forceFill(['sale_amount' => $sale, 'staff_commission' => $this->commissionFor($owner, $actor, $sale)])->save();
        }

        if (self::isOwner($actor)) {
            $money = [];
            if (array_key_exists('sale_amount', $data)) {
                $money['sale_amount'] = $data['sale_amount'] === null || $data['sale_amount'] === '' ? null : round((float) $data['sale_amount'], 2);
            }
            // Re-assign the order: the new person's commission is worked out again unless the
            // owner also typed an amount.
            if (! empty($data['taken_by_id']) && $data['taken_by_id'] !== $card->created_by_id) {
                $owner = User::findOrFail($card->agent_id);
                $creditTo = $this->orderTaker($owner, (string) $data['taken_by_id']);
                $money['created_by_id'] = $creditTo->id;
                if (! array_key_exists('staff_commission', $data) || $data['staff_commission'] === null) {
                    $sale = array_key_exists('sale_amount', $money) ? $money['sale_amount'] : ($card->sale_amount !== null ? (float) $card->sale_amount : null);
                    $money['staff_commission'] = $this->commissionFor($owner, $creditTo, $sale);
                }
            }
            if (array_key_exists('staff_commission', $data) && $data['staff_commission'] !== null) {
                $money['staff_commission'] = round((float) $data['staff_commission'], 2);
            }
            if ($money) {
                $card->forceFill($money)->save();
            }
        }

        return $card->fresh(['profile', 'createdBy:id,name,role']);
    }

    /** The owner or one of their active staff; anything else is a validation error. */
    private function orderTaker(User $owner, string $id): User
    {
        if ($id === $owner->id) {
            return $owner;
        }
        $staff = User::where('role', UserRole::FranchiseStaff)->where('franchise_id', $owner->id)
            ->where('status', UserStatus::Active)->find($id);
        if (! $staff) {
            throw \Illuminate\Validation\ValidationException::withMessages(['taken_by_id' => ['Pick yourself or an active staff member.']]);
        }

        return $staff;
    }

    /** Commission for one card credited to $person (the owner earns none). */
    private function commissionFor(User $owner, User $person, ?float $sale): float
    {
        if ($person->id === $owner->id) {
            return 0.0;
        }
        $settings = FranchiseStaff::where('user_id', $person->id)->where('franchise_id', $owner->id)->first();

        return $settings?->commissionFor($sale) ?? 0.0;
    }

    // ── Staff (owner only) ───────────────────────────────────────────────────

    /** $withRemoved: also removed staff (to settle cash they still hold or commission they are owed). */
    public function findStaff(User $owner, string $staffId, bool $withRemoved = false): User
    {
        return User::where('role', UserRole::FranchiseStaff)->where('franchise_id', $owner->id)
            ->when($withRemoved, fn ($q) => $q->withTrashed())
            ->findOrFail($staffId);
    }

    /**
     * Every staff member with their numbers: cards made, commission earned, paid and still owed.
     *
     * @return list<array<string, mixed>>
     */
    public function staffSummaries(User $owner): array
    {
        // Removed staff stay listed (marked removed) while they still hold franchise cash or are owed commission.
        $staff = User::withTrashed()
            ->where('role', UserRole::FranchiseStaff)
            ->where('franchise_id', $owner->id)
            ->with(['staffSettings' => fn ($q) => $q->withTrashed()])
            ->orderBy('name')
            ->get();

        $cardStats = AgentCard::where('agent_id', $owner->id)
            ->whereNotNull('created_by_id')
            ->selectRaw("created_by_id, COUNT(*) as cards, SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_cards, COALESCE(SUM(staff_commission), 0) as earned, COALESCE(SUM(sale_amount), 0) as sales, MAX(created_at) as last_card_at")
            ->groupBy('created_by_id')
            ->get()
            ->keyBy('created_by_id');

        $paid = FranchiseStaffPayment::where('franchise_id', $owner->id)
            ->selectRaw('staff_id, COALESCE(SUM(amount), 0) as paid')
            ->groupBy('staff_id')
            ->pluck('paid', 'staff_id');

        $handovers = app(FranchiseCashService::class)->totalsByStaff($owner);
        $renewals = $this->renewalTotals($owner);

        return $staff->map(function (User $s) use ($cardStats, $paid, $handovers, $renewals) {
            $stats = $cardStats->get($s->id);
            $earned = (float) ($stats->earned ?? 0);
            $paidAmount = (float) ($paid[$s->id] ?? 0);
            $sales = (float) ($stats->sales ?? 0);
            $handedOver = (float) ($handovers[$s->id]['confirmed'] ?? 0);
            $renewed = (float) ($renewals[$s->id] ?? 0);
            // Collected (cards + renewals) − commission kept − cash handed over (confirmed) + commission
            // paid out by the owner. Renewals carry no commission: all of it goes to the owner.
            $cashDue = round($sales + $renewed - $earned - $handedOver + $paidAmount, 2);

            return [
                'id' => $s->id,
                'name' => $s->name,
                'removed' => $s->trashed(),
                // A removed login's email carries a "deleted_<time>_" prefix; show the real one.
                'email' => preg_replace('/^deleted_\d+_/', '', (string) $s->email),
                'mobile' => $s->mobile,
                'status' => $s->status instanceof UserStatus ? $s->status->value : $s->status,
                'commission_type' => $s->staffSettings?->commission_type ?? 'fixed',
                'commission_value' => (float) ($s->staffSettings?->commission_value ?? 0),
                'cards' => (int) ($stats->cards ?? 0),
                'active_cards' => (int) ($stats->active_cards ?? 0),
                'sales' => (float) ($stats->sales ?? 0),
                'earned' => $earned,
                'paid' => $paidAmount,
                'balance' => round($earned - $paidAmount, 2),
                'renewals' => $renewed,
                'to_hand_over' => round($sales + $renewed - $earned, 2),
                'handed_over' => $handedOver,
                'pending_handover' => (float) ($handovers[$s->id]['pending'] ?? 0),
                // > 0: the staff member still holds this much franchise money; < 0: the franchise owes them.
                'cash_due' => $cashDue,
                // Raw aggregate (no timezone in the string) — send it as ISO-8601 like other dates.
                'last_card_at' => ! empty($stats->last_card_at) ? \Illuminate\Support\Carbon::parse($stats->last_card_at, config('app.timezone'))->toIso8601String() : null,
                'created_at' => $s->created_at,
            ];
        })->filter(fn (array $row) => ! $row['removed'] || abs($row['cash_due']) > 0.009)->values()->all();
    }

    public function createStaff(User $owner, array $data): User
    {
        return DB::transaction(function () use ($owner, $data) {
            // forceCreate: email_verified_at is not mass-assignable; owner-created staff start verified.
            $staff = User::forceCreate([
                'name' => $data['name'],
                'email' => strtolower(trim($data['email'])),
                'mobile' => ! empty($data['mobile']) ? trim($data['mobile']) : null,
                'password' => Hash::make($data['password']),
                'role' => UserRole::FranchiseStaff,
                'status' => UserStatus::Active,
                'franchise_id' => $owner->id,
                'email_verified_at' => now(),
            ]);

            FranchiseStaff::create([
                'franchise_id' => $owner->id,
                'user_id' => $staff->id,
                'commission_type' => $data['commission_type'] ?? 'fixed',
                'commission_value' => $data['commission_value'] ?? 0,
            ]);

            return $staff->load('staffSettings');
        });
    }

    /** Changing the commission rule applies to cards made from now on; past cards keep their amount. */
    public function updateStaff(User $staff, array $data): User
    {
        return DB::transaction(function () use ($staff, $data) {
            $fields = [];
            foreach (['name', 'email', 'mobile'] as $field) {
                if (array_key_exists($field, $data)) {
                    $fields[$field] = $field === 'email' ? strtolower(trim((string) $data[$field])) : $data[$field];
                }
            }
            if (isset($data['status'])) {
                $fields['status'] = UserStatus::from($data['status']);
            }
            if (! empty($data['password'])) {
                $fields['password'] = Hash::make($data['password']);
            }
            if ($fields) {
                $staff->update($fields);
            }

            if (isset($data['commission_type']) || isset($data['commission_value'])) {
                $settings = FranchiseStaff::firstOrNew(['user_id' => $staff->id], ['franchise_id' => $staff->franchise_id]);
                if (isset($data['commission_type'])) {
                    $settings->commission_type = $data['commission_type'];
                }
                if (isset($data['commission_value'])) {
                    $settings->commission_value = $data['commission_value'];
                }
                $settings->save();
            }

            return $staff->fresh('staffSettings');
        });
    }

    /** Removes a staff login. Their cards stay with the franchise and keep showing who made them. */
    public function deleteStaff(User $staff): void
    {
        DB::transaction(fn () => $this->removeStaffAccount($staff));
    }

    private function removeStaffAccount(User $staff): void
    {
        FranchiseStaff::where('user_id', $staff->id)->delete();
        // Free the email for re-use (same as deleting an agent).
        $staff->email = 'deleted_'.time().'_'.$staff->email;
        $staff->save();
        $staff->delete();
    }

    /**
     * Owner "Impersonate": sign the browser in as one of the owner's active staff to see their
     * panel. The owner is kept in the session (impersonator_franchise_owner_id) and restored by
     * "Back to owner" (POST /auth/stop-impersonation).
     */
    public function impersonateStaff(User $owner, User $staff): void
    {
        $request = request();
        $active = $staff->status instanceof UserStatus ? $staff->status->isActive() : $staff->status === 'active';
        if (! $active) {
            throw \Illuminate\Validation\ValidationException::withMessages(['staff' => ['This staff member is suspended. Turn them on first.']]);
        }
        if ($request->hasSession() && ($request->session()->has('impersonator_agent_id') || $request->session()->has('impersonator_franchise_owner_id'))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['staff' => ['Go back to your own panel first.']]);
        }

        // A request still running on the old session must not bring it back after the switch.
        \App\Http\Middleware\IgnoreRetiredSession::retire($request->hasSession() ? $request->session()->getId() : null);
        \Illuminate\Support\Facades\Auth::guard('web')->login($staff);
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put('impersonator_franchise_owner_id', $owner->id);
            $request->session()->put('impersonator_franchise_owner_name', $owner->name);
            $request->session()->put('impersonated_at', now()->toIso8601String());
            $request->session()->save();
        }

        try {
            \App\Models\AccountSecurityEvent::create([
                'user_id' => $staff->id,
                'event_type' => \App\Enums\AccountSecurityEventType::LoginSuccess,
                'metadata' => ['action' => 'franchise_owner_impersonate', 'owner_id' => $owner->id],
                'ip_hash' => hash_hmac('sha256', (string) $request->ip(), config('app.key', 'Digicardo-salt')),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    // ── Staff payouts ────────────────────────────────────────────────────────

    public function recordPayment(User $owner, User $staff, array $data): FranchiseStaffPayment
    {
        return FranchiseStaffPayment::create([
            'franchise_id' => $owner->id,
            'staff_id' => $staff->id,
            'amount' => round((float) $data['amount'], 2),
            'method' => $data['method'] ?? null,
            'note' => $data['note'] ?? null,
            'paid_on' => $data['paid_on'] ?? now()->toDateString(),
        ]);
    }

    public function listPayments(User $owner, ?string $staffId = null): LengthAwarePaginator
    {
        return FranchiseStaffPayment::where('franchise_id', $owner->id)
            ->when($staffId, fn ($q) => $q->where('staff_id', $staffId))
            ->with(['staff' => fn ($q) => $q->withTrashed()->select('id', 'name')])
            ->orderByDesc('paid_on')
            ->orderByDesc('created_at')
            ->paginate(25);
    }

    // ── Dashboards ───────────────────────────────────────────────────────────

    public function dashboard(User $owner, User $actor): array
    {
        $isOwner = self::isOwner($actor);
        $scope = fn () => $this->cardScope($owner, $actor);
        $quota = $owner->agentQuota()->first();

        $data = [
            'is_owner' => $isOwner,
            'total_cards' => $scope()->count(),
            'active_cards' => $scope()->where('status', 'active')->count(),
            'cards_this_month' => $scope()->where('created_at', '>=', now()->startOfMonth())->count(),
            'total_sales' => (float) $scope()->sum('sale_amount'),
            'card_limit' => $quota?->card_limit ?? 0,
            'cards_used' => $quota?->cards_used ?? 0,
            'remaining_credits' => $quota?->remainingCredits() ?? 0,
            'recent_cards' => $scope()->with(['profile:id,username', 'createdBy' => fn ($q) => $q->withTrashed()->select('id', 'name')])
                ->orderByDesc('created_at')->limit(8)->get(),
        ];

        if ($isOwner) {
            $staff = $this->staffSummaries($owner);
            $data['staff'] = $staff;
            $data['staff_count'] = count($staff);
            // Staff keep their commission out of the cash they collect, so what the owner still owes is
            // only where commission exceeds the cash (cash_due < 0); positive cash_due is money to collect.
            $data['commission_owed'] = round(array_sum(array_map(fn ($s) => max(0, -$s['cash_due']), $staff)), 2);
            $data['cash_with_staff'] = round(array_sum(array_map(fn ($s) => max(0, $s['cash_due']), $staff)), 2);
            $data['pending_handovers'] = app(FranchiseCashService::class)->pendingCount($owner);
            // Franchise earnings: what customers paid, less staff commission and what the franchise
            // pays Tapwo per card (agent_cards.revenue = the admin's card price).
            $collected = (float) $scope()->sum('sale_amount');
            $commission = (float) $scope()->sum('staff_commission');
            $digicardo = (float) $scope()->sum('revenue');
            // Renewals are franchise money in full (no commission, nothing to Tapwo).
            $renewals = (float) \App\Models\FranchiseCardRenewal::where('franchise_id', $owner->id)->sum('amount');
            $renewalsMonth = (float) \App\Models\FranchiseCardRenewal::where('franchise_id', $owner->id)->where('renewed_on', '>=', now()->startOfMonth()->toDateString())->sum('amount');
            // What the franchise owes Tapwo for packages (and the old one-time fee), and what it has paid.
            $billing = app(FranchiseBillingService::class)->summary($owner);
            $packageExpense = (float) $billing['fee'];
            $gross = $collected + $renewals - $packageExpense - $digicardo;
            $data['earnings'] = [
                // Franchise revenue: money from its own customers only.
                'collected' => round($collected, 2),
                'renewals' => round($renewals, 2),
                'card_sales' => round($collected + $renewals, 2),
                'cards_sold' => $scope()->whereNotNull('sale_amount')->count(),
                // Cards made without an amount recorded: the customer payment is still to be entered.
                'cards_without_amount' => $scope()->whereNull('sale_amount')->count(),
                // Franchise expenses: package purchases (never counted as sales) and per-card charges.
                'package_expense' => round($packageExpense, 2),
                'digicardo_cost' => round($digicardo, 2),
                'paid_to_admin' => round((float) $billing['received'], 2),
                'due_to_admin' => round(max(0, (float) $billing['due']), 2),
                'gross_profit' => round($gross, 2),
                'staff_commission' => round($commission, 2),
                'net' => round($gross - $commission, 2),
                'this_month_collected' => round((float) $scope()->where('created_at', '>=', now()->startOfMonth())->sum('sale_amount') + $renewalsMonth, 2),
            ];
            // Typical price of one card: the average it has sold at, else the average of its active
            // plans. Used to show what the remaining credits can earn ("motivation", not a figure owed).
            $sold = $data['earnings']['cards_sold'];
            $typical = $sold > 0
                ? $collected / $sold
                : (float) \App\Models\FranchiseCardPlan::where('franchise_id', $owner->id)->where('is_active', true)->avg('price');
            $data['earnings']['typical_card_price'] = round($typical, 2);
            $data['earnings']['credits_potential'] = round($typical * (int) ($quota?->remainingCredits() ?? 0), 2);
            $data['packages'] = app(FranchisePackageService::class)->purchases($owner)
                ->map(fn ($p) => $p->only(['id', 'name', 'price', 'card_credits', 'is_fee', 'purchased_on']))->values();
        } else {
            $earned = (float) $scope()->sum('staff_commission');
            $paid = (float) FranchiseStaffPayment::where('franchise_id', $owner->id)->where('staff_id', $actor->id)->sum('amount');
            $settings = FranchiseStaff::where('user_id', $actor->id)->first();
            $collected = (float) $scope()->sum('sale_amount');
            $hand = app(FranchiseCashService::class)->totalsByStaff($owner)[$actor->id] ?? [];
            $renewed = (float) ($this->renewalTotals($owner)[$actor->id] ?? 0);
            $data['my_commission'] = [
                'commission_type' => $settings?->commission_type ?? 'fixed',
                'commission_value' => (float) ($settings?->commission_value ?? 0),
                'earned' => $earned,
                'paid' => $paid,
                'balance' => round($earned - $paid, 2),
                'collected' => $collected,
                'renewals' => $renewed,
                'to_hand_over' => round($collected + $renewed - $earned, 2),
                'handed_over' => (float) ($hand['confirmed'] ?? 0),
                'pending_handover' => (float) ($hand['pending'] ?? 0),
                'cash_due' => round($collected + $renewed - $earned - (float) ($hand['confirmed'] ?? 0) + $paid, 2),
            ];
        }

        return $data;
    }
}
