<?php

namespace App\Services;

use App\Models\AgentCard;
use App\Models\AnalyticsDailyMetric;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Franchise "Analytics" page: cards, money, visitors and staff numbers for charts. Everything is
 * scoped like the card list (owner: whole franchise; staff: only their own cards). Visitor numbers
 * come from the daily analytics rollups, never raw events (AGENTS.md rule 2).
 */
class FranchiseAnalyticsService
{
    private const VIEW_EVENTS = ['profile_view'];

    public function __construct(private readonly FranchiseService $franchises)
    {
    }

    /** @return array<string, mixed> */
    public function overview(User $owner, User $actor, int $days): array
    {
        $days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;
        $from = now()->startOfDay()->subDays($days - 1);
        $isOwner = FranchiseService::isOwner($actor);

        $cards = $this->franchises->cardScope($owner, $actor)
            ->with([
                'profile:id,username,template_id,is_public',
                'customerUser:id,expires_at',
                'createdBy' => fn ($q) => $q->withTrashed()->select('id', 'name'),
            ])
            ->get(['agent_cards.id', 'agent_cards.card_name', 'agent_cards.profile_id', 'agent_cards.customer_user_id', 'agent_cards.created_by_id', 'agent_cards.status', 'agent_cards.sale_amount', 'agent_cards.staff_commission', 'agent_cards.created_at']);

        // ── Card status (live / hidden / expired / expiring within a week)
        $status = ['live' => 0, 'hidden' => 0, 'expired' => 0, 'expiring' => 0];
        foreach ($cards as $c) {
            $expires = $c->customerUser?->expires_at;
            if ($expires && $expires->isPast()) {
                $status['expired']++;
            } elseif ($c->status->value === 'active' && $c->profile?->is_public) {
                $status['live']++;
                if ($expires && $expires->lte(now()->addDays(CardExpiryService::SOON_DAYS))) {
                    $status['expiring']++;
                }
            } else {
                $status['hidden']++;
            }
        }

        // ── Cards made and money collected per month (last 12 months, zero-filled)
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $key = now()->startOfMonth()->subMonths($i)->format('Y-m');
            $months[$key] = ['month' => $key, 'cards' => 0, 'sales' => 0.0];
        }
        foreach ($cards as $c) {
            $key = Carbon::parse($c->created_at)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['cards']++;
                $months[$key]['sales'] += (float) $c->sale_amount;
            }
        }

        // Renewal money (franchise's in full) is counted as money collected, in the month it was taken.
        $renewals = \App\Models\FranchiseCardRenewal::where('franchise_id', $owner->id)
            ->when(! $isOwner, fn ($q) => $q->where('renewed_by_id', $actor->id))
            ->get(['renewed_by_id', 'amount', 'renewed_on']);
        foreach ($renewals as $r) {
            $key = Carbon::parse($r->renewed_on)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['sales'] += (float) $r->amount;
            }
        }
        $renewalsBy = $renewals->groupBy('renewed_by_id')->map(fn ($g) => (float) $g->sum('amount'));

        // ── Visitors: card views and taps per day (zero-filled) and per card
        $profileIds = $cards->pluck('profile_id')->filter()->values();
        $daily = [];
        for ($d = $from->copy(); $d->lte(now()); $d->addDay()) {
            $daily[$d->toDateString()] = ['date' => $d->toDateString(), 'views' => 0, 'taps' => 0];
        }
        $perProfile = [];
        if ($profileIds->isNotEmpty()) {
            $rows = AnalyticsDailyMetric::whereIn('profile_id', $profileIds)
                ->where('date', '>=', $from->toDateString())
                ->where('event_type', '!=', 'profile_unique_view')
                ->selectRaw('profile_id, date, event_type, SUM(total_count) as total')
                ->groupBy('profile_id', 'date', 'event_type')
                ->get();
            foreach ($rows as $r) {
                $date = Carbon::parse($r->date)->toDateString();
                $type = $r->event_type instanceof \BackedEnum ? $r->event_type->value : (string) $r->event_type;
                $kind = in_array($type, self::VIEW_EVENTS, true) ? 'views' : 'taps';
                if (isset($daily[$date])) {
                    $daily[$date][$kind] += (int) $r->total;
                }
                $perProfile[$r->profile_id][$kind] = ($perProfile[$r->profile_id][$kind] ?? 0) + (int) $r->total;
            }
        }

        $top = $cards
            ->map(fn ($c) => [
                'id' => $c->id,
                'card_name' => $c->card_name,
                'username' => $c->profile?->username,
                'views' => $perProfile[$c->profile_id]['views'] ?? 0,
                'taps' => $perProfile[$c->profile_id]['taps'] ?? 0,
            ])
            ->filter(fn ($c) => $c['views'] + $c['taps'] > 0)
            ->sortByDesc('views')
            ->take(8)
            ->values()
            ->all();

        // ── Designs used
        $templates = $cards->groupBy(fn ($c) => $c->profile?->template_id ?: 'unknown')
            ->map(fn ($g, $id) => ['template' => $id, 'cards' => $g->count()])
            ->sortByDesc('cards')
            ->values()
            ->all();

        // ── Per person (owner only): cards, money collected, commission
        $people = [];
        if ($isOwner) {
            foreach ($cards->groupBy('created_by_id') as $id => $group) {
                $people[] = [
                    'id' => $id,
                    'name' => $id === $owner->id ? 'You (owner)' : ($group->first()->createdBy?->name ?? 'Removed staff'),
                    'cards' => $group->count(),
                    'sales' => round((float) $group->sum('sale_amount') + ($renewalsBy[$id] ?? 0), 2),
                    'commission' => round((float) $group->sum('staff_commission'), 2),
                ];
            }
            usort($people, fn ($a, $b) => $b['cards'] <=> $a['cards']);
        }

        $totalViews = array_sum(array_column($daily, 'views'));
        $totalTaps = array_sum(array_column($daily, 'taps'));

        return [
            'is_owner' => $isOwner,
            'days' => $days,
            'totals' => [
                'cards' => $cards->count(),
                'live' => $status['live'],
                'sales' => round((float) $cards->sum('sale_amount') + (float) $renewals->sum('amount'), 2),
                'renewals' => round((float) $renewals->sum('amount'), 2),
                'commission' => round((float) $cards->sum('staff_commission'), 2),
                'views' => $totalViews,
                'taps' => $totalTaps,
            ],
            'status' => $status,
            'monthly' => array_values($months),
            'daily' => array_values($daily),
            'top_cards' => $top,
            'templates' => $templates,
            'people' => $people,
        ];
    }
}
