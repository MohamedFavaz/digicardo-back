<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\User;
use App\Models\UsernameRedirect;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Changing a card's username (its address). Used by the card owner, admins and the agent who
 * created the card. The old username keeps working: it is stored as a redirect so links, QR
 * codes and NFC cards already handed out still open the card.
 */
class UsernameChangeService
{
    public function __construct(
        private readonly PublicProfileCacheService $cache,
        private readonly AdminAuditService $audit,
    ) {}

    /** Why a username can't be used, or null when it is free for this profile. */
    public function problem(string $username, ?Profile $profile = null): ?string
    {
        $clean = UsernameService::normalize(ltrim($username, '@'));
        if (! UsernameService::isValidFormat($clean)) {
            return 'Use 3–30 lowercase letters, numbers, hyphens or underscores, starting with a letter or number.';
        }
        if (UsernameService::isReserved($clean)) {
            return 'This name is reserved for a Digicardo page. Please choose another.';
        }
        $taken = Profile::withTrashed()->where('username', $clean)
            ->when($profile, fn ($q) => $q->where('id', '!=', $profile->id))
            ->exists();

        return $taken ? 'This address is already taken. Please choose another.' : null;
    }

    public function change(Profile $profile, string $username, ?User $actor = null): Profile
    {
        $new = UsernameService::normalize(ltrim($username, '@'));
        $old = (string) $profile->username;
        if ($new === $old) {
            return $profile;
        }
        if ($problem = $this->problem($new, $profile)) {
            throw ValidationException::withMessages(['username' => $problem]);
        }

        try {
            $updated = DB::transaction(function () use ($profile, $old, $new) {
                $locked = Profile::whereKey($profile->id)->lockForUpdate()->firstOrFail();

                // The new name now belongs to this card, whoever used to redirect from it.
                UsernameRedirect::where('old_username', $new)->delete();
                // Keep the old address working.
                UsernameRedirect::updateOrCreate(['old_username' => $old], ['profile_id' => $locked->id]);

                $locked->username = $new;
                $locked->version = ((int) $locked->version) + 1;
                $locked->save();

                return $locked;
            });
        } catch (QueryException $e) {
            // Two people grabbing the same name at the same moment.
            if (isset($e->errorInfo[1]) && in_array((int) $e->errorInfo[1], [1062, 19], true)) {
                throw ValidationException::withMessages(['username' => 'This address is already taken. Please choose another.']);
            }
            throw $e;
        }

        $this->cache->invalidateProfile($old);
        $this->cache->invalidateProfile($updated);

        if ($actor && $actor->id !== $updated->user_id) {
            try {
                $this->audit->log($actor, 'profile.username_changed', 'profile', $updated->id, ['from' => $old, 'to' => $new]);
            } catch (\Throwable $e) {
                Log::warning('[Username] audit log failed', ['error' => $e->getMessage()]);
            }
        }

        return $updated;
    }

    /** The card's current username when $username is an old address of it, else null. */
    public function redirectFor(string $username): ?string
    {
        $redirect = UsernameRedirect::with('profile')->where('old_username', UsernameService::normalize($username))->first();

        return $redirect?->profile?->username;
    }
}
