<?php

namespace App\Services;

use App\Models\AdminSale;
use App\Models\AgentCard;
use App\Models\AnalyticsDailyMetric;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin "Analytics" page: the whole platform in chart-ready numbers — cards by who made them
 * (admin, agents, franchises), money per month, card status, visitors, partners and designs.
 * Visitor numbers come from the daily rollups only (AGENTS.md rule 2).
 */
class AdminPlatformAnalyticsService
{
    /** @return array<string, mixed> */
    public function overview(int $days): array
    {
        $days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;
        $from = now()->startOfDay()->subDays($days - 1);
        $since = now()->startOfMonth()->subMonths(11);

        // ── Customer cards with their source (admin-made / agent / franchise)
        $cards = DB::table('profiles')
            ->join('users as u', 'u.id', '=', 'profiles.user_id')
            ->leftJoin('users as partner', 'partner.id', '=', 'u.agent_id')
            ->where('u.role', 'user')
            ->whereNull('u.deleted_at')
            ->whereNull('profiles.deleted_at')
            ->select('profiles.id', 'profiles.username', 'profiles.display_name', 'profiles.template_id', 'profiles.is_public', 'profiles.moderation_status', 'profiles.created_at', 'u.expires_at', 'u.status as user_status', 'partner.role as partner_role')
            ->get()
            ->map(function ($c) {
                $c->source = match ($c->partner_role) {
                    'agent' => 'agents',
                    'franchise' => 'franchises',
                    default => 'admin',
                };

                return $c;
            });

        // ── Card status right now
        $status = ['live' => 0, 'expiring' => 0, 'expired' => 0, 'hidden' => 0, 'blocked' => 0];
        $soon = now()->addDays(CardExpiryService::SOON_DAYS);
        foreach ($cards as $c) {
            $expires = $c->expires_at ? Carbon::parse($c->expires_at) : null;
            if (in_array($c->moderation_status, ['suspended', 'restricted'], true) || $c->user_status !== 'active') {
                $status['blocked']++;
            } elseif ($expires && $expires->isPast()) {
                $status['expired']++;
            } elseif ($c->is_public) {
                $status['live']++;
                if ($expires && $expires->lte($soon)) {
                    $status['expiring']++;
                }
            } else {
                $status['hidden']++;
            }
        }

        // ── Cards made and money per month, by source (last 12 months, zero-filled)
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $key = now()->startOfMonth()->subMonths($i)->format('Y-m');
            $months[$key] = ['month' => $key, 'admin' => 0, 'agents' => 0, 'franchises' => 0];
        }
        $money = $months;
        foreach ($cards as $c) {
            $key = Carbon::parse($c->created_at)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key][$c->source]++;
            }
        }
        // Admin sales (plans sold to admin-made cards) + what partners pay per card.
        // Franchise fees count as franchise money, plans the admin sold to an agent's customer as agent money.
        $sales = DB::table('admin_sales')
            ->leftJoin('users as su', 'su.id', '=', 'admin_sales.user_id')
            ->leftJoin('users as sp', 'sp.id', '=', 'su.agent_id')
            ->where('admin_sales.sale_date', '>=', $since->toDateString())
            ->get(['admin_sales.amount', 'admin_sales.sale_date', 'su.role as sale_role', 'sp.role as partner_role']);
        foreach ($sales as $s) {
            $key = Carbon::parse($s->sale_date)->format('Y-m');
            $source = $s->sale_role === 'franchise' || $s->partner_role === 'franchise' ? 'franchises' : ($s->partner_role === 'agent' ? 'agents' : 'admin');
            if (isset($money[$key])) {
                $money[$key][$source] += (float) $s->amount;
            }
        }
        $partnerCards = AgentCard::query()
            ->join('users as partner', 'partner.id', '=', 'agent_cards.agent_id')
            ->where('agent_cards.created_at', '>=', $since)
            ->get(['agent_cards.revenue', 'agent_cards.created_at', 'partner.role as partner_role']);
        foreach ($partnerCards as $pc) {
            $key = Carbon::parse($pc->created_at)->format('Y-m');
            $source = $pc->partner_role === 'franchise' ? 'franchises' : 'agents';
            if (isset($money[$key])) {
                $money[$key][$source] += (float) $pc->revenue;
            }
        }

        // ── Visitors per day (all cards) and the most viewed cards
        $daily = [];
        for ($d = $from->copy(); $d->lte(now()); $d->addDay()) {
            $daily[$d->toDateString()] = ['date' => $d->toDateString(), 'views' => 0, 'taps' => 0];
        }
        $rows = AnalyticsDailyMetric::where('date', '>=', $from->toDateString())
            ->where('event_type', '!=', 'profile_unique_view')
            ->selectRaw('date, event_type, SUM(total_count) as total')
            ->groupBy('date', 'event_type')
            ->get();
        foreach ($rows as $r) {
            $date = Carbon::parse($r->date)->toDateString();
            $type = $r->event_type instanceof \BackedEnum ? $r->event_type->value : (string) $r->event_type;
            if (isset($daily[$date])) {
                $daily[$date][$type === 'profile_view' ? 'views' : 'taps'] += (int) $r->total;
            }
        }
        $topIds = AnalyticsDailyMetric::where('date', '>=', $from->toDateString())
            ->where('event_type', 'profile_view')
            ->selectRaw('profile_id, SUM(total_count) as views')
            ->groupBy('profile_id')
            ->orderByDesc('views')
            ->limit(8)
            ->pluck('views', 'profile_id');
        $byId = $cards->keyBy('id');
        $topCards = $topIds->map(fn ($views, $id) => [
            'id' => $id,
            'name' => $byId[$id]->display_name ?? $byId[$id]->username ?? 'Card',
            'username' => $byId[$id]->username ?? null,
            'source' => $byId[$id]->source ?? 'admin',
            'views' => (int) $views,
        ])->filter(fn ($c) => $byId->has($c['id']))->values()->all();

        // ── Partners by cards made
        $partners = User::whereIn('role', ['agent', 'franchise'])
            ->withCount('agentCards')
            ->withSum('agentCards as revenue_sum', 'revenue')
            ->orderByDesc('agent_cards_count')
            ->limit(10)
            ->get(['id', 'name', 'role'])
            ->filter(fn ($p) => $p->agent_cards_count > 0)
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'type' => ($p->role instanceof \BackedEnum ? $p->role->value : $p->role) === 'franchise' ? 'franchises' : 'agents',
                'cards' => (int) $p->agent_cards_count,
                'revenue' => round((float) $p->revenue_sum, 2),
            ])->values()->all();

        $bySource = ['admin' => 0, 'agents' => 0, 'franchises' => 0];
        foreach ($cards as $c) {
            $bySource[$c->source]++;
        }

        return [
            'days' => $days,
            'totals' => [
                'cards' => $cards->count(),
                'live' => $status['live'],
                'agents' => User::where('role', 'agent')->count(),
                'franchises' => User::where('role', 'franchise')->count(),
                'staff' => User::where('role', 'franchise_staff')->count(),
                'revenue_12m' => round(array_sum(array_map(fn ($m) => $m['admin'] + $m['agents'] + $m['franchises'], $money)), 2),
                'views' => array_sum(array_column($daily, 'views')),
                'taps' => array_sum(array_column($daily, 'taps')),
            ],
            'by_source' => $bySource,
            'status' => $status,
            'cards_monthly' => array_values($months),
            'money_monthly' => array_map(fn ($m) => ['month' => $m['month'], 'admin' => round($m['admin'], 2), 'agents' => round($m['agents'], 2), 'franchises' => round($m['franchises'], 2)], array_values($money)),
            'daily' => array_values($daily),
            'top_cards' => $topCards,
            'partners' => $partners,
            'templates' => $cards->groupBy(fn ($c) => $c->template_id ?: 'unknown')->map(fn ($g, $id) => ['template' => $id, 'cards' => $g->count()])->sortByDesc('cards')->values()->all(),
        ];
    }
}
