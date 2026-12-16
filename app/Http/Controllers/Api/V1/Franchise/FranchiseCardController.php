<?php

namespace App\Http\Controllers\Api\V1\Franchise;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\AgentCard;
use App\Models\Profile;
use App\Models\User;
use App\Services\AgentCardService;
use App\Services\AgentSiteService;
use App\Services\FranchiseService;
use App\Services\UsernameChangeService;
use App\Services\UsernameService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Franchise cards. The owner sees every card; staff see only the cards they made. */
class FranchiseCardController extends Controller
{
    public function __construct(
        private readonly FranchiseService $franchises,
        private readonly AgentCardService $cards,
    ) {
    }

    private function owner(Request $request): User
    {
        return $request->attributes->get('franchise_owner');
    }

    /** @return array<string, mixed> */
    private function present(AgentCard $card): array
    {
        $username = $card->profile?->username;

        return $card->toArray() + [
            'public_url' => $username ? app(AgentSiteService::class)->cardUrlFor($username, null) : null,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->franchises->listCards($this->owner($request), $request->user(), [
            'search' => $request->query('search'),
            'status' => $request->query('status'),
            'created_by' => $request->query('created_by'),
            'per_page' => $request->query('per_page', 15),
        ]);

        return response()->json([
            'success' => true,
            'data' => array_map(fn (AgentCard $c) => $this->present($c), $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function limits(Request $request): JsonResponse
    {
        $quota = $this->owner($request)->agentQuota;

        return response()->json(['success' => true, 'data' => [
            'card_limit' => $quota?->card_limit ?? 0,
            'cards_used' => $quota?->cards_used ?? 0,
            'remaining_credits' => $quota?->remainingCredits() ?? 0,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_name' => 'required|string|min:2|max:150',
            'customer_email' => 'required|email|max:255|unique:users,email',
            'customer_phone' => 'nullable|string|max:20',
            'username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z0-9_-]+$/', 'unique:profiles,username', UsernameService::notReservedRule()],
            'display_name' => 'sometimes|string|min:2|max:150',
            'card_name' => 'sometimes|string|max:150',
            'bio' => 'nullable|string|max:500',
            'template_id' => 'nullable|string',
            'password' => 'required|string|min:8',
            'notes' => 'nullable|string|max:500',
            'sale_amount' => 'nullable|numeric|min:0|max:1000000',
            // Owner only: who took the order (themselves or a staff member). Ignored for staff.
            'taken_by_id' => 'nullable|string|size:26',
            'validity_plan_id' => 'nullable|string|max:26',
            // The franchise's own plan: sets the price (sale_amount defaults to it) and the expiry.
            'franchise_plan_id' => 'nullable|string|size:26',
            // Owner only: show "Made with Tapwo" on the card. Ignored for staff.
            'show_branding' => 'sometimes|boolean',
        ]);

        try {
            $card = $this->franchises->createCard($this->owner($request), $request->user(), $validated);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'CARD_LIMIT_EXCEEDED', 'message' => 'No card credits left for this franchise. Ask the administrator for more credits.'],
            ], Response::HTTP_FORBIDDEN);
        }

        if ($request->has('show_branding') && \App\Support\BrandingControl::canSetOnCreate($request->user())) {
            $card->profile?->forceFill(['hide_branding' => ! $request->boolean('show_branding')])->save();
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($card),
            'message' => 'Digital card created successfully.',
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);
        $card->load(['profile', 'customerUser:id,name,email,mobile,status,expires_at,validity_label', 'createdBy' => fn ($q) => $q->withTrashed()->select('id', 'name', 'role')]);

        return response()->json(['success' => true, 'data' => $this->present($card)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);
        $validated = $request->validate([
            'card_name' => 'sometimes|string|max:150',
            'customer_name' => 'sometimes|string|max:150',
            'customer_email' => 'sometimes|email|max:255',
            'customer_phone' => 'nullable|string|max:20',
            'notes' => 'nullable|string|max:500',
            // Only applied for the franchise owner (see FranchiseService::updateCard).
            'sale_amount' => 'nullable|numeric|min:0|max:1000000',
            'staff_commission' => 'nullable|numeric|min:0|max:1000000',
            'taken_by_id' => 'nullable|string|size:26',
        ]);

        $card = $this->franchises->updateCard($card, $request->user(), $validated);

        return response()->json(['success' => true, 'data' => $this->present($card), 'message' => 'Card updated.']);
    }

    /** Owner only (route middleware). */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);
        $this->cards->deleteCard($card);

        return response()->json(['success' => true, 'message' => 'Card deleted.']);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);

        return response()->json(['success' => true, 'data' => $this->cards->activateCard($card), 'message' => 'Card published.']);
    }

    public function unpublish(Request $request, string $id): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);

        return response()->json(['success' => true, 'data' => $this->cards->deactivateCard($card), 'message' => 'Card unpublished.']);
    }

    /** Opens the card's customer account in the studio ("Edit card design"). */
    public function impersonate(Request $request, string $id): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);
        $result = $this->cards->signInAsCardCustomer($request->user(), $card, 'franchise');

        return response()->json([
            'success' => true,
            'data' => [
                'user' => new UserResource($result['user']),
                'card' => $result['card'],
                'redirect_url' => $result['redirect_url'],
            ],
            'message' => 'Opened the customer card.',
        ]);
    }

    public function username(Request $request, string $id, UsernameChangeService $usernames): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);
        $profile = Profile::find($card->profile_id) ?? throw new NotFoundHttpException('This card has no profile.');
        $data = $request->validate(['username' => ['required', 'string', 'max:60']]);
        $old = $profile->username;
        $updated = $usernames->change($profile, $data['username'], $request->user());

        return response()->json([
            'success' => true,
            'data' => ['username' => $updated->username, 'previous_username' => $old, 'version' => $updated->version],
            'message' => $updated->username === $old ? 'No change.' : 'Card address updated. The old address forwards to the new one.',
        ]);
    }

    /** The plans the admin allowed this franchise (with its default), for new cards and renewals. */
    public function plans(Request $request, \App\Services\FranchisePlanService $plans): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $plans->plansFor($this->owner($request))]);
    }

    /** Cards (that this person may see) that have expired or expire within a week. */
    public function expiring(Request $request, \App\Services\CardExpiryService $expiry): JsonResponse
    {
        $scope = $this->franchises->cardScope($this->owner($request), $request->user());

        // ?days=30 for the Renewals page (default: the 7-day alert window).
        return response()->json(['success' => true, 'data' => $expiry->summary($scope, (int) $request->query('days', \App\Services\CardExpiryService::SOON_DAYS))]);
    }

    /** Renew a card with one of the admin's plans (owner: any franchise card; staff: their own). */
    public function renew(Request $request, string $id, \App\Services\CardExpiryService $expiry): JsonResponse
    {
        $card = $this->franchises->findCard($this->owner($request), $request->user(), $id);
        $data = $request->validate([
            // One of the admin's plans, or one of the franchise's own plans.
            'validity_plan_id' => 'required_without:franchise_plan_id|nullable|string|max:26',
            'franchise_plan_id' => 'required_without:validity_plan_id|nullable|string|size:26',
            // What the customer paid for the renewal (defaults to the plan price). All of it is franchise money.
            'amount' => 'nullable|numeric|min:0|max:10000000',
        ]);
        $plan = ! empty($data['franchise_plan_id'])
            ? app(\App\Services\FranchiseCardPlanService::class)->usablePlan($this->owner($request), $data['franchise_plan_id'])
            : app(\App\Services\FranchisePlanService::class)->allowedPlan($this->owner($request), $data['validity_plan_id']);

        $expiresAt = $this->franchises->renewCard($this->owner($request), $request->user(), $card, $plan, isset($data['amount']) ? (float) $data['amount'] : null);
        $card->load(['profile', 'customerUser:id,name,email,mobile,status,expires_at,validity_label', 'createdBy' => fn ($q) => $q->withTrashed()->select('id', 'name', 'role')]);

        return response()->json([
            'success' => true,
            'data' => $this->present($card->fresh(['profile', 'customerUser:id,name,email,mobile,status,expires_at,validity_label', 'createdBy:id,name,role'])),
            'message' => 'Renewed until '.$expiresAt->format('j M Y').'.',
        ]);
    }
}
