<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAnalyticsController extends Controller
{
    use ApiResponse;

    /**
     * Monthly user signup counts for the last N months (default 8).
     * Returns an array of { month: "2026-08", count: 42 }.
     */
    /** Whole-platform charts for the admin Analytics page. ?days=7|30|90|365 (visitors). */
    public function platform(Request $request, \App\Services\AdminPlatformAnalyticsService $analytics): JsonResponse
    {
        return $this->successResponse($analytics->overview((int) $request->query('days', 30)));
    }

    public function signupsMonthly(Request $request): JsonResponse
    {
        $months = min(24, max(1, (int) $request->query('months', 8)));

        // Works on MySQL and SQLite (tests, local previews).
        $monthExpr = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', created_at)"
            : "DATE_FORMAT(created_at, '%Y-%m')";

        $rows = User::query()
            ->select(
                DB::raw("{$monthExpr} as month"),
                DB::raw('COUNT(*) as count')
            )
            ->where('created_at', '>=', now()->subMonths($months)->startOfMonth())
            ->groupBy('month')
            ->orderBy('month', 'asc')
            ->get()
            ->map(fn ($row) => [
                'month' => $row->month,
                'count' => (int) $row->count,
            ]);

        return $this->successResponse(['signups' => $rows]);
    }
}
