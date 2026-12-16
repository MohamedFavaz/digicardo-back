<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateUserRoleRequest;
use App\Http\Requests\Admin\UpdateUserStatusRequest;
use App\Services\AdminUserService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected AdminUserService $adminUserService
    ) {}

    /**
     * List paginated users with search and filtering.
     */
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(5, (int) $request->query('per_page', 15)));
        $sortBy = (string) $request->query('sort_by', 'created_at');
        $sortDir = (string) $request->query('sort_dir', 'desc');

        $filters = [
            'search' => $request->query('search'),
            'role' => $request->query('role'),
            'status' => $request->query('status'),
            'email_verified' => $request->query('email_verified'),
            // made_by=admin: only customer cards the admin made (not agents, franchises or their customers).
            'made_by' => $request->query('made_by'),
        ];

        $paginator = $this->adminUserService->listUsers($filters, $page, $perPage, $sortBy, $sortDir);

        return $this->successResponse([
            'items' => $paginator->items(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    /**
     * Get user details for admin inspection.
     */
    public function show(string $id): JsonResponse
    {
        $data = $this->adminUserService->getUserDetails($id);

        return $this->successResponse($data);
    }

    /**
     * Update user account status (active, suspended, banned).
     */
    public function updateStatus(UpdateUserStatusRequest $request, string $id): JsonResponse
    {
        $user = $this->adminUserService->updateStatus(
            $request->user(),
            $id,
            $request->validated('status'),
            $request->validated('reason')
        );

        $statusValue = $user->status instanceof \App\Enums\UserStatus ? $user->status->value : (string) $user->status;

        return $this->successResponse(
            ['user_id' => $user->id, 'status' => $statusValue],
            ['message' => "User status updated to {$statusValue}."]
        );
    }

    /**
     * Update user role (user, moderator, admin).
     */
    public function updateRole(UpdateUserRoleRequest $request, string $id): JsonResponse
    {
        $user = $this->adminUserService->updateRole(
            $request->user(),
            $id,
            $request->validated('role'),
            $request->validated('reason')
        );

        $roleValue = $user->role instanceof \App\Enums\UserRole ? $user->role->value : (string) $user->role;

        return $this->successResponse(
            ['user_id' => $user->id, 'role' => $roleValue],
            ['message' => "User role updated to {$roleValue}."]
        );
    }

    /**
     * Create a new user account with assigned username and profile.
     */
    public function store(\App\Http\Requests\Admin\CreateUserRequest $request): JsonResponse
    {
        $result = $this->adminUserService->createUser(
            $request->user(),
            $request->validated()
        );

        $user = $result['user'];

        // "Made with Tapwo" chosen on the create form.
        if ($request->has('show_branding') && $user->profile) {
            $user->profile->forceFill(['hide_branding' => ! $request->boolean('show_branding')])->save();
        }

        return $this->successResponse(
            [
                'user' => [
                    'id'             => $user->id,
                    'name'           => $user->name,
                    'email'          => $user->email,
                    'role'           => $user->role instanceof \App\Enums\UserRole ? $user->role->value : (string) $user->role,
                    'status'         => $user->status instanceof \App\Enums\UserStatus ? $user->status->value : (string) $user->status,
                    'username'       => $user->profile?->username,
                    'expires_at'     => $user->expires_at?->toIso8601String(),
                    'validity_label' => $user->validity_label,
                    'plan_price_paid'=> $user->plan_price_paid ? (float) $user->plan_price_paid : null,
                ],
                // Shown ONCE — the plaintext credentials generated at creation (HTTPS only)
                'credentials' => [
                    'email'          => $user->email,
                    'username'       => $user->profile?->username,
                    'plain_password' => $result['plain_password'],
                ],
            ],
            ['message' => 'User account created and profile provisioned successfully.'],
            \Symfony\Component\HttpFoundation\Response::HTTP_CREATED
        );
    }

    /**
     * Renew a user's validity with a new plan.
     */
    public function renew(Request $request, string $id): JsonResponse
    {
        $request->validate(['validity_plan_id' => 'required|string|size:26']);

        $result = $this->adminUserService->renewUser(
            $request->user(),
            $id,
            $request->input('validity_plan_id')
        );

        return $this->successResponse([
            'user_id'    => $result['user']->id,
            'expires_at' => $result['expires_at'],
        ], ['message' => 'User validity renewed successfully.']);
    }

    /**
     * Correct the fee paid for an Admin Direct Card. Accounts revenue follows (same sale row).
     */
    public function updateFee(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0|max:100000000',
        ]);

        $result = $this->adminUserService->updateFee($request->user(), $id, (float) $validated['amount']);

        return $this->successResponse([
            'user_id' => $result['user']->id,
            'plan_price_paid' => (float) $result['user']->plan_price_paid,
            'old_amount' => $result['old_amount'],
        ], ['message' => 'Fee updated.']);
    }

    /**
     * Change an Admin Direct Card customer's login email and/or password. Signs them out everywhere.
     */
    public function updateCredentials(Request $request, string $id): JsonResponse
    {
        if ($request->has('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }
        $validated = $request->validate([
            'email' => ['nullable', 'email', 'max:255', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($id)->whereNull('deleted_at')],
            'password' => 'nullable|string|min:8|max:100',
        ]);
        if (empty($validated['email']) && empty($validated['password'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['email' => ['Enter a new email or a new password.']]);
        }

        $user = $this->adminUserService->updateCredentials($request->user(), $id, $validated);

        return $this->successResponse(
            ['user_id' => $user->id, 'email' => $user->email],
            ['message' => 'Login details updated. The customer has been signed out everywhere.']
        );
    }

    /**
     * Convert an Admin Direct Card into an agent or franchise: creates the partner account (own
     * login, card limit, pricing) and hands the card over as its first card. One-way.
     */
    public function convert(Request $request, string $id): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'type' => 'required|string|in:agent,franchise',
            'name' => 'required|string|min:2|max:100',
            'email' => ['required', 'email', 'max:255', \Illuminate\Validation\Rule::unique('users', 'email')->whereNull('deleted_at')],
            'mobile' => 'nullable|string|min:10|max:20',
            'password' => 'required|string|min:8',
            'card_limit' => 'required|integer|min:1|max:100000',
            'card_price' => 'nullable|numeric|min:0',
            'agent_commission' => 'nullable|numeric|min:0',
            'franchise_fee' => 'nullable|numeric|min:0|max:100000000',
            'restore_on_delete' => 'nullable|boolean',
            'record_sale' => 'nullable|boolean',
            'sale_amount' => 'nullable|required_if:record_sale,true|numeric|min:0',
            'sale_commission' => 'nullable|numeric|min:0',
        ]);
        if ($validated['type'] === 'agent') {
            unset($validated['franchise_fee']);
        }

        $result = app(\App\Services\CardConversionService::class)->convert($request->user(), $id, $validated);

        return $this->successResponse([
            'partner' => $result['partner'],
            'card_id' => $result['card']->id,
            'type' => $validated['type'],
        ], ['message' => $validated['type'] === 'franchise' ? 'Card converted to a franchise.' : 'Card converted to an agent.']);
    }

    /**
     * Permanently delete a user account, their profile link, and all associated data.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->adminUserService->deleteUser($request->user(), $id);

        return $this->successResponse(
            ['user_id' => $id],
            ['message' => 'User account and profile link permanently deleted from database and web.']
        );
    }

    /**
     * Direct impersonation into user's studio account without requiring credentials.
     * Strictly restricted to active platform administrators.
     */
    public function impersonate(Request $request, string $id): JsonResponse
    {
        $result = $this->adminUserService->impersonateUser($request->user(), $id);

        return $this->successResponse(
            [
                'user' => new \App\Http\Resources\Api\V1\UserResource($result['user']),
                'redirect_url' => $result['redirect_url'],
            ],
            ['message' => "Successfully authenticated as {$result['user']->name}."]
        );
    }
}
