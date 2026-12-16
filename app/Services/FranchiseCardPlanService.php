<?php

namespace App\Services;

use App\Models\FranchiseCardPlan;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A franchise's own card plans ("Basic Card – ₹300", "Premium – ₹500") and their selling prices.
 * Every lookup is scoped to the franchise, so one franchise can never see or use another's plans.
 * These prices are franchise money only: they never change admin packages or admin revenue.
 */
class FranchiseCardPlanService
{
    /** @return Collection<int, FranchiseCardPlan> */
    public function list(User $owner, bool $activeOnly = false): Collection
    {
        return FranchiseCardPlan::where('franchise_id', $owner->id)
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderByDesc('is_active')
            ->orderBy('price')
            ->get();
    }

    public function find(User $owner, string $id): FranchiseCardPlan
    {
        return FranchiseCardPlan::where('franchise_id', $owner->id)->findOrFail($id);
    }

    /** An active plan of this franchise, or a validation error. */
    public function usablePlan(User $owner, string $id): FranchiseCardPlan
    {
        $plan = FranchiseCardPlan::where('franchise_id', $owner->id)->where('is_active', true)->find($id);
        if (! $plan) {
            throw ValidationException::withMessages(['franchise_plan_id' => ['Pick one of your active plans.']]);
        }

        return $plan;
    }

    /** @param array{name: string, price: float|string, months: int, description?: ?string, is_active?: bool} $data */
    public function create(User $owner, array $data): FranchiseCardPlan
    {
        $this->assertUniqueName($owner, $data['name']);

        return FranchiseCardPlan::create([
            'franchise_id' => $owner->id,
            'name' => trim($data['name']),
            'price' => round((float) $data['price'], 2),
            'months' => (int) $data['months'],
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /** Changes apply to cards sold from now on; cards already sold keep the amount they were sold for. */
    public function update(User $owner, string $id, array $data): FranchiseCardPlan
    {
        $plan = $this->find($owner, $id);
        if (isset($data['name'])) {
            $this->assertUniqueName($owner, $data['name'], $plan->id);
            $data['name'] = trim($data['name']);
        }
        if (isset($data['price'])) {
            $data['price'] = round((float) $data['price'], 2);
        }
        $plan->fill(array_intersect_key($data, array_flip(['name', 'price', 'months', 'description', 'is_active'])))->save();

        return $plan;
    }

    private function assertUniqueName(User $owner, string $name, ?string $exceptId = null): void
    {
        $taken = FranchiseCardPlan::where('franchise_id', $owner->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => ['You already have a plan with this name.']]);
        }
    }
}
