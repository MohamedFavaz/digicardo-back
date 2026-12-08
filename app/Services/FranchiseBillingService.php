<?php

namespace App\Services;

use App\Models\AgentCard;
use App\Models\FranchisePayment;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What a franchise owes the admin and what it has paid.
 *
 *   billed   = one-time franchise fee (when set) + per-card charges (agent_cards.revenue)
 *   received = payments the admin recorded
 *   due      = billed − received (below zero: paid in advance)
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
        $fees = \App\Models\AgentCommissionConfig::whereIn('agent_id', $ids)->pluck('franchise_fee', 'agent_id');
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

    public function record(User $owner, User $admin, array $data): FranchisePayment
    {
        return FranchisePayment::create([
            'franchise_id' => $owner->id,
            'amount' => round((float) $data['amount'], 2),
            'method' => $data['method'] ?? null,
            'reference' => $data['reference'] ?? null,
            'note' => $data['note'] ?? null,
            'paid_on' => $data['paid_on'] ?? now()->toDateString(),
            'recorded_by_id' => $admin->id,
        ]);
    }

    public function delete(User $owner, string $paymentId): void
    {
        FranchisePayment::where('franchise_id', $owner->id)->findOrFail($paymentId)->delete();
    }
}
