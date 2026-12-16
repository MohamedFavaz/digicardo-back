<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AgentCommissionConfig;
use App\Models\AgentQuota;
use App\Models\FranchisePackage;
use App\Models\FranchisePackagePurchase;
use App\Models\FranchisePayment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Franchise packages: the admin's catalogue ("₹25,000 for 200 card credits"), selling a package to a
 * franchise (bills it and adds the credits in one transaction) and the package figures for Accounts.
 *
 * Money rules:
 *  - A purchase is what the franchise is BILLED. It is not revenue until money is received.
 *  - Admin revenue = franchise payments received (FranchiseBillingService books one admin_sales row
 *    per payment). Franchise customer card sales are never admin revenue.
 */
class FranchisePackageService
{
    public const FEE_NAME = 'Franchise fee';

    public function __construct(private readonly AdminAuditService $audit)
    {
    }

    // ── Catalogue ───────────────────────────────────────────────────────────

    /** @return Collection<int, FranchisePackage> */
    public function list(bool $activeOnly = false): Collection
    {
        return FranchisePackage::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->withCount(['purchases as purchases_count'])
            ->orderByDesc('is_active')
            ->orderBy('price')
            ->get();
    }

    /** @param array{name: string, price: float|string, card_credits: int, description?: ?string, is_active?: bool} $data */
    public function create(User $admin, array $data): FranchisePackage
    {
        $package = FranchisePackage::create([
            'name' => trim($data['name']),
            'price' => round((float) $data['price'], 2),
            'card_credits' => (int) $data['card_credits'],
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
        $this->audit->log($admin, 'franchise_package.created', 'franchise_package', $package->id, $package->only(['name', 'price', 'card_credits']));

        return $package;
    }

    /** Edits apply to future sales only: past purchases keep their own copy of name, price and credits. */
    public function update(User $admin, FranchisePackage $package, array $data): FranchisePackage
    {
        $before = $package->only(['name', 'price', 'card_credits', 'is_active']);
        $package->fill(array_intersect_key($data, array_flip(['name', 'price', 'card_credits', 'description', 'is_active'])));
        if (isset($data['name'])) {
            $package->name = trim($data['name']);
        }
        $package->save();
        $this->audit->log($admin, 'franchise_package.updated', 'franchise_package', $package->id, [
            'before' => $before,
            'after' => $package->only(['name', 'price', 'card_credits', 'is_active']),
        ]);

        return $package;
    }

    /** Deletes an unused package; one that has been sold can only be deactivated (history stays intact). */
    public function delete(User $admin, FranchisePackage $package): void
    {
        if ($package->purchases()->withTrashed()->exists()) {
            throw ValidationException::withMessages(['package' => ['This package has been sold. Deactivate it instead, so past purchases keep their record.']]);
        }
        $package->delete();
        $this->audit->log($admin, 'franchise_package.deleted', 'franchise_package', $package->id, ['name' => $package->name]);
    }

    // ── Purchases ───────────────────────────────────────────────────────────

    /** @return Collection<int, FranchisePackagePurchase> */
    public function purchases(User $owner): Collection
    {
        return FranchisePackagePurchase::where('franchise_id', $owner->id)
            ->orderByDesc('purchased_on')->orderByDesc('created_at')
            ->get();
    }

    /**
     * Sell a package to a franchise: bill it and add its credits to the franchise's card limit. Both
     * happen in one transaction with the quota row locked, so credits and billing never drift apart.
     * A package franchise pays up front, so it is no longer charged per card.
     *
     * @param array{purchased_on?: ?string, note?: ?string} $data
     */
    public function sell(User $admin, User $owner, FranchisePackage $package, array $data = []): FranchisePackagePurchase
    {
        if (! $package->is_active) {
            throw ValidationException::withMessages(['franchise_package_id' => ['This package is not active.']]);
        }

        return DB::transaction(function () use ($admin, $owner, $package, $data) {
            $quota = AgentQuota::where('agent_id', $owner->id)->lockForUpdate()->first()
                ?? AgentQuota::create(['agent_id' => $owner->id, 'card_limit' => 0, 'cards_used' => 0]);
            $quota->card_limit = (int) $quota->card_limit + (int) $package->card_credits;
            $quota->save();

            $purchase = FranchisePackagePurchase::create([
                'franchise_id' => $owner->id,
                'franchise_package_id' => $package->id,
                'name' => $package->name,
                'price' => $package->price,
                'card_credits' => $package->card_credits,
                'is_fee' => false,
                'purchased_on' => $data['purchased_on'] ?? now()->toDateString(),
                'note' => $data['note'] ?? null,
                'created_by_id' => $admin->id,
            ]);

            $config = AgentCommissionConfig::firstOrNew(['agent_id' => $owner->id]);
            $config->card_price = 0;
            $config->agent_commission = 0;
            $config->admin_profit = 0;
            $config->save();

            $this->audit->log($admin, 'franchise_package.sold', 'user', $owner->id, [
                'purchase_id' => $purchase->id,
                'package' => $package->name,
                'price' => (float) $package->price,
                'card_credits' => (int) $package->card_credits,
                'card_limit_after' => $quota->card_limit,
            ]);

            return $purchase;
        });
    }

    /**
     * Undo a purchase entered by mistake: removes the bill and takes its credits back. Refused when
     * those credits are already used (the limit can never drop below the cards made).
     */
    public function cancel(User $admin, User $owner, string $purchaseId): void
    {
        DB::transaction(function () use ($admin, $owner, $purchaseId) {
            $purchase = FranchisePackagePurchase::where('franchise_id', $owner->id)->lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->is_fee) {
                throw ValidationException::withMessages(['purchase' => ['The one-time franchise fee is changed from the franchise\'s settings.']]);
            }
            $quota = AgentQuota::where('agent_id', $owner->id)->lockForUpdate()->first();
            $newLimit = (int) ($quota?->card_limit ?? 0) - (int) $purchase->card_credits;
            if ($quota && $newLimit < (int) $quota->cards_used) {
                throw ValidationException::withMessages(['purchase' => [
                    "Can't remove this package: {$quota->cards_used} cards are already made and only {$newLimit} credits would be left.",
                ]]);
            }
            if ($quota) {
                $quota->card_limit = max(0, $newLimit);
                $quota->save();
            }
            $purchase->delete();

            $this->audit->log($admin, 'franchise_package.cancelled', 'user', $owner->id, [
                'purchase_id' => $purchase->id,
                'package' => $purchase->name,
                'price' => (float) $purchase->price,
                'card_credits' => (int) $purchase->card_credits,
            ]);
        });
    }

    /**
     * Keeps the legacy one-time franchise fee (agent_commission_configs.franchise_fee) as a single
     * `is_fee` purchase so it is billed exactly once. It never touches admin revenue: revenue comes
     * only from payments received.
     */
    public function syncFee(User $owner): void
    {
        $fee = $owner->commissionConfig()->value('franchise_fee');
        $row = FranchisePackagePurchase::where('franchise_id', $owner->id)->where('is_fee', true)->first();

        if ($fee === null || (float) $fee <= 0) {
            $row?->delete();

            return;
        }
        if ($row) {
            $row->update(['price' => round((float) $fee, 2)]);

            return;
        }
        FranchisePackagePurchase::create([
            'franchise_id' => $owner->id,
            'name' => self::FEE_NAME,
            'price' => round((float) $fee, 2),
            'card_credits' => 0,
            'is_fee' => true,
            'purchased_on' => now()->toDateString(),
        ]);
    }

    // ── Figures ─────────────────────────────────────────────────────────────

    /**
     * Admin Accounts: package sales and credits across all franchises.
     *
     * @return array<string, float|int>
     */
    public function adminSummary(): array
    {
        $franchiseIds = User::where('role', UserRole::Franchise)->pluck('id');
        $billing = app(FranchiseBillingService::class)->summaries(User::whereIn('id', $franchiseIds)->get());
        $quotas = AgentQuota::whereIn('agent_id', $franchiseIds)->get(['card_limit', 'cards_used']);
        $packages = FranchisePackagePurchase::whereIn('franchise_id', $franchiseIds);

        $limit = (int) $quotas->sum('card_limit');
        $used = (int) $quotas->sum('cards_used');

        return [
            // Money actually received from franchises (the admin's franchise revenue).
            'received' => round((float) FranchisePayment::whereIn('franchise_id', $franchiseIds)->sum('amount'), 2),
            // Billed for packages and fees (not revenue until paid).
            'package_sales' => round((float) (clone $packages)->sum('price'), 2),
            'packages_sold' => (clone $packages)->where('is_fee', false)->count(),
            'franchises_purchased' => (clone $packages)->distinct()->count('franchise_id'),
            'credits_allocated' => $limit,
            'cards_used' => $used,
            'credits_remaining' => max(0, $limit - $used),
            // Still to be paid by franchises (advance payments do not offset other franchises' dues).
            'pending' => round(array_sum(array_map(fn ($b) => max(0, $b['due']), $billing)), 2),
        ];
    }
}
