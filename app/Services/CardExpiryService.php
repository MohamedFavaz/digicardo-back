<?php

namespace App\Services;

use App\Enums\NotificationCategory;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Models\AgentCard;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Card expiry for agent and franchise cards (the customer account's expires_at, set from the
 * admin's validity plan when the card was made): panel alerts and daily inbox notifications.
 */
class CardExpiryService
{
    public const SOON_DAYS = 7;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PublicProfileCacheService $cache,
    ) {
    }

    /**
     * Scheduled: turn off every card whose plan has run out. The card is hidden (and, for agent /
     * franchise cards, marked inactive) with an "expired" mark, so a renewal can turn it back on.
     *
     * @return int cards turned off
     */
    public function hideExpired(): int
    {
        $count = 0;
        \App\Models\Profile::query()
            ->where('is_public', true)
            ->whereNull('expired_hidden_at')
            ->whereHas('user', fn ($q) => $q->whereNotNull('expires_at')->where('expires_at', '<=', now()))
            ->orderBy('id')
            ->chunkById(200, function ($profiles) use (&$count) {
                foreach ($profiles as $profile) {
                    $profile->forceFill(['is_public' => false, 'expired_hidden_at' => now()])->save();
                    AgentCard::where('profile_id', $profile->id)->where('status', 'active')->update(['status' => 'inactive']);
                    $this->cache->invalidateProfile($profile);
                    $count++;
                }
            });

        return $count;
    }

    /** After a renewal: turn the card back on if (and only if) expiry turned it off. */
    public function restoreIfRenewed(User $customer): bool
    {
        $profile = \App\Models\Profile::where('user_id', $customer->id)->first();
        if (! $profile || ! $profile->expired_hidden_at || ! $customer->expires_at || $customer->expires_at->isPast()) {
            return false;
        }
        $profile->forceFill(['is_public' => true, 'expired_hidden_at' => null])->save();
        AgentCard::where('profile_id', $profile->id)->where('status', 'inactive')->update(['status' => 'active']);
        $this->cache->invalidateProfile($profile);

        return true;
    }

    /**
     * Renew a card's plan: adds the plan's months to the current expiry (or to today once it has
     * passed), re-activates the account and turns the card back on if expiry turned it off.
     */
    public function renew(User $customer, \App\Models\ValidityPlan $plan): Carbon
    {
        return $this->renewFor($customer, (int) $plan->months, $plan->name, (float) $plan->price);
    }

    /** Same as renew() for a plan that is not an admin validity plan (a franchise's own plan). */
    public function renewFor(User $customer, int $months, string $label, float $price): Carbon
    {
        $base = $customer->expires_at && $customer->expires_at->isFuture() ? $customer->expires_at : now();
        $expiresAt = Carbon::parse($base)->addMonths($months);

        $customer->forceFill([
            'expires_at' => $expiresAt,
            'validity_months' => $months,
            'validity_label' => $label,
            'plan_price_paid' => $price,
            'status' => 'active',
        ])->save();

        $this->restoreIfRenewed($customer->fresh());

        return $expiresAt;
    }

    /** True when this card's plan has run out. */
    public static function isExpired(?User $customer): bool
    {
        return $customer?->expires_at !== null && $customer->expires_at->isPast();
    }

    /**
     * Expired and soon-to-expire cards among $cards (an agent_cards query already scoped to what
     * the viewer may see).
     *
     * @return array{expired: int, expiring: int, cards: list<array<string, mixed>>}
     */
    public function summary(Builder $cards, int $days = self::SOON_DAYS): array
    {
        $days = max(1, min(90, $days));
        $rows = (clone $cards)
            ->join('users as customers', 'customers.id', '=', 'agent_cards.customer_user_id')
            ->whereNotNull('customers.expires_at')
            ->where('customers.expires_at', '<=', now()->addDays($days))
            ->orderBy('customers.expires_at')
            ->with(['profile:id,username', 'createdBy' => fn ($q) => $q->withTrashed()->select('id', 'name')])
            ->select('agent_cards.*', 'customers.expires_at as customer_expires_at', 'customers.validity_label as customer_plan')
            ->limit(200)
            ->get();

        $list = $rows->map(function (AgentCard $c) {
            $expires = Carbon::parse($c->getAttribute('customer_expires_at'));

            return [
                'id' => $c->id,
                'card_name' => $c->card_name,
                'username' => $c->profile?->username,
                'plan' => $c->getAttribute('customer_plan'),
                'expires_at' => $expires->toIso8601String(),
                'expired' => $expires->isPast(),
                'days_left' => $expires->isPast() ? 0 : (int) ceil(now()->diffInHours($expires) / 24),
                'created_by' => $c->createdBy?->name,
            ];
        })->values()->all();

        return [
            'expired' => count(array_filter($list, fn ($c) => $c['expired'])),
            'expiring' => count(array_filter($list, fn ($c) => ! $c['expired'])),
            'cards' => $list,
        ];
    }

    /**
     * Daily: one inbox notification per card when it is about to expire, and one when it has
     * expired — to the agent / franchise owner, and to the staff member who made it.
     *
     * @return int notifications sent
     */
    public function sendAlerts(): int
    {
        $sent = 0;
        AgentCard::query()
            ->join('users as customers', 'customers.id', '=', 'agent_cards.customer_user_id')
            ->whereNotNull('customers.expires_at')
            ->where('customers.expires_at', '<=', now()->addDays(self::SOON_DAYS))
            ->where('customers.expires_at', '>=', now()->subDays(30))
            ->with(['agent', 'createdBy'])
            ->select('agent_cards.*', 'customers.expires_at as customer_expires_at')
            ->orderBy('agent_cards.id')
            ->chunk(200, function ($cards) use (&$sent) {
                foreach ($cards as $card) {
                    $expires = Carbon::parse($card->getAttribute('customer_expires_at'));
                    $stage = $expires->isPast() ? 'expired' : 'expiring';
                    $people = collect([$card->agent, $card->createdBy])->filter()->unique('id');
                    foreach ($people as $person) {
                        $sent += $this->notifyOnce($person, $card, $stage, $expires) ? 1 : 0;
                    }
                }
            });

        return $sent;
    }

    private function notifyOnce(User $person, AgentCard $card, string $stage, Carbon $expires): bool
    {
        $already = Notification::where('user_id', $person->id)
            ->where('type', NotificationType::SystemAlert->value)
            ->where('data->card_id', $card->id)
            ->where('data->expiry_stage', $stage)
            ->exists();
        if ($already) {
            return false;
        }

        $role = $person->role instanceof UserRole ? $person->role->value : (string) $person->role;
        $panel = in_array($role, ['franchise', 'franchise_staff'], true) ? '/franchise' : '/agent';
        $title = $stage === 'expired' ? "Card expired: {$card->card_name}" : "Card expires soon: {$card->card_name}";
        $renewHint = $panel === '/franchise' ? 'Open the card and choose Renew.' : 'Contact the admin to renew it.';
        $body = $stage === 'expired'
            ? 'This card expired on '.$expires->format('j M Y').'. '.$renewHint
            : 'This card expires on '.$expires->format('j M Y').'. Remind your customer to renew.';

        $this->notifications->createForUser(
            $person,
            NotificationType::SystemAlert,
            NotificationCategory::System,
            $title,
            $body,
            ['card_id' => $card->id, 'expiry_stage' => $stage, 'link_url' => "{$panel}/cards/{$card->id}"],
            false,
        );

        return true;
    }
}
