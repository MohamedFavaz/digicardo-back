<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ProfileBlockResource;
use App\Http\Resources\Api\V1\ProfileResource;
use App\Services\ProfileContentService;
use App\Services\ProfileService;
use App\Services\TemplateManifestService;
use App\Support\BrandingControl;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileEditorController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly ProfileService $profileService,
        private readonly ProfileContentService $contentService,
        private readonly TemplateManifestService $manifests
    ) {}

    /**
     * GET /profile/editor — everything the card editor needs in one call.
     */
    public function show(Request $request): JsonResponse
    {
        $profile = $this->profileService->getForUser($request->user());

        return $this->successResponse([
            'profile' => new ProfileResource($profile),
            'content' => $this->contentService->contentFor($profile),
            'content_stored' => is_array($profile->content),
            'template_id' => $profile->template_id,
            'theme_tokens' => $profile->theme_tokens,
            'blocks' => ProfileBlockResource::collection($profile->blocks()->get()),
            'templates' => array_values($this->manifests->all()),
            'version' => (int) $profile->version,
            // "Made with Tapwo" set by an admin or franchise owner; they get the switch while signed in here.
            'branding' => [
                'hide' => (bool) $profile->hide_branding,
                'can_manage' => BrandingControl::canManage($request),
                // Agent / franchise brand shown instead of "Made with Tapwo" (null for direct customers).
                'partner' => app(\App\Services\AgentSiteService::class)->brandForUser($request->user()),
            ],
        ]);
    }

    /** PATCH /profile/branding — admin or franchise owner only, while signed in to this card. */
    public function branding(Request $request): JsonResponse
    {
        if (! BrandingControl::canManage($request)) {
            return $this->errorResponse('FORBIDDEN', 'Only an administrator or the franchise owner can change this.', null, 403);
        }
        $validated = $request->validate(['hide' => 'required|boolean']);

        $profile = $this->profileService->getForUser($request->user());
        $profile->forceFill(['hide_branding' => (bool) $validated['hide']])->save();
        // The public card is cached: rebuild it so the footer changes now.
        app(\App\Services\PublicProfileCacheService::class)->invalidateProfile($profile);

        return $this->successResponse(['hide' => (bool) $profile->hide_branding]);
    }
}
