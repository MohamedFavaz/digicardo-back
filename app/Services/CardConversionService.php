<?php

namespace App\Services;

use App\Enums\AgentCardStatus;
use App\Enums\AgentTransactionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\AgentTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Converts an Admin Direct Card into an agent or franchise.
 *
 * A new partner account (agent or franchise owner) is created with its own login, card limit and
 * pricing. The card's customer account is handed to that partner: it becomes the partner's first
 * card (using one credit) and from then on is managed from the partner's panel. One-way.
 *
 * Finance is optional: with record_sale the hand-over is booked like a normal card sale (revenue,
 * agent commission, admin profit and a CardSale ledger entry); without it the card is recorded at 0.
 */
class CardConversionService
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly FranchiseService $franchises,
        private readonly AdminAuditService $audit,
    ) {
    }

    /**
     * @param array{
     *   type: 'agent'|'franchise', name: string, email: string, mobile?: ?string, password: string,
     *   card_limit: int, card_price?: ?float, agent_commission?: ?float, franchise_fee?: ?float,
     *   restore_on_delete?: ?bool, record_sale?: ?bool, sale_amount?: ?float, sale_commission?: ?float
     * } $data
     * @return array{partner: User, card: AgentCard}
     */
    public function convert(User $admin, string $userId, array $data): array
    {
        $customer = User::with('profile')->findOrFail($userId);

        $role = $customer->role instanceof UserRole ? $customer->role : UserRole::tryFrom((string) $customer->role);
        if ($role !== UserRole::User || $customer->agent_id !== null) {
            throw ValidationException::withMessages([
                'user' => ['Only Admin Direct Cards can be converted. This card already belongs to an agent or franchise.'],
            ]);
        }
        if (! $customer->profile) {
            throw ValidationException::withMessages(['user' => ['This account has no card to convert.']]);
        }

        $isFranchise = $data['type'] === 'franchise';

        return DB::transaction(function () use ($admin, $customer, $data, $isFranchise) {
            $partner = $isFranchise
                ? $this->franchises->createFranchise($data)
                : $this->agents->createAgent($data, UserRole::Agent);

            $quota = $partner->agentQuota()->lockForUpdate()->first();
            if (! $quota || ! $quota->hasAvailableCredits()) {
                throw ValidationException::withMessages(['card_limit' => ['The card limit must leave room for this card.']]);
            }

            // Finance: booked as a card sale only when the admin asks for it.
            $record = (bool) ($data['record_sale'] ?? false);
            $config = $partner->commissionConfig;
            $revenue = $record ? round((float) ($data['sale_amount'] ?? $config?->card_price ?? 0), 2) : 0.0;
            // Franchises never earn an agent commission.
            $commission = $record && ! $isFranchise
                ? round((float) ($data['sale_commission'] ?? $config?->agent_commission ?? 0), 2)
                : 0.0;
            if ($commission > $revenue) {
                throw ValidationException::withMessages(['sale_commission' => ['Commission cannot be more than the sale amount.']]);
            }

            $customer->forceFill(['agent_id' => $partner->id])->save();

            $status = ($customer->status instanceof UserStatus ? $customer->status : UserStatus::tryFrom((string) $customer->status)) === UserStatus::Active
                ? AgentCardStatus::Active
                : AgentCardStatus::Suspended;

            $card = AgentCard::create([
                'agent_id' => $partner->id,
                'created_by_id' => $isFranchise ? $partner->id : null,
                'customer_user_id' => $customer->id,
                'profile_id' => $customer->profile->id,
                'card_name' => $customer->profile->display_name ?: $customer->name,
                'customer_name' => $customer->name,
                'customer_email' => $customer->email,
                'customer_phone' => $customer->mobile,
                'status' => $status,
                'revenue' => $revenue,
                'agent_commission' => $commission,
                'admin_profit' => $revenue - $commission,
                'staff_commission' => 0,
                'notes' => 'Converted from Admin Direct Card.',
            ]);

            $quota->increment('cards_used');

            if ($record) {
                AgentTransaction::create([
                    'agent_id' => $partner->id,
                    'agent_card_id' => $card->id,
                    'type' => AgentTransactionType::CardSale,
                    'amount' => $revenue,
                    'description' => "Card converted from Admin Direct: {$card->card_name}",
                ]);
            }

            $this->audit->log($admin, 'card.converted_to_'.($isFranchise ? 'franchise' : 'agent'), 'user', $customer->id, [
                'partner_id' => $partner->id,
                'partner_email' => $partner->email,
                'card_id' => $card->id,
                'username' => $customer->profile->username,
                'recorded_sale' => $record,
                'revenue' => $revenue,
                'agent_commission' => $commission,
            ]);

            return ['partner' => $partner->fresh(['agentQuota', 'commissionConfig']), 'card' => $card];
        });
    }
}
