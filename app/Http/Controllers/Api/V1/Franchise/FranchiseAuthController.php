<?php

namespace App\Http\Controllers\Api\V1\Franchise;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

/** Sign-in for franchise owners and their staff (/franchise-login). */
class FranchiseAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|string|max:255',
            'password' => 'required|string|min:8',
        ]);

        $identifier = strtolower(trim($validated['email']));
        $franchiseRoles = [UserRole::Franchise->value, UserRole::FranchiseStaff->value];

        // Email or mobile number.
        $user = str_contains($identifier, '@')
            ? User::where('email', $identifier)->first()
            : User::whereIn('role', $franchiseRoles)->where('mobile', $identifier)->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return $this->error('INVALID_CREDENTIALS', 'Wrong email or password.', Response::HTTP_UNAUTHORIZED);
        }

        $role = $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);
        if (! in_array($role, [UserRole::Franchise, UserRole::FranchiseStaff], true)) {
            return $this->error('NOT_A_FRANCHISE_ACCOUNT', 'This sign-in is for franchise owners and staff only.', Response::HTTP_FORBIDDEN);
        }

        $owner = $role === UserRole::Franchise ? $user : User::find($user->franchise_id);
        if (! $this->isActive($user) || ! $owner || ! $this->isActive($owner)) {
            return $this->error('FRANCHISE_ACCOUNT_SUSPENDED', 'This account is not active. Please contact your franchise owner or the administrator.', Response::HTTP_FORBIDDEN);
        }

        Auth::guard('web')->login($user, $request->boolean('remember', true));
        $request->session()->regenerate();

        return response()->json([
            'success' => true,
            'data' => $this->describe($user, $owner),
            'message' => 'Signed in.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['success' => true, 'message' => 'Logged out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $owner */
        $owner = $request->attributes->get('franchise_owner');
        $data = $this->describe($request->user(), $owner);
        $data['is_impersonating'] = $request->hasSession() && $request->session()->has('impersonator_agent_id');

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);
        $user = $request->user();
        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'VALIDATION_ERROR',
                'message' => 'Your current password is wrong.',
                'details' => ['current_password' => ['Your current password is wrong.']],
            ]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $user->update(['password' => Hash::make($validated['password'])]);

        return response()->json(['success' => true, 'message' => 'Password changed.']);
    }

    /** @return array<string, mixed> */
    private function describe(User $user, User $owner): array
    {
        $owner->loadMissing('agentQuota');
        $isOwner = $user->id === $owner->id;

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'mobile' => $user->mobile,
                'avatar_url' => $user->avatar_url,
                'role' => $isOwner ? 'franchise' : 'franchise_staff',
            ],
            'is_owner' => $isOwner,
            'franchise' => ['id' => $owner->id, 'name' => $owner->name],
            'quota' => [
                'card_limit' => $owner->agentQuota?->card_limit ?? 0,
                'cards_used' => $owner->agentQuota?->cards_used ?? 0,
                'remaining_credits' => $owner->agentQuota?->remainingCredits() ?? 0,
            ],
        ];
    }

    private function isActive(User $user): bool
    {
        return ($user->status instanceof UserStatus && $user->status->isActive()) || $user->status === 'active';
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
