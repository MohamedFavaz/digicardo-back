<?php

namespace App\Services;

use App\Models\AdminSale;
use App\Models\AgentCard;
use App\Models\FranchisePayment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a franchise owes the admin and what it has paid.
 *
 *   billed   = packages bought (incl. the one-time fee, see FranchisePackageService) + per-card charges
 *   received = payments the admin recorded
 *   due      = billed − received (below zero: paid in advance)
 *
 * Admin revenue is what is RECEIVED: every payment books exactly one admin_sales row (linked by
 * franchise_payment_id) and removing the payment removes that row.
 */
class FranchiseBillingService
{
    /** @return array{fee: float, per_card: float, billed: float, received: float, due: float} */
    public function summary(User $owner): array
    {
        return $this->summaries(collect([$owner]))[$owner->id];
    }

    /**
     * Summaries for several franchises in three queries (for the admin list).
     *
     * @param  Collection<int, User>  $owners
     * @return array<string, array{fee: float, per_card: float, billed: float, received: float, due: float}>
     */
    public function summaries(Collection $owners): array
    {
        $ids = $owners->pluck('id')->all();
        if (! $ids) {
            return [];
        }
        $fees = \App\Models\FranchisePackagePurchase::whereIn('franchise_id', $ids)->selectRaw('franchise_id, COALESCE(SUM(price), 0) as total')->groupBy('franchise_id')->pluck('total', 'franchise_id');
        $perCard = AgentCard::whereIn('agent_id', $ids)->selectRaw('agent_id, COALESCE(SUM(revenue), 0) as total')->groupBy('agent_id')->pluck('total', 'agent_id');
        $received = FranchisePayment::whereIn('franchise_id', $ids)->selectRaw('franchise_id, COALESCE(SUM(amount), 0) as total')->groupBy('franchise_id')->pluck('total', 'franchise_id');

        $out = [];
        foreach ($ids as $id) {
            $fee = (float) ($fees[$id] ?? 0);
            $cards = (float) ($perCard[$id] ?? 0);
            $paid = (float) ($received[$id] ?? 0);
            $out[$id] = [
                'fee' => round($fee, 2),
                'per_card' => round($cards, 2),
                'billed' => round($fee + $cards, 2),
                'received' => round($paid, 2),
                'due' => round($fee + $cards - $paid, 2),
            ];
        }

        return $out;
    }

    public function payments(User $owner): Collection
    {
        return FranchisePayment::where('franchise_id', $owner->id)->orderByDesc('paid_on')->orderByDesc('created_at')->limit(200)->get();
    }

    public const PAYMENT_SALE_LABEL = 'Franchise payment';

    public function record(User $owner, User $admin, array $data): FranchisePayment
    {
        return DB::transaction(function () use ($owner, $admin, $data) {
            $payment = FranchisePayment::create([
                'franchise_id' => $owner->id,
                'amount' => round((float) $data['amount'], 2),
                'method' => $data['method'] ?? null,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'paid_on' => $data['paid_on'] ?? now()->toDateString(),
                'recorded_by_id' => $admin->id,
            ]);

            // Money received from a franchise is admin revenue (once per payment: unique column).
            AdminSale::create([
                'user_id' => $owner->id,
                'validity_plan_id' => null,
                'plan_label' => self::PAYMENT_SALE_LABEL,
                'amount' => $payment->amount,
                'currency_symbol' => '₹',
                'sale_date' => $payment->paid_on->toDateString(),
                'franchise_payment_id' => $payment->id,
            ]);

            app(AdminAuditService::class)->log($admin, 'franchise.payment_recorded', 'user', $owner->id, [
                'payment_id' => $payment->id,
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'reference' => $payment->reference,
            ]);

            return $payment;
        });
    }

    public function delete(User $owner, string $paymentId, ?User $admin = null): void
    {
        DB::transaction(function () use ($owner, $paymentId, $admin) {
            $payment = FranchisePayment::where('franchise_id', $owner->id)->findOrFail($paymentId);
            AdminSale::where('franchise_payment_id', $payment->id)->delete();
            $payment->delete();

            if ($admin) {
                app(AdminAuditService::class)->log($admin, 'franchise.payment_removed', 'user', $owner->id, [
                    'payment_id' => $payment->id,
                    'amount' => (float) $payment->amount,
                ]);
            }
        });
    }
}
