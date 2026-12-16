<?php

namespace App\Services;

use App\Enums\AgentPricingModel;
use App\Enums\SessionRevocationReason;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentCard;
use App\Models\AgentCommissionConfig;
use App\Models\AgentPaymentRecord;
use App\Models\AgentQuota;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AgentService
{
    /**
     * List all agents with pagination, search, and filtering.
     *
     * @param array{search?: string, status?: string, per_page?: int} $filters
     */
    public function listAgents(array $filters = [], UserRole $role = UserRole::Agent): LengthAwarePaginator
    {
        $query = User::where('role', $role)
            ->with(['agentQuota', 'commissionConfig', 'agentSite:id,agent_id,slug,domain,domain_status,published,landing_disabled']);

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    /**
     * Create a new agent with quota and commission config.
     */
    public function createAgent(array $data, UserRole $role = UserRole::Agent): User
    {
        return DB::transaction(function () use ($data, $role) {
            // Create user with agent role
            // forceCreate: email_verified_at is not mass-assignable; admin-created agents start verified.
            $agent = User::forceCreate([
                'name' => $data['name'],
                'email' => strtolower(trim($data['email'])),
                'mobile' => !empty($data['mobile']) ? trim($data['mobile']) : null,
                'password' => Hash::make($data['password']),
                'role' => $role,
                'status' => UserStatus::Active,
                'email_verified_at' => now(),
            ]);

            // Create agent quota
            AgentQuota::create([
                'agent_id' => $agent->id,
                'card_limit' => $data['card_limit'] ?? 0,
                'cards_used' => 0,
                'restore_on_delete' => $data['restore_on_delete'] ?? true,
            ]);

            // Create agent-specific commission config
            // Franchises: a one-time franchise fee means no charge per card. An empty price is ₹0 for a
            // franchise (never a hidden default); agents keep the old ₹500 default.
            $franchiseFee = isset($data['franchise_fee']) && $data['franchise_fee'] !== '' ? (float) $data['franchise_fee'] : null;
            $cardPrice = $franchiseFee !== null ? 0 : ($data['card_price'] ?? ($role === UserRole::Franchise ? 0 : 500));
            // Franchises pay (a fee or a price per card) and never earn an agent commission.
            $agentCommission = $role === UserRole::Franchise ? 0 : ($data['agent_commission'] ?? 200);
            $adminProfit = $cardPrice - $agentCommission;

            AgentCommissionConfig::create([
                'agent_id' => $agent->id,
                'card_price' => $cardPrice,
                'franchise_fee' => $franchiseFee,
                'agent_commission' => $agentCommission,
                'admin_profit' => max(0, $adminProfit),
                'pricing_model' => $data['pricing_model'] ?? AgentPricingModel::Fixed,
            ]);

            $agent->load(['agentQuota', 'commissionConfig']);

            return $agent;
        });
    }

    /**
     * Update an existing agent's details, quota, and/or commission config.
     */
    public function updateAgent(User $agent, array $data): User
    {
        if (FranchiseService::roleOf($agent) === UserRole::Franchise && array_key_exists('agent_commission', $data)) {
            $data['agent_commission'] = 0;
        }

        return DB::transaction(function () use ($agent, $data) {
            // Update user fields
            $userFields = [];
            foreach (['name', 'email', 'mobile'] as $field) {
                if (isset($data[$field])) {
                    $userFields[$field] = $data[$field];
                }
            }
            if (isset($data['status'])) {
                $userFields['status'] = UserStatus::from($data['status']);
            }
            if (isset($userFields['email'])) {
                $userFields['email'] = strtolower(trim((string) $userFields['email']));
            }
            // The edit form always sends the email, so only a different address counts as a change.
            $credentialsChanged = (isset($userFields['email']) && $userFields['email'] !== strtolower((string) $agent->email))
                || !empty($data['password']);
            if (!empty($data['password'])) {
                $userFields['password'] = Hash::make($data['password']);
            }
            if (!empty($userFields)) {
                $agent->update($userFields);
            }
            // New login details: end every existing login so only the new ones work.
            if ($credentialsChanged) {
                app(AccountSessionService::class)->signOutEverywhere($agent, SessionRevocationReason::AdminAction->value);
            }

            // Update quota if provided
            if (isset($data['card_limit']) || isset($data['restore_on_delete'])) {
                $quota = $agent->agentQuota;
                if (!$quota) {
                    $quota = new AgentQuota(['agent_id' => $agent->id]);
                }
                if (isset($data['card_limit'])) {
                    if ((int) $data['card_limit'] < (int) $quota->cards_used) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'card_limit' => ["The card limit can't be lower than the {$quota->cards_used} cards already made."],
                        ]);
                    }
                    $quota->card_limit = $data['card_limit'];
                }
                if (isset($data['restore_on_delete'])) {
                    $quota->restore_on_delete = $data['restore_on_delete'];
                }
                $quota->save();
            }

            // Update commission config if provided
            // Switching to a one-time franchise fee: no charge per card from now on. Sending
            // franchise_fee = null switches back to charging per card.
            if (array_key_exists('franchise_fee', $data)) {
                $config = $agent->commissionConfig ?? new AgentCommissionConfig(['agent_id' => $agent->id, 'agent_commission' => 0]);
                $config->franchise_fee = $data['franchise_fee'] === null || $data['franchise_fee'] === '' ? null : (float) $data['franchise_fee'];
                if ($config->franchise_fee !== null) {
                    $config->card_price = 0;
                    $data['card_price'] = 0;
                }
                $config->admin_profit = (float) $config->card_price - (float) $config->agent_commission;
                $config->save();
                $agent->setRelation('commissionConfig', $config);
            }

            if (isset($data['card_price']) || isset($data['agent_commission'])) {
                $config = $agent->commissionConfig;
                if (!$config) {
                    $config = new AgentCommissionConfig(['agent_id' => $agent->id]);
                }
                if (isset($data['card_price'])) {
                    $config->card_price = $data['card_price'];
                }
                if (isset($data['agent_commission'])) {
                    $config->agent_commission = $data['agent_commission'];
                }
                $config->admin_profit = $config->card_price - $config->agent_commission;
                if (isset($data['pricing_model'])) {
                    $config->pricing_model = $data['pricing_model'];
                }
                $config->save();
            }

            $agent->load(['agentQuota', 'commissionConfig']);

            return $agent;
        });
    }

    /**
     * Activate an agent account.
     */
    public function activateAgent(User $agent): User
    {
        $agent->update(['status' => UserStatus::Active]);

        return $agent->fresh(['agentQuota', 'commissionConfig']);
    }

    /**
     * Deactivate (suspend) an agent account.
     */
    public function deactivateAgent(User $agent): User
    {
        $agent->update(['status' => UserStatus::Suspended]);

        return $agent->fresh(['agentQuota', 'commissionConfig']);
    }

    /**
     * Soft-delete an agent and cascade to related records.
     * Application-managed cascade — not relying on MySQL FK CASCADE.
     */
    public function deleteAgent(User $agent): void
    {
        $ownUsernames = \App\Models\Profile::where('user_id', $agent->id)->pluck('username')->filter()->all();

        DB::transaction(function () use ($agent) {
            // Customers keep their live cards: they move to the admin (Admin Direct Cards).
            User::where('role', UserRole::User->value)->where('agent_id', $agent->id)->update(['agent_id' => null]);

            // The agent's own profile goes with the account (soft deletes are cascaded in app code).
            \App\Models\Profile::where('user_id', $agent->id)->get()->each(fn ($profile) => $profile->delete());

            // Soft-delete agent's cards
            $agent->agentCards()->each(function (AgentCard $card) {
                $card->delete();
            });

            // Soft-delete quota and commission config
            $agent->agentQuota?->delete();
            $agent->commissionConfig?->delete();

            // Soft-delete transactions and payments
            $agent->agentTransactions()->delete();
            $agent->agentPayments()->delete();

            // Suffix email upon soft delete so the original email is immediately freed for re-creation
            $originalEmail = $agent->email;
            $agent->email = 'deleted_' . time() . '_' . $originalEmail;
            $agent->save();

            // Soft-delete the agent user
            $agent->delete();
        });

        foreach ($ownUsernames as $username) {
            try {
                app(\App\Services\PublicProfileCacheService::class)->invalidateProfile($username);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("[AgentService] Profile cache invalidation error: {$e->getMessage()}");
            }
        }
    }

    /**
     * Get detailed performance stats for a single agent.
     */
    public function getAgentPerformance(User $agent): array
    {
        $cards = $agent->agentCards();

        return [
            'total_cards' => $cards->count(),
            'active_cards' => (clone $cards)->where('status', 'active')->count(),
            'inactive_cards' => (clone $cards)->where('status', 'inactive')->count(),
            'total_revenue' => (float) (clone $cards)->sum('revenue'),
            'total_commission' => (float) (clone $cards)->sum('agent_commission'),
            'total_profit' => (float) (clone $cards)->sum('admin_profit'),
            'quota' => $agent->agentQuota,
            'commission_config' => $agent->commissionConfig,
        ];
    }

    /**
     * Get aggregated stats for the admin agent dashboard.
     */
    public function getAdminAgentDashboard(): array
    {
        $totalAgents = User::where('role', UserRole::Agent)->count();
        $activeAgents = User::where('role', UserRole::Agent)
            ->where('status', UserStatus::Active)
            ->count();

        // Agents only: franchise cards are accounted for in the franchise pages.
        $totalCards = self::agentCards()->count();
        $totalRevenue = (float) self::agentCards()->sum('revenue');
        $totalProfit = (float) self::agentCards()->sum('admin_profit');
        $totalCommission = (float) self::agentCards()->sum('agent_commission');

        // Pending payments = total commission earned − total commission paid out
        $paidCommission = (float) AgentPaymentRecord::where('status', 'paid')->sum('amount');

        return [
            'total_agents' => $totalAgents,
            'active_agents' => $activeAgents,
            'total_agent_cards' => $totalCards,
            'total_revenue' => $totalRevenue,
            'total_profit' => $totalProfit,
            'total_commission' => $totalCommission,
            'pending_payments' => max(0, $totalCommission - $paidCommission),
        ];
    }

    /** Cards made by agents (not franchises), for the admin's agent money pages. */
    public static function agentCards(): \Illuminate\Database\Eloquent\Builder
    {
        return AgentCard::query()->whereHas('agent', fn ($q) => $q->where('role', UserRole::Agent->value));
    }

    /**
     * Get agent performance table data for admin dashboard.
     *
     * @return array<int, array{agent: User, cards_created: int, card_limit: int, revenue: float, profit: float}>
     */
    public function getAgentPerformanceTable(): array
    {
        $agents = User::where('role', UserRole::Agent)
            ->with(['agentQuota', 'commissionConfig'])
            ->withCount('agentCards')
            ->withSum('agentCards as revenue_sum', 'revenue')
            ->withSum('agentCards as profit_sum', 'admin_profit')
            ->withSum('agentCards as commission_sum', 'agent_commission')
            ->orderByDesc('agent_cards_count')
            ->get();

        return $agents->map(function (User $agent) {
            return [
                'agent' => $agent,
                'cards_created' => $agent->agent_cards_count ?? 0,
                'card_limit' => $agent->agentQuota?->card_limit ?? 0,
                'revenue' => (float) ($agent->revenue_sum ?? 0),
                'profit' => (float) ($agent->profit_sum ?? 0),
                'commission' => (float) ($agent->commission_sum ?? 0),
            ];
        })->toArray();
    }
}

