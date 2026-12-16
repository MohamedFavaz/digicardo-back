<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AgentService;
use App\Services\FranchiseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Admin: create and manage franchises (card limit, price per card, status). */
class AdminFranchiseController extends Controller
{
    public function __construct(
        private readonly FranchiseService $franchises,
        private readonly AgentService $agents,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->franchises->listFranchises([
            'search' => $request->query('search'),
            'status' => $request->query('status'),
            'per_page' => $request->query('per_page', 15),
        ]);

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'mobile' => 'nullable|string|min:10|max:20',
            'password' => 'required|string|min:8',
            // With a package the credits come from the package, so no limit needs to be typed.
            'card_limit' => 'required_without:franchise_package_id|nullable|integer|min:0|max:100000',
            'card_price' => 'nullable|numeric|min:0',
            // One-time franchise fee: when given, the franchise is not charged per card.
            'franchise_fee' => 'nullable|numeric|min:0|max:100000000',
            'agent_commission' => 'nullable|numeric|min:0',
            'restore_on_delete' => 'nullable|boolean',
            // Sell a package straight away: bills it and adds its credits (payment recorded separately).
            'franchise_package_id' => 'nullable|string|size:26|exists:franchise_packages,id',
        ]);
        $validated['card_limit'] = (int) ($validated['card_limit'] ?? 0);
        if (empty($validated['franchise_package_id']) && $validated['card_limit'] < 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['card_limit' => ['Give at least 1 card credit, or choose a package.']]);
        }

        $franchise = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $request) {
            $franchise = $this->franchises->createFranchise($validated);
            if (! empty($validated['franchise_package_id'])) {
                app(\App\Services\FranchisePackageService::class)->sell(
                    $request->user(),
                    $franchise,
                    \App\Models\FranchisePackage::findOrFail($validated['franchise_package_id'])
                );
            }

            return $franchise->fresh(['agentQuota', 'commissionConfig']);
        });

        return response()->json(['success' => true, 'data' => $franchise, 'message' => 'Franchise created.'], Response::HTTP_CREATED);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->franchises->franchiseDetail($this->franchises->findFranchise($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);
        if ($request->has('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }
        $validated = $request->validate([
            'name' => 'sometimes|string|min:2|max:100',
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($franchise->id)->whereNull('deleted_at')],
            'mobile' => 'nullable|string|min:10|max:20',
            'password' => 'nullable|string|min:8',
            'status' => 'sometimes|string|in:active,suspended',
            'card_limit' => 'sometimes|integer|min:0|max:100000',
            'card_price' => 'nullable|numeric|min:0',
            'franchise_fee' => 'nullable|numeric|min:0|max:100000000',
            'agent_commission' => 'nullable|numeric|min:0',
            'restore_on_delete' => 'nullable|boolean',
        ]);

        $franchise = $this->agents->updateAgent($franchise, $validated);
        $this->franchises->syncFeeSale($franchise);

        return response()->json(['success' => true, 'data' => $franchise, 'message' => 'Franchise updated.']);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->franchises->deleteFranchise($this->franchises->findFranchise($id));

        return response()->json(['success' => true, 'message' => 'Franchise deleted.']);
    }

    /** Plans & prices: which plans this franchise may sell, and its default. */
    public function plans(string $id, \App\Services\FranchisePlanService $plans): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $plans->adminView($this->franchises->findFranchise($id))]);
    }

    /** Body: {plan_ids: [...], default_plan_id}. An empty list = the franchise sees every active plan. */
    public function updatePlans(Request $request, string $id, \App\Services\FranchisePlanService $plans): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);
        $data = $request->validate([
            'plan_ids' => 'present|array|max:50',
            'plan_ids.*' => 'string|size:26',
            'default_plan_id' => 'nullable|string|size:26',
        ]);
        $plans->assign($franchise, $data['plan_ids'], $data['default_plan_id'] ?? null);

        return response()->json(['success' => true, 'data' => $plans->adminView($franchise), 'message' => 'Franchise plans saved.']);
    }

    /** Billed / received / due, and the payments the admin recorded. */
    public function payments(string $id, \App\Services\FranchiseBillingService $billing): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);

        return response()->json(['success' => true, 'data' => ['summary' => $billing->summary($franchise), 'payments' => $billing->payments($franchise)]]);
    }

    public function recordPayment(Request $request, string $id, \App\Services\FranchiseBillingService $billing): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);
        $data = $request->validate([
            'amount' => 'required|numeric|min:1|max:100000000',
            'method' => 'nullable|string|max:40',
            'reference' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:500',
            'paid_on' => 'nullable|date|before_or_equal:today',
        ]);
        $payment = $billing->record($franchise, $request->user(), $data);

        return response()->json(['success' => true, 'data' => ['payment' => $payment, 'summary' => $billing->summary($franchise)], 'message' => 'Payment recorded.'], Response::HTTP_CREATED);
    }

    public function deletePayment(Request $request, string $id, string $paymentId, \App\Services\FranchiseBillingService $billing): JsonResponse
    {
        $franchise = $this->franchises->findFranchise($id);
        $billing->delete($franchise, $paymentId, $request->user());

        return response()->json(['success' => true, 'data' => ['summary' => $billing->summary($franchise)], 'message' => 'Payment removed.']);
    }
}
