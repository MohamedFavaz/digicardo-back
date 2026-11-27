<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Franchise panel access: the franchise owner or one of its active staff.
 *
 * Sets the request user to the real franchise account (also while a card's customer is open in the
 * studio — the session is then signed in as the customer and the franchise account is kept as
 * impersonator_agent_id), and puts the franchise owner in the request attribute "franchise_owner".
 *
 * Use as `franchise` (owner or staff) or `franchise:owner` (owner only).
 */
class EnsureFranchiseMember
{
    public function handle(Request $request, Closure $next, ?string $only = null): Response
    {
        $actor = $request->user();
        if ($request->hasSession() && $request->session()->has('impersonator_agent_id')) {
            $actor = User::find($request->session()->get('impersonator_agent_id'));
        }

        if (! $actor) {
            return $this->deny('UNAUTHENTICATED', 'Unauthenticated.', Response::HTTP_UNAUTHORIZED);
        }

        $role = $actor->role instanceof UserRole ? $actor->role : UserRole::tryFrom((string) $actor->role);
        $owner = match ($role) {
            UserRole::Franchise => $actor,
            UserRole::FranchiseStaff => $actor->franchise_id ? User::find($actor->franchise_id) : null,
            default => null,
        };

        $ownerRole = $owner?->role instanceof UserRole ? $owner->role : UserRole::tryFrom((string) $owner?->role);
        if (! $owner || $ownerRole !== UserRole::Franchise) {
            return $this->deny('FRANCHISE_PRIVILEGES_REQUIRED', 'This area is for franchise accounts only.', Response::HTTP_FORBIDDEN);
        }

        if (! $this->isActive($actor) || ! $this->isActive($owner)) {
            return $this->deny('FRANCHISE_ACCOUNT_SUSPENDED', 'This franchise account is not active. Please contact your franchise owner or the administrator.', Response::HTTP_FORBIDDEN);
        }

        if ($only === 'owner' && $role !== UserRole::Franchise) {
            return $this->deny('FRANCHISE_OWNER_ONLY', 'Only the franchise owner can do this.', Response::HTTP_FORBIDDEN);
        }

        $request->setUserResolver(fn () => $actor);
        $request->attributes->set('franchise_owner', $owner);

        return $next($request);
    }

    private function isActive(User $user): bool
    {
        $status = $user->status;

        return ($status instanceof UserStatus && $status->isActive()) || $status === 'active';
    }

    private function deny(string $code, string $message, int $status): Response
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
