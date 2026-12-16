<?php

namespace App\Http\Controllers\Api\V1\Franchise;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FranchiseCardPlanService;
use App\Services\FranchiseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The franchise's own card plans and selling prices. Everyone in the franchise can list the active
 * plans (to sell them); only the owner adds, edits or deactivates them.
 */
class FranchiseCardPlanController extends Controller
{
    public function __construct(private readonly FranchiseCardPlanService $plans)
    {
    }

    private function owner(Request $request): User
    {
        return $request->attributes->get('franchise_owner');
    }

    public function index(Request $request): JsonResponse
    {
        // Staff only see what they can sell; the owner also sees deactivated plans.
        $activeOnly = ! FranchiseService::isOwner($request->user()) || $request->boolean('active');

        return response()->json(['success' => true, 'data' => $this->plans->list($this->owner($request), $activeOnly)]);
    }

    public function store(Request $request): JsonResponse
    {
        $plan = $this->plans->create($this->owner($request), $request->validate($this->rules(true)));

        return response()->json(['success' => true, 'data' => $plan, 'message' => 'Plan added.'], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $plan = $this->plans->update($this->owner($request), $id, $request->validate($this->rules(false)));

        return response()->json(['success' => true, 'data' => $plan, 'message' => $plan->is_active ? 'Plan saved.' : 'Plan deactivated.']);
    }

    /** @return array<string, string> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$req}|string|min:2|max:100",
            'price' => "{$req}|numeric|min:0|max:1000000",
            'months' => "{$req}|integer|min:1|max:120",
            'description' => 'nullable|string|max:300',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
