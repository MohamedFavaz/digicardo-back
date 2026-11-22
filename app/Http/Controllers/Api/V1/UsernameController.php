<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AgentCard;
use App\Models\Profile;
use App\Models\User;
use App\Services\UsernameChangeService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Change a card's username (address) — by its owner, an admin, or the agent who made the card.
 * The old address keeps working as a permanent redirect (see UsernameChangeService).
 */
class UsernameController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly UsernameChangeService $usernames) {}

    /** Is this username free? (?username=…&profile_id=… to ignore the card being edited) */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:60'],
            'profile_id' => ['nullable', 'string', 'size:26'],
        ]);
        $profile = isset($data['profile_id']) ? Profile::find($data['profile_id']) : $request->user()?->profile;
        $problem = $this->usernames->problem($data['username'], $profile);

        return $this->successResponse(['available' => $problem === null, 'message' => $problem]);
    }

    /** The signed-in card owner. */
    public function updateOwn(Request $request): JsonResponse
    {
        $profile = $request->user()->profile ?? throw new NotFoundHttpException('You do not have a card yet.');

        return $this->apply($request, $profile);
    }

    /** Admin: any user's card. */
    public function updateForUser(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $profile = $user->profile ?? throw new NotFoundHttpException('This user does not have a card.');

        return $this->apply($request, $profile);
    }

    /** Agent: a card this agent made. */
    public function updateForAgentCard(Request $request, string $id): JsonResponse
    {
        $card = AgentCard::where('id', $id)->where('agent_id', $request->user()->id)->firstOrFail();
        $profile = Profile::find($card->profile_id) ?? throw new NotFoundHttpException('This card has no profile.');

        return $this->apply($request, $profile);
    }

    private function apply(Request $request, Profile $profile): JsonResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:60']]);
        $old = $profile->username;
        $updated = $this->usernames->change($profile, $data['username'], $request->user());

        return $this->successResponse(
            ['username' => $updated->username, 'previous_username' => $old, 'version' => $updated->version],
            ['message' => $updated->username === $old ? 'No change.' : 'Card address updated. The old address forwards to the new one.']
        );
    }
}
