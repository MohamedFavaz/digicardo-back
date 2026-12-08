<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AbuseReport;
use App\Models\ModerationAction;
use App\Models\Profile;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class AdminOverviewController extends Controller
{
    use ApiResponse;

    /**
     * Get platform administration and moderation overview statistics.
     */
    public function index(): JsonResponse
    {
        // Card customers only: staff accounts (admin, agents, franchises) are not "users" here.
        $customers = fn () => User::where('role', UserRole::User->value);
        $totalUsers = $customers()->count();
        $activeUsers = $customers()->where('status', 'active')->count();
        $suspendedUsers = $customers()->whereIn('status', ['suspended', 'banned'])->count();

        // Customer cards. Deleted owners are excluded by whereHas (soft deletes).
        $totalProfiles = Profile::whereHas('user', fn ($q) => $q->where('role', UserRole::User->value))->count();
        // Live = public, owner active and not expired.
        $liveProfiles = Profile::where('is_public', true)
            ->whereHas('user', fn ($q) => $q->where('role', UserRole::User->value)->where('status', 'active')
                ->where(fn ($e) => $e->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->count();
        $underReviewProfiles = Profile::where('moderation_status', 'under_review')->count();
        $restrictedProfiles = Profile::whereIn('moderation_status', ['restricted', 'suspended'])->count();

        $openReports = AbuseReport::where('status', 'open')->count();
        $investigatingReports = AbuseReport::where('status', 'investigating')->count();

        $recentActions = ModerationAction::with('actor:id,name,email,role')
            ->orderBy('created_at', 'desc')
            ->take(5)
            ->get();

        return $this->successResponse([
            'metrics' => [
                'users' => [
                    'total' => $totalUsers,
                    'active' => $activeUsers,
                    'suspended' => $suspendedUsers,
                ],
                'profiles' => [
                    'total' => $totalProfiles,
                    'live' => $liveProfiles,
                    'under_review' => $underReviewProfiles,
                    'restricted_or_suspended' => $restrictedProfiles,
                ],
                'reports' => [
                    'open' => $openReports,
                    'investigating' => $investigatingReports,
                    'total_pending' => $openReports + $investigatingReports,
                ],
            ],
            'recent_actions' => $recentActions,
        ]);
    }
}
