<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who may switch "Made with Tapwo" on or off for a card regardless of its plan:
 * an admin, or a franchise owner (not staff), while signed in to the card's account.
 */
final class BrandingControl
{
    public static function canManage(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $session = $request->session();

        // Admin opened this account (possibly through a franchise owner's panel).
        if ($session->get('impersonator_admin_id')) {
            return true;
        }

        // A franchise owner opened one of their cards. Staff sign in the same way, so check the role.
        if ($session->get('impersonator_role') === 'franchise' && ($id = $session->get('impersonator_agent_id'))) {
            return self::isRole(User::find($id), UserRole::Franchise);
        }

        return false;
    }

    /** Admins and franchise owners may set it when creating a card. */
    public static function canSetOnCreate(?User $actor): bool
    {
        return self::isRole($actor, UserRole::Admin) || self::isRole($actor, UserRole::Franchise);
    }

    private static function isRole(?User $user, UserRole $role): bool
    {
        if (! $user) {
            return false;
        }
        $value = $user->role instanceof UserRole ? $user->role : UserRole::tryFrom((string) $user->role);

        return $value === $role;
    }
}
