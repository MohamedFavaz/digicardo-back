<?php

namespace App\Services;

use App\Models\FranchisePlan;
use App\Models\User;
use App\Models\ValidityPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which validity plans each franchise may sell, chosen by the admin on "Plans & prices".
 * No assignment = every active plan (default: the 1-year plan when there is one).
 */
class FranchisePlanService
{
    public function __construct(private readonly ValidityPlanService $plans)
    {
    }

    /**
     * Active plans this franchise may use, each with `is_default`.
     *
     * @return Collection<int, array{id: string, name: string, months: int, price: float, currency_symbol: string, is_default: bool}>
     */
    public function plansFor(User $owner): Collection
    {
        $assigned = FranchisePlan::where('franchise_id', $owner->id)->get()->keyBy('validity_plan_id');
        $active = $this->plans->listActive();

        if ($assigned->isNotEmpty()) {
            $active = $active->filter(fn (ValidityPlan $p) => $assigned->has($p->id))->values();
        }
        $defaultId = $assigned->firstWhere('is_default', true)?->validity_plan_id
            ?? $active->firstWhere('months', 12)?->id
            ?? $active->first()?->id;

        return $active->map(fn (ValidityPlan $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'months' => $p->months,
            'price' => (float) $p->price,
            'currency_symbol' => $p->currency_symbol,
            'is_default' => $p->id === $defaultId,
        ])->values();
    }

    /** The plan if this franchise may use it; otherwise a validation error. */
    public function allowedPlan(User $owner, ?string $planId): ValidityPlan
    {
        if ($planId && $this->plansFor($owner)->contains('id', $planId)) {
            return ValidityPlan::findOrFail($planId);
        }

        throw ValidationException::withMessages(['validity_plan_id' => ['Pick one of the plans available to your franchise.']]);
    }

    /**
     * Admin view: every plan with whether this franchise has it and which is the default.
     *
     * @return array{custom: bool, plans: list<array<string, mixed>>}
     */
    public function adminView(User $owner): array
    {
        $assigned = FranchisePlan::where('franchise_id', $owner->id)->get()->keyBy('validity_plan_id');
        $effective = $this->plansFor($owner)->keyBy('id');

        return [
            // false = no choice made yet: the franchise sees every active plan.
            'custom' => $assigned->isNotEmpty(),
            'plans' => $this->plans->listAll()->map(fn (ValidityPlan $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'months' => $p->months,
                'price' => (float) $p->price,
                'currency_symbol' => $p->currency_symbol,
                'is_active' => (bool) $p->is_active,
                'assigned' => $assigned->has($p->id),
                'is_default' => (bool) ($effective[$p->id]['is_default'] ?? false),
            ])->values()->all(),
        ];
    }

    /**
     * Admin: set the franchise's plans and default. An empty list = back to "all active plans".
     *
     * @param list<string> $planIds
     */
    public function assign(User $owner, array $planIds, ?string $defaultId): void
    {
        $planIds = array_values(array_unique($planIds));
        $known = ValidityPlan::whereIn('id', $planIds)->pluck('id')->all();
        if (count($known) !== count($planIds)) {
            throw ValidationException::withMessages(['plan_ids' => ['One of these plans does not exist.']]);
        }
        if ($planIds && (! $defaultId || ! in_array($defaultId, $planIds, true))) {
            throw ValidationException::withMessages(['default_plan_id' => ['Choose the default from the ticked plans.']]);
        }

        DB::transaction(function () use ($owner, $planIds, $defaultId) {
            FranchisePlan::where('franchise_id', $owner->id)->delete();
            foreach ($planIds as $id) {
                FranchisePlan::create(['franchise_id' => $owner->id, 'validity_plan_id' => $id, 'is_default' => $id === $defaultId]);
            }
        });
    }
}
