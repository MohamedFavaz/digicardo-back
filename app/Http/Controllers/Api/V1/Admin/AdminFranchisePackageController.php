<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\FranchisePackage;
use App\Services\FranchiseBillingService;
use App\Services\FranchisePackageService;
use App\Services\FranchiseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admin: the franchise package catalogue, selling packages to franchises, and package figures. */
class AdminFranchisePackageController extends Controller
{
    public function __construct(
        private readonly FranchisePackageService $packages,
        private readonly FranchiseService $franchises,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->packages->list($request->boolean('active'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $package = $this->packages->create($request->user(), $request->validate($this->rules(true)));

        return response()->json(['success' => true, 'data' => $package, 'message' => 'Package created.'], Response::HTTP_CREATED);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $package = $this->packages->update($request->user(), FranchisePackage::findOrFail($id), $request->validate($this->rules(false)));

        return response()->json(['success' => true, 'data' => $package, 'message' => 'Package saved.']);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->packages->delete($request->user(), FranchisePackage::findOrFail($id));

        return response()->json(['success' => true, 'message' => 'Package deleted.']);
    }

    /** Accounts: package sales, money received, credits allocated/used/remaining, pending payments. */
    public function summary(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->packages->adminSummary()]);
    }

    /** Packages this franchise bought, with its billing and credit balance. */
    public function purchases(string $id, FranchiseBillingService $billing): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);
        $quota = $franchise->agentQuota;

        return response()->json(['success' => true, 'data' => [
            'purchases' => $this->packages->purchases($franchise),
            'billing' => $billing->summary($franchise),
            'credits' => [
                'card_limit' => (int) ($quota?->card_limit ?? 0),
                'cards_used' => (int) ($quota?->cards_used ?? 0),
                'remaining' => (int) ($quota?->remainingCredits() ?? 0),
            ],
        ]]);
    }

    /** Sell a package: bills the franchise and adds the credits (payment is recorded separately). */
    public function sell(Request $request, string $id): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);
        $data = $request->validate([
            'franchise_package_id' => 'required|string|size:26',
            'purchased_on' => 'nullable|date|before_or_equal:today',
            'note' => 'nullable|string|max:500',
        ]);
        $purchase = $this->packages->sell($request->user(), $franchise, FranchisePackage::findOrFail($data['franchise_package_id']), $data);

        return response()->json(['success' => true, 'data' => $purchase, 'message' => "{$purchase->name} added: {$purchase->card_credits} card credits."], Response::HTTP_CREATED);
    }

    public function cancel(Request $request, string $id, string $purchaseId): JsonResponse
    {
        $this->packages->cancel($request->user(), $this->franchises->findFranchise($id), $purchaseId);

        return response()->json(['success' => true, 'message' => 'Package removed and its credits taken back.']);
    }

    /** @return array<string, string> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$req}|string|min:2|max:100",
            'price' => "{$req}|numeric|min:0|max:100000000",
            'card_credits' => "{$req}|integer|min:1|max:100000",
            'description' => 'nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
