<?php

namespace App\Services;

use App\Enums\AccountSecurityEventType;
use App\Enums\ModerationActionType;
use App\Enums\SessionRevocationReason;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AccountSecurityEvent;
use App\Models\AdminAuditLog;
use App\Models\AdminSale;
use App\Models\ModerationAction;
use App\Models\User;
use App\Models\ValidityPlan;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AdminUserService
{
    /** Accounts label for an Admin Direct Card sold without a validity plan. */
    public const CARD_SALE_LABEL = 'Card sale';

    public function __construct(
        protected AdminAuditService $auditService,
        protected ModerationActionService $moderationService,
        protected AccountSessionService $sessionService,
        protected NotificationService $notificationService
    ) {
    }

    /**
     * List users with search, filtering, and safe sorting.
     *
     * @param array<string, mixed> $filters
     * @param int $page
     * @param int $perPage
     * @param string $sortBy
     * @param string $sortDir
     * @return LengthAwarePaginator
     */
    public function listUsers(
        array $filters = [],
        int $page = 1,
        int $perPage = 15,
        string $sortBy = 'created_at',
        string $sortDir = 'desc'
    ): LengthAwarePaginator {
        $allowedSorts = ['created_at', 'name', 'email', 'status', 'role'];
        $sortColumn = in_array($sortBy, $allowedSorts, true) ? $sortBy : 'created_at';
        $direction = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        $query = User::with(['profile:id,user_id,username,display_name,is_public,moderation_status'])
            ->withCount(['accountSessions as active_sessions_count' => fn($q) => $q->whereNull('revoked_at')])
            ->select('users.*');

        // Search
        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('id', $search);
            });
        }
        if (!empty($filters['role']))
            $query->where('role', $filters['role']);
        if (($filters['made_by'] ?? null) === 'admin') {
            $query->where('role', UserRole::User->value)->whereNull('agent_id');
        }
        if (!empty($filters['status']))
            $query->where('status', $filters['status']);
        if (!empty($filters['expiry'])) {
            if ($filters['expiry'] === 'expired') {
                $query->where('expires_at', '<', now());
            } elseif ($filters['expiry'] === 'expiring_soon') {
                $query->whereBetween('expires_at', [now(), now()->addDays(7)]);
            }
        }
        if (isset($filters['email_verified'])) {
            if ($filters['email_verified'] === 'true')
                $query->whereNotNull('email_verified_at');
            if ($filters['email_verified'] === 'false')
                $query->whereNull('email_verified_at');
        }

        return $query->orderBy($sortColumn, $direction)->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Get rich user details for administrative review.
     *
     * @param string $id
     * @return array<string, mixed>
     * @throws NotFoundHttpException
     */
    public function getUserDetails(string $id): array
    {
        $user = User::with([
            'profile.domains',
            'profile.blocks',
            'subscriptions.plan',
        ])->find($id);

        if (!$user) {
            throw new NotFoundHttpException("User with ID {$id} not found.");
        }

        $moderationHistory = ModerationAction::where('target_type', 'user')
            ->where('target_id', $user->id)
            ->with('actor:id,name,email,role')
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->get();

        $auditLogs = AdminAuditLog::where('target_type', 'user')
            ->where('target_id', $user->id)
            ->with('actor:id,name,email,role')
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->get();

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role instanceof UserRole ? $user->role->value : $user->role,
                'status' => $user->status instanceof UserStatus ? $user->status->value : $user->status,
                'is_email_verified' => $user->email_verified_at !== null,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'expires_at' => $user->expires_at?->toIso8601String(),
                'validity_months' => $user->validity_months,
                'validity_label' => $user->validity_label,
                'plan_price_paid' => $user->plan_price_paid ? (float) $user->plan_price_paid : null,
                'days_remaining' => $user->expires_at ? max(0, now()->diffInDays($user->expires_at, false)) : null,
                'is_expired' => $user->expires_at ? $user->expires_at->isPast() : false,
                'created_at' => $user->created_at->toIso8601String(),
                'updated_at' => $user->updated_at->toIso8601String(),
            ],
            'profile' => $user->profile ? [
                'id' => $user->profile->id,
                'username' => $user->profile->username,
                'display_name' => $user->profile->display_name,
                'is_public' => $user->profile->is_public,
                'moderation_status' => $user->profile->moderation_status instanceof \App\Enums\ProfileModerationStatus ? $user->profile->moderation_status->value : ($user->profile->moderation_status ?? 'active'),
                'blocks_count' => $user->profile->blocks->count(),
                'domains_count' => $user->profile->domains->count(),
            ] : null,
            'subscription' => $user->subscriptions->first() ? [
                'plan_name' => $user->subscriptions->first()->plan->name ?? 'Unknown',
                'plan_code' => $user->subscriptions->first()->plan->code ?? 'free',
                'status' => $user->subscriptions->first()->status,
                'current_period_end' => $user->subscriptions->first()->current_period_end?->toIso8601String(),
            ] : null,
            'moderation_history' => $moderationHistory,
            'audit_logs' => $auditLogs,
        ];
    }

    /**
     * Update user account status with safety protections.
     *
     * @param User $actor
     * @param string $id
     * @param string $status ('active', 'suspended', 'banned')
     * @param string|null $reason
     * @return User
     * @throws ValidationException|NotFoundHttpException
     */
    public function updateStatus(User $actor, string $id, string $status, ?string $reason = null): User
    {
        $user = User::find($id);
        if (!$user) {
            throw new NotFoundHttpException("User with ID {$id} not found.");
        }

        if (!in_array($status, ['active', 'suspended', 'banned'], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid status value.']);
        }

        // 1. Prevent self-lockout
        if ($actor->id === $user->id && in_array($status, ['suspended', 'banned'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Administrators cannot suspend or ban their own account.',
            ]);
        }

        // 2. Prevent suspending the last remaining active administrator
        $isUserAdmin = ($user->role instanceof UserRole && $user->role->isAdmin()) || $user->role === 'admin';
        if ($isUserAdmin && in_array($status, ['suspended', 'banned'], true)) {
            $otherActiveAdmins = User::where('role', 'admin')
                ->where('status', 'active')
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot suspend or ban the only remaining active administrator on the platform.',
                ]);
            }
        }

        $oldStatus = $user->status instanceof UserStatus ? $user->status->value : $user->status;
        $user->status = $status;
        $user->save();

        // Synchronize user's public profile link status and purge cache immediately
        if ($user->profile) {
            $newProfileModerationStatus = in_array($status, ['suspended', 'banned'], true)
                ? 'suspended'
                : 'active';

            $user->profile->update([
                'moderation_status' => $newProfileModerationStatus,
                'moderation_reason' => $reason ?? ($status === 'suspended' ? 'User account suspended by administrator' : null),
                'moderated_at' => now(),
                'moderated_by' => $actor->id,
            ]);

            // Invalidate edge and application profile cache so web immediately reflects the suspension
            try {
                app(PublicProfileCacheService::class)->invalidateProfile($user->profile->username);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("[AdminUserService] Failed invalidating cache on user status update: {$e->getMessage()}");
            }
        }

        // If suspended or banned, invalidate all active sessions
        if (in_array($status, ['suspended', 'banned'], true)) {
            $this->sessionService->revokeAllSessions($user, 'account_suspended');
        }

        // Record audit and moderation events
        $actionType = $status === 'active'
            ? ModerationActionType::UserReactivated
            : ModerationActionType::UserSuspended;

        $this->moderationService->recordAction(
            $actor,
            'user',
            $user->id,
            $actionType,
            $reason,
            null,
            ['old_status' => $oldStatus, 'new_status' => $status]
        );

        $this->auditService->log($actor, "user.status_updated", 'user', $user->id, [
            'old_status' => $oldStatus,
            'new_status' => $status,
            'reason' => $reason,
        ]);

        return $user;
    }

    /**
     * Update user role with safety protections.
     *
     * @param User $actor
     * @param string $id
     * @param string $role ('user', 'moderator', 'admin')
     * @param string|null $reason
     * @return User
     * @throws ValidationException|NotFoundHttpException
     */
    public function updateRole(User $actor, string $id, string $role, ?string $reason = null): User
    {
        $user = User::find($id);
        if (!$user) {
            throw new NotFoundHttpException("User with ID {$id} not found.");
        }

        if (!in_array($role, ['user', 'moderator', 'admin'], true)) {
            throw ValidationException::withMessages(['role' => 'Invalid role value.']);
        }

        // 1. Prevent self-demotion
        if ($actor->id === $user->id && $role !== 'admin') {
            throw ValidationException::withMessages([
                'role' => 'Administrators cannot demote their own account.',
            ]);
        }

        // 2. Prevent demoting the last remaining active administrator
        $isUserAdmin = ($user->role instanceof UserRole && $user->role->isAdmin()) || $user->role === 'admin';
        if ($isUserAdmin && $role !== 'admin') {
            $otherActiveAdmins = User::where('role', 'admin')
                ->where('status', 'active')
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                throw ValidationException::withMessages([
                    'role' => 'Cannot demote the only remaining active administrator on the platform.',
                ]);
            }
        }

        $oldRole = $user->role instanceof UserRole ? $user->role->value : $user->role;
        $user->role = $role;
        $user->save();

        // Record audit and moderation events
        $this->moderationService->recordAction(
            $actor,
            'user',
            $user->id,
            ModerationActionType::UserRoleChanged,
            $reason,
            null,
            ['old_role' => $oldRole, 'new_role' => $role]
        );

        $this->auditService->log($actor, "user.role_updated", 'user', $user->id, [
            'old_role' => $oldRole,
            'new_role' => $role,
            'reason' => $reason,
        ]);

        return $user;
    }

    /**
     * Create a new user account with assigned validity plan and one-time password.
     * Returns user + plain-text password (shown once, never stored).
     *
     * @param User $actor
     * @param array<string, mixed> $data
     * @return array{user: User, plain_password: string}
     */
    public function createUser(User $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data) {
            $role = $data['role'] ?? 'user';
            $status = $data['status'] ?? 'active';
            $plainPassword = $data['password'] ?? Str::password(12, true, true, false);

            // Resolve validity plan
            $validityPlan = null;
            $expiresAt = null;
            $validityMonths = null;
            $validityLabel = null;
            $pricePaid = null;

            if (!empty($data['validity_plan_id'])) {
                $validityPlan = ValidityPlan::find($data['validity_plan_id']);
                if ($validityPlan) {
                    $expiresAt = now()->addMonths($validityPlan->months);
                    $validityMonths = $validityPlan->months;
                    $validityLabel = $validityPlan->name;
                    $pricePaid = (float) $validityPlan->price;
                }
            }

            // Some cards are sold below or above the plan's list price.
            if (isset($data['custom_price']) && $data['custom_price'] !== '') {
                $pricePaid = round((float) $data['custom_price'], 2);
            }

            // forceCreate: email_verified_at is not mass-assignable; admin-created accounts start verified.
            $user = User::forceCreate([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'password' => Hash::make($plainPassword),
                'role' => $role,
                'status' => $status,
                'email_verified_at' => now(),
                'expires_at' => $expiresAt,
                'validity_months' => $validityMonths,
                'validity_label' => $validityLabel,
                'plan_price_paid' => $pricePaid,
                'mobile' => ! empty($data['mobile']) ? trim((string) $data['mobile']) : null,
            ]);

            // Create initial profile (Classic unless "Create card" picked another approved design)
            $templateId = ! empty($data['template_id']) && TemplateService::isApprovedId($data['template_id']) ? $data['template_id'] : 'vcard';
            $username = strtolower(trim($data['username']));
            // Same start as a self-registered card: the Classic template's own colours, no
            // placeholder bio, and real (empty) content so nothing legacy is shown.
            \App\Models\Profile::create([
                'user_id' => $user->id,
                'username' => $username,
                'display_name' => $data['name'],
                'bio' => null,
                'template_id' => $templateId,
                'is_public' => true,
                'moderation_status' => 'active',
                'version' => 1,
                'theme_tokens' => TemplateService::APPROVED_TEMPLATES[$templateId]['default_theme'],
                'content' => CardContentSchema::starter(trim($data['name'])),
            ]);

            // Record sale for revenue tracking
            if ($pricePaid !== null && $pricePaid > 0) {
                AdminSale::create([
                    'user_id' => $user->id,
                    'validity_plan_id' => $validityPlan?->id,
                    'plan_label' => $validityLabel ?? self::CARD_SALE_LABEL,
                    'amount' => $pricePaid,
                    'currency_symbol' => $validityPlan?->currency_symbol ?? '₹',
                    'sale_date' => now()->toDateString(),
                ]);
            }

            // Audit log
            $this->auditService->log($actor, 'user.created_by_admin', 'user', $user->id, [
                'email' => $user->email,
                'username' => $username,
                'role' => $role,
                'validity_label' => $validityLabel,
                'expires_at' => $expiresAt?->toDateString(),
                'price_paid' => $pricePaid,
                'plan_price' => $validityPlan ? (float) $validityPlan->price : null,
            ]);

            return [
                'user' => $user->load('profile'),
                'plain_password' => $plainPassword,
            ];
        });
    }

    /**
     * Get users expiring within N days for dashboard alerts.
     *
     * @param int $days
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getExpiringUsers(int $days = 7)
    {
        return User::with('profile:id,user_id,username')
            ->where('status', 'active')
            // Franchise cards are renewed in the franchise panel, not here.
            ->where(fn ($q) => $q->whereNull('agent_id')->orWhereHas('createdByAgent', fn ($a) => $a->where('role', '!=', 'franchise')))
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($days))
            ->orderBy('expires_at')
            ->get(['id', 'name', 'email', 'expires_at', 'validity_label']);
    }

    /**
     * Get users whose validity has already expired.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getExpiredUsers()
    {
        return User::with('profile:id,user_id,username')
            // Franchise cards are renewed in the franchise panel, not here.
            ->where(fn ($q) => $q->whereNull('agent_id')->orWhereHas('createdByAgent', fn ($a) => $a->where('role', '!=', 'franchise')))
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->where('status', '!=', 'suspended')
            ->orderBy('expires_at', 'desc')
            ->get(['id', 'name', 'email', 'expires_at', 'status', 'validity_label']);
    }

    /**
     * Extend a user's validity by renewing with a new plan.
     */
    public function renewUser(User $actor, string $userId, string $planId): array
    {
        $user = User::findOrFail($userId);
        $plan = ValidityPlan::findOrFail($planId);

        // Same renewal as the franchise panel: extend, re-activate, turn the card back on.
        $expiresAt = app(CardExpiryService::class)->renew($user, $plan);

        // A renewal is a sale: it shows in Accounts and analytics like the first plan did.
        if ((float) $plan->price > 0) {
            AdminSale::create([
                'user_id' => $user->id,
                'validity_plan_id' => $plan->id,
                'plan_label' => $plan->name.' (renewal)',
                'amount' => (float) $plan->price,
                'currency_symbol' => $plan->currency_symbol,
                'sale_date' => now()->toDateString(),
            ]);
        }

        $this->auditService->log($actor, 'user.validity_renewed', 'user', $user->id, [
            'plan' => $plan->name,
            'expires_at' => $expiresAt->toDateString(),
        ]);

        return ['user' => $user->fresh(), 'expires_at' => $expiresAt->toIso8601String()];
    }

    /**
     * An Admin Direct Card's customer: a plain user account that no agent or franchise owns.
     *
     * @throws ValidationException
     */
    private function findAdminDirectCustomer(string $userId): User
    {
        $user = User::findOrFail($userId);
        $role = $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);
        if ($role !== UserRole::User || $user->agent_id !== null) {
            throw ValidationException::withMessages([
                'user' => ['Only Admin Direct Cards can be changed here. This card belongs to an agent or franchise.'],
            ]);
        }

        return $user;
    }

    /**
     * Correct the fee paid for an Admin Direct Card.
     *
     * The fee lives in two places: users.plan_price_paid (the Fee column) and the card's latest
     * admin_sales row (Accounts revenue). Both move together so revenue is never counted twice.
     * Earlier payments (e.g. before a renewal) are separate sales and stay as they are.
     *
     * @return array{user: User, sale: ?AdminSale, old_amount: ?float}
     */
    public function updateFee(User $actor, string $userId, float $amount): array
    {
        $amount = round($amount, 2);

        return DB::transaction(function () use ($actor, $userId, $amount) {
            $user = $this->findAdminDirectCustomer($userId);
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $oldAmount = $user->plan_price_paid !== null ? (float) $user->plan_price_paid : null;

            $sale = AdminSale::where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($amount > 0) {
                if ($sale) {
                    $sale->update(['amount' => $amount]);
                } else {
                    $sale = AdminSale::create([
                        'user_id' => $user->id,
                        'validity_plan_id' => null,
                        'plan_label' => $user->validity_label ?: self::CARD_SALE_LABEL,
                        'amount' => $amount,
                        'currency_symbol' => '₹',
                        'sale_date' => ($user->created_at ?? now())->toDateString(),
                    ]);
                }
            } elseif ($sale) {
                // A fee of 0 means nothing was paid: that sale must not count as revenue.
                $sale->delete();
                $sale = null;
            }

            $user->forceFill(['plan_price_paid' => $amount])->save();

            $this->auditService->log($actor, 'user.fee_updated', 'user', $user->id, [
                'old_amount' => $oldAmount,
                'new_amount' => $amount,
                'sale_id' => $sale?->id,
            ]);

            return ['user' => $user->fresh(), 'sale' => $sale, 'old_amount' => $oldAmount];
        });
    }

    /**
     * Change an Admin Direct Card customer's login email and/or password. Any change signs the
     * customer out everywhere, so the old credentials stop working at once.
     *
     * @param array{email?: ?string, password?: ?string} $data
     */
    public function updateCredentials(User $actor, string $userId, array $data): User
    {
        return DB::transaction(function () use ($actor, $userId, $data) {
            $user = $this->findAdminDirectCustomer($userId);

            $changes = [];
            $oldEmail = $user->email;
            if (! empty($data['email'])) {
                $email = strtolower(trim($data['email']));
                if ($email !== $user->email) {
                    $changes['email'] = $email;
                    // The admin sets this address, so it counts as verified like at creation.
                    $changes['email_verified_at'] = now();
                }
            }
            if (! empty($data['password'])) {
                $changes['password'] = Hash::make($data['password']);
            }

            if ($changes === []) {
                return $user;
            }

            $user->forceFill($changes)->save();
            $this->sessionService->signOutEverywhere($user, SessionRevocationReason::AdminAction->value);

            $this->auditService->log($actor, 'user.credentials_updated', 'user', $user->id, [
                'email_changed' => isset($changes['email']),
                'old_email' => isset($changes['email']) ? $oldEmail : null,
                'new_email' => $changes['email'] ?? null,
                'password_changed' => isset($changes['password']),
            ]);

            return $user->fresh();
        });
    }

    /**
     * Permanently delete a user account, their public profile link, and all associated data.
     * Purges edge/application cache so the profile is immediately removed from the web.
     *
     * @param User $actor
     * @param string $userId
     * @return void
     * @throws ValidationException|NotFoundHttpException
     */
    public function deleteUser(User $actor, string $userId): void
    {
        $user = User::withTrashed()->with(['profile.blocks', 'profile.domains', 'profile.media'])->find($userId);

        if (!$user) {
            throw new NotFoundHttpException("User with ID {$userId} not found.");
        }

        // 1. Prevent self-deletion
        if ($actor->id === $user->id) {
            throw ValidationException::withMessages([
                'user_id' => 'Administrators cannot delete their own account.',
            ]);
        }

        // 2. Prevent deleting the last remaining active administrator
        $isUserAdmin = ($user->role instanceof UserRole && $user->role->isAdmin()) || $user->role === 'admin';
        if ($isUserAdmin) {
            $otherActiveAdmins = User::where('role', 'admin')
                ->where('status', 'active')
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                throw ValidationException::withMessages([
                    'user_id' => 'Cannot delete the only remaining active administrator on the platform.',
                ]);
            }
        }

        $username = $user->profile?->username;
        $userEmail = $user->email;

        // 3. Invalidate public profile cache from web/CDN immediately
        if ($username) {
            try {
                app(PublicProfileCacheService::class)->invalidateProfile($username);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("[AdminUserService] Profile cache invalidation error: {$e->getMessage()}");
            }
        }

        // 4. Cascade permanent deletion inside database transaction
        DB::transaction(function () use ($user) {
            // Revoke and delete sessions
            try {
                $this->sessionService->revokeAllSessions($user, 'account_deleted');
            } catch (\Throwable $e) {
            }
            DB::table('sessions')->where('user_id', $user->id)->delete();

            // Invalidate API tokens
            $user->tokens()->delete();

            // Delete user-related security records, sessions, notifications
            DB::table('account_security_events')->where('user_id', $user->id)->delete();
            DB::table('account_sessions')->where('user_id', $user->id)->delete();
            DB::table('notifications')->where('user_id', $user->id)->delete();
            DB::table('notification_preferences')->where('user_id', $user->id)->delete();
            DB::table('subscriptions')->where('user_id', $user->id)->delete();
            DB::table('admin_sales')->where('user_id', $user->id)->delete();
            DB::table('moderation_actions')->where('target_type', 'user')->where('target_id', $user->id)->delete();
            DB::table('email_deliveries')->where('user_id', $user->id)->delete();

            $profileId = $user->profile?->id;

            // Clean up any agent cards and transactions linked to this user or their profile
            $customerCardQuery = DB::table('agent_cards')->where('customer_user_id', $user->id);
            if ($profileId) {
                $customerCardQuery->orWhere('profile_id', $profileId);
            }
            $customerCardIds = $customerCardQuery->pluck('id')->toArray();
            if (!empty($customerCardIds)) {
                DB::table('agent_transactions')->whereIn('agent_card_id', $customerCardIds)->update(['agent_card_id' => null]);
                DB::table('agent_cards')->whereIn('id', $customerCardIds)->delete();
            }

            // If deleting an agent user, clean up agent's created cards, quotas, ledger, and customer references
            $isAgent = ($user->role instanceof UserRole && $user->role->isAgent()) || $user->role === 'agent';
            if ($isAgent) {
                $createdCardIds = DB::table('agent_cards')->where('agent_id', $user->id)->pluck('id')->toArray();
                if (!empty($createdCardIds)) {
                    DB::table('agent_transactions')->whereIn('agent_card_id', $createdCardIds)->update(['agent_card_id' => null]);
                    DB::table('agent_cards')->whereIn('id', $createdCardIds)->delete();
                }
                DB::table('agent_quotas')->where('agent_id', $user->id)->delete();
                DB::table('agent_commission_configs')->where('agent_id', $user->id)->delete();
                DB::table('agent_transactions')->where('agent_id', $user->id)->delete();
                DB::table('agent_payment_records')->where('agent_id', $user->id)->delete();
                DB::table('users')->where('agent_id', $user->id)->update(['agent_id' => null]);
            }

            // Clean up profile data completely
            if ($user->profile) {
                DB::table('profile_blocks')->where('profile_id', $profileId)->delete();
                DB::table('profile_media')->where('profile_id', $profileId)->orWhere('user_id', $user->id)->delete();
                DB::table('profile_domains')->where('profile_id', $profileId)->orWhere('user_id', $user->id)->delete();
                DB::table('abuse_reports')->where('profile_id', $profileId)->delete();
                DB::table('analytics_daily_metrics')->where('profile_id', $profileId)->delete();
                DB::table('analytics_events')->where('profile_id', $profileId)->delete();
                DB::table('analytics_unique_visitors')->where('profile_id', $profileId)->delete();
                DB::table('contact_submissions')->where('profile_id', $profileId)->delete();
                $user->profile->forceDelete();
            }

            // Clean up access requests if any match email
            try {
                DB::table('access_requests')->where('email', $user->email)->delete();
            } catch (\Throwable $e) {
            }

            // Permanently force delete the user
            $user->forceDelete();
        });

        // 5. Record admin audit log
        $this->auditService->log($actor, 'user.permanently_deleted', 'user', $userId, [
            'deleted_user_id' => $userId,
            'email' => $userEmail,
            'username' => $username,
        ]);
    }

    /**
     * Impersonate a user without requiring their password/credentials.
     * Accessible strictly to platform administrators.
     *
     * @param User $admin Current authenticated administrator.
     * @param string $userId Target user ID to impersonate.
     * @return array{user: User, redirect_url: string}
     */
    public function impersonateUser(User $admin, string $userId): array
    {
        // 1. Verify caller has admin privileges
        $isAdmin = ($admin->role instanceof UserRole && $admin->role->isAdmin()) || $admin->role === 'admin';
        if (!$isAdmin) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                'Unauthorized. Administrator privileges are required to impersonate accounts.'
            );
        }

        // 2. Find target user
        $targetUser = User::with('profile')->findOrFail($userId);

        // 3. Security check: cannot impersonate self
        if ($admin->id === $targetUser->id) {
            throw ValidationException::withMessages([
                'user_id' => ['You cannot impersonate your own administrator account.'],
            ]);
        }

        // Customers made by an agent or franchise are managed from that agent's / franchise's
        // panel: impersonate the agent or franchise, then open the card there.
        $targetRoleEnum = $targetUser->role instanceof UserRole ? $targetUser->role : UserRole::tryFrom((string) $targetUser->role);
        if ($targetRoleEnum === UserRole::User && $targetUser->agent_id !== null) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                'This card belongs to an agent or franchise. Impersonate that agent or franchise, then open the card from their panel.'
            );
        }

        // Agents and franchise accounts open in their own panel; "Back to admin" returns to the
        // admin page for that account.
        $targetRole = $targetUser->role instanceof UserRole ? $targetUser->role->value : (string) $targetUser->role;
        [$redirectUrl, $returnUrl] = match ($targetRole) {
            'agent' => ['/agent/dashboard', "/admin/agents/{$targetUser->id}"],
            'franchise' => ['/franchise/dashboard', "/admin/franchises/{$targetUser->id}"],
            'franchise_staff' => ['/franchise/dashboard', $targetUser->franchise_id ? "/admin/franchises/{$targetUser->franchise_id}" : '/admin/franchises'],
            default => ['/dashboard', null],
        };

        $request = request();

        // "Back to admin" returns to the admin page the button was pressed on, when it says so
        // (an /admin/... path only — never another site).
        $from = (string) $request->query('return_to', '');
        if (preg_match('#^/admin(/[A-Za-z0-9_\-/]*)?$#', $from) === 1) {
            $returnUrl = $from;
        }

        // A request still running on the old session must not bring it back after the switch.
        \App\Http\Middleware\IgnoreRetiredSession::retire($request->hasSession() ? $request->session()->getId() : null);
        // 4. Log in target user into web session
        \Illuminate\Support\Facades\Auth::guard('web')->login($targetUser);

        // 5. Regenerate session to prevent fixation and attach impersonation markers
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put('impersonator_admin_id', $admin->id);
            $request->session()->put('impersonator_admin_name', $admin->name);
            $request->session()->put('impersonator_admin_email', $admin->email);
            $request->session()->put('impersonated_at', now()->toIso8601String());
            $request->session()->put('impersonator_return_url', $returnUrl);
            $request->session()->save();

            try {
                $this->sessionService->registerSession($targetUser, $request);
            } catch (\Throwable $e) {
                // Session registration non-blocking
            }
        }

        // 6. Record audit log
        $this->auditService->log(
            $admin,
            'user.impersonated',
            'user',
            $targetUser->id,
            [
                'target_name' => $targetUser->name,
                'target_email' => $targetUser->email,
                'target_username' => $targetUser->profile?->username,
                'impersonated_by_admin_id' => $admin->id,
                'impersonated_by_admin_email' => $admin->email,
            ]
        );

        // 7. Record security audit event
        try {
            AccountSecurityEvent::create([
                'user_id' => $targetUser->id,
                'event_type' => AccountSecurityEventType::LoginSuccess,
                'metadata' => [
                    'action' => 'admin_impersonate',
                    'admin_id' => $admin->id,
                    'admin_email' => $admin->email,
                ],
                'ip_hash' => hash_hmac('sha256', (string) $request->ip(), config('app.key', 'Digicardo-salt')),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
        }

        return [
            'user' => $targetUser,
            'redirect_url' => $redirectUrl,
        ];
    }

    /**
     * Terminate active impersonation and restore the administrator session.
     *
     * @return array{admin: User, redirect_url: string}
     */
    public function stopImpersonation(): array
    {
        $request = request();

        // 1. Check if an AGENT was impersonating
        if ($request->hasSession() && $request->session()->has('impersonator_agent_id')) {
            $agentId = $request->session()->get('impersonator_agent_id');
            $agent = User::find($agentId);

            if (!$agent) {
                throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException(
                    'No active agent account available to restore.'
                );
            }

            $impersonatedUserId = \Illuminate\Support\Facades\Auth::guard('web')->id();

            // Clear agent impersonation markers
            $request->session()->forget([
                'impersonator_agent_id',
                'impersonator_agent_name',
                'impersonator_agent_email',
                'impersonator_role',
                'impersonated_at',
            ]);

            // A request still running on the old session must not bring it back after the switch.
            \App\Http\Middleware\IgnoreRetiredSession::retire($request->hasSession() ? $request->session()->getId() : null);
            // Restore agent session
            \Illuminate\Support\Facades\Auth::guard('web')->login($agent);
            $request->session()->regenerate();
            $request->session()->save();

            try {
                $this->sessionService->registerSession($agent, $request);
            } catch (\Throwable $e) {
            }

            // Record audit log
            try {
                $this->auditService->log(
                    $agent,
                    'user.agent_impersonation_stopped',
                    'user',
                    $impersonatedUserId ?? 'unknown',
                    [
                        'agent_id' => $agent->id,
                        'restored_email' => $agent->email,
                    ]
                );
            } catch (\Throwable $e) {
            }

            // Franchise owners and staff go back to the franchise panel, agents to the agent panel.
            $agentRole = $agent->role instanceof UserRole ? $agent->role->value : (string) $agent->role;

            return [
                'admin' => $agent,
                'redirect_url' => in_array($agentRole, ['franchise', 'franchise_staff'], true) ? '/franchise/cards' : '/agent/cards',
            ];
        }

        // 1b. A franchise owner viewing one of their staff -> back to the owner.
        if ($request->hasSession() && $request->session()->has('impersonator_franchise_owner_id')) {
            $owner = User::find($request->session()->get('impersonator_franchise_owner_id'));
            $ownerRole = $owner?->role instanceof UserRole ? $owner->role->value : (string) $owner?->role;
            if (! $owner || $ownerRole !== 'franchise') {
                throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('No franchise owner account available to restore.');
            }

            $request->session()->forget(['impersonator_franchise_owner_id', 'impersonator_franchise_owner_name', 'impersonator_role', 'impersonated_at']);
            \App\Http\Middleware\IgnoreRetiredSession::retire($request->session()->getId());
            \Illuminate\Support\Facades\Auth::guard('web')->login($owner);
            $request->session()->regenerate();
            $request->session()->save();

            return ['admin' => $owner, 'redirect_url' => '/franchise/staff'];
        }

        // 2. Administrator impersonation check
        if ($request->hasSession() && $request->session()->has('impersonator_admin_id')) {
            $adminId = $request->session()->get('impersonator_admin_id');
            $admin = User::find($adminId);
        } else {
            // Check if current session user is already an admin or agent
            $currentUser = \Illuminate\Support\Facades\Auth::guard('web')->user();
            $userRole = $currentUser?->role instanceof UserRole ? $currentUser->role->value : (string) $currentUser?->role;

            if ($userRole === 'admin') {
                return [
                    'admin' => $currentUser,
                    'redirect_url' => '/admin/my-links',
                ];
            }

            if ($userRole === 'agent') {
                return [
                    'admin' => $currentUser,
                    'redirect_url' => '/agent/cards',
                ];
            }

            if ($userRole === 'franchise' || $userRole === 'franchise_staff') {
                return [
                    'admin' => $currentUser,
                    'redirect_url' => '/franchise/cards',
                ];
            }

            // Not impersonating anyone: there is no account to restore. (This used to fall back to
            // "the first active administrator", which signed any caller in as an admin.)
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException(
                'You are not viewing another account, so there is nothing to go back to.'
            );
        }

        if (!$admin) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException(
                'No active administrator account available to restore.'
            );
        }

        $impersonatedUserId = \Illuminate\Support\Facades\Auth::guard('web')->id();
        $returnUrl = $request->hasSession() ? $request->session()->get('impersonator_return_url') : null;

        // Clear impersonation markers
        if ($request->hasSession()) {
            $request->session()->forget([
                'impersonator_return_url',
                'impersonator_admin_id',
                'impersonator_admin_name',
                'impersonator_admin_email',
                'impersonator_role',
                'impersonated_at',
            ]);

            // A request still running on the old session must not bring it back after the switch.
            \App\Http\Middleware\IgnoreRetiredSession::retire($request->hasSession() ? $request->session()->getId() : null);
            // Restore admin session
            \Illuminate\Support\Facades\Auth::guard('web')->login($admin);
            $request->session()->regenerate();
            $request->session()->save();

            try {
                $this->sessionService->registerSession($admin, $request);
            } catch (\Throwable $e) {
            }
        } else {
            \Illuminate\Support\Facades\Auth::guard('web')->login($admin);
        }

        // Record audit log
        try {
            $this->auditService->log(
                $admin,
                'user.impersonation_stopped',
                'user',
                $impersonatedUserId ?? 'unknown',
                [
                    'admin_id' => $admin->id,
                    'restored_email' => $admin->email,
                ]
            );
        } catch (\Throwable $e) {
        }

        return [
            'admin' => $admin,
            // Only our own admin paths (set at impersonation time) — never an arbitrary URL.
            'redirect_url' => is_string($returnUrl) && str_starts_with($returnUrl, '/admin/') ? $returnUrl : '/admin/my-links',
        ];
    }
}
