<?php

use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ContactSubmissionController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InternalDomainResolutionController;
use App\Http\Controllers\Api\V1\MediaController;
use App\Http\Controllers\Api\V1\ProfileAnalyticsController;
use App\Http\Controllers\Api\V1\ProfileBlockController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProfileDomainController;
use App\Http\Controllers\Api\V1\ProfileSeoController;
use App\Http\Controllers\Api\V1\PublicProfileController;
use App\Http\Controllers\Api\V1\TemplateController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Version 1
|--------------------------------------------------------------------------
|
| All Tapwo API endpoints are versioned under /api/v1/*
| Standard response format: { success, data, meta } or { success, error }
|
*/

Route::prefix('v1')->group(function () {
    // Operational Health Check (Public, Non-blocking)
    Route::get('/health', [HealthController::class, 'check'])->name('api.v1.health');

    // Public Templates Catalog
    Route::get('/templates', [TemplateController::class, 'index'])->name('api.v1.templates.index');

    // Public Profile Rendering Endpoint (Unauthenticated, Edge-cacheable)
    Route::get('/p/{username}', [PublicProfileController::class, 'show'])
        ->name('api.v1.public.profile');
    Route::get('/profiles/{username}', [PublicProfileController::class, 'show']);
    Route::get('/public/profiles/{username}', [PublicProfileController::class, 'show']);

    // Public Real-time Profile Stats Endpoint
    Route::get('/p/{username}/stats', [PublicProfileController::class, 'stats'])
        ->name('api.v1.public.profile.stats');
    Route::get('/public/profiles/{username}/stats', [PublicProfileController::class, 'stats']);

    // Public Contact Form Submission Endpoint
    Route::post('/public/profiles/{username}/contact', [ContactSubmissionController::class, 'submit'])
        ->name('api.v1.public.contact.submit');
    Route::post('/p/{username}/contact', [ContactSubmissionController::class, 'submit']);

    // Public Abuse Report Endpoint
    Route::post('/public/profiles/{username}/report', [\App\Http\Controllers\Api\V1\PublicReportController::class, 'submit'])
        ->middleware('throttle:10,1')
        ->name('api.v1.public.report.submit');
    Route::post('/p/{username}/report', [\App\Http\Controllers\Api\V1\PublicReportController::class, 'submit'])
        ->middleware('throttle:10,1');

    // Public agent landing pages + their enquiry form
    Route::get('/public/partners/{slug}', [\App\Http\Controllers\Api\V1\PublicPartnerController::class, 'show'])->name('api.v1.public.partners.show');
    Route::post('/public/partners/{slug}/leads', [\App\Http\Controllers\Api\V1\PublicPartnerController::class, 'lead'])
        ->middleware('throttle:6,10')
        ->name('api.v1.public.partners.leads');

    // Public Analytics Event Ingestion Endpoint (Lightweight Beacon)
    Route::post('/analytics/events', [AnalyticsController::class, 'ingest'])
        ->name('api.v1.analytics.events');

    // Public Access Request Submission (landing page "Request Access" form)
    Route::post('/access-requests', [\App\Http\Controllers\Api\V1\AccessRequestController::class, 'submit'])
        ->middleware('throttle:10,5')
        ->name('api.v1.access-requests.submit');

    // Authentication Routes
    Route::prefix('auth')->group(function () {
        // CSRF Token & Session Handshake
        Route::get('/csrf', [AuthController::class, 'csrf'])->name('api.v1.auth.csrf');

        // Public Rate-Limited Auth Endpoints
        Route::post('/register', [AuthController::class, 'register'])
            ->middleware('throttle:register')
            ->name('api.v1.auth.register');

        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:login')
            ->name('api.v1.auth.login');

        // Password Reset Endpoints
        Route::post('/forgot-password', [\App\Http\Controllers\Api\V1\PasswordResetController::class, 'forgotPassword'])
            ->middleware('throttle:password-reset')
            ->name('api.v1.auth.forgot-password');

        Route::post('/reset-password', [\App\Http\Controllers\Api\V1\PasswordResetController::class, 'resetPassword'])
            ->middleware('throttle:password-reset')
            ->name('api.v1.auth.reset-password');

        // Public Signed Verification Endpoint
        Route::get('/email/verify/{id}/{hash}', [\App\Http\Controllers\Api\V1\AuthVerificationController::class, 'verify'])
            ->name('verification.verify');

        // Protected Auth Endpoints (Requires Valid Authenticated Session)
        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
            Route::post('/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
            Route::post('/stop-impersonation', [AuthController::class, 'stopImpersonation'])->name('api.v1.auth.stop-impersonation');
            Route::post('/email/verification-notification', [\App\Http\Controllers\Api\V1\AuthVerificationController::class, 'send'])
                ->middleware('throttle:verification-notification')
                ->name('verification.send');
        });
    });

    // Authenticated Profile Management Routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/profile', [ProfileController::class, 'show'])->name('api.v1.profile.show');
        Route::post('/profile', [ProfileController::class, 'store'])->name('api.v1.profile.store');
        Route::patch('/profile', [ProfileController::class, 'update'])->name('api.v1.profile.update');
        Route::put('/profile', [ProfileController::class, 'update']);
        // Card address (username): check and change; the old address keeps forwarding.
        Route::get('/usernames/check', [\App\Http\Controllers\Api\V1\UsernameController::class, 'check'])->name('api.v1.usernames.check');
        Route::patch('/profile/username', [\App\Http\Controllers\Api\V1\UsernameController::class, 'updateOwn'])->name('api.v1.profile.username.update');

        // Profile Avatar & Cover Media Endpoints
        Route::post('/profile/avatar', [MediaController::class, 'uploadAvatar'])->name('api.v1.profile.avatar.upload');
        Route::delete('/profile/avatar', [MediaController::class, 'deleteAvatar'])->name('api.v1.profile.avatar.delete');
        Route::post('/profile/cover', [MediaController::class, 'uploadCover'])->name('api.v1.profile.cover.upload');
        Route::delete('/profile/cover', [MediaController::class, 'deleteCover'])->name('api.v1.profile.cover.delete');

        // Profile Appearance (Template & Theme) Endpoints
        // Card editor (ADR-018): one load call + per-part content saves
        Route::get('/profile/editor', [\App\Http\Controllers\Api\V1\ProfileEditorController::class, 'show'])->name('api.v1.profile.editor.show');
        Route::patch('/profile/branding', [\App\Http\Controllers\Api\V1\ProfileEditorController::class, 'branding'])->name('api.v1.profile.branding.update');
        Route::patch('/profile/content', [\App\Http\Controllers\Api\V1\ProfileContentController::class, 'update'])->name('api.v1.profile.content.update');

        Route::get('/profile/appearance', [ProfileController::class, 'getAppearance'])->name('api.v1.profile.appearance.get');
        Route::put('/profile/appearance', [ProfileController::class, 'updateAppearance'])->name('api.v1.profile.appearance.update');
        Route::patch('/profile/appearance', [ProfileController::class, 'updateAppearance']);

        // Profile SEO & OpenGraph Endpoints
        Route::get('/profile/seo', [ProfileSeoController::class, 'show'])->name('api.v1.profile.seo.show');
        Route::patch('/profile/seo', [ProfileSeoController::class, 'update'])->name('api.v1.profile.seo.update');
        Route::put('/profile/seo', [ProfileSeoController::class, 'update']);

        // Media Management Endpoints
        Route::prefix('media')->group(function () {
            Route::get('/', [MediaController::class, 'index'])->name('api.v1.media.index');
            Route::post('/images', [MediaController::class, 'uploadImage'])->name('api.v1.media.upload.image');
            Route::post('/documents', [MediaController::class, 'uploadDocument'])->name('api.v1.media.upload.document');
            Route::delete('/{media}', [MediaController::class, 'destroy'])->name('api.v1.media.destroy');
        });

        // Authenticated Content Block Management Routes
        Route::prefix('profile/blocks')->group(function () {
            Route::get('/', [ProfileBlockController::class, 'index'])->name('api.v1.profile.blocks.index');
            Route::post('/', [ProfileBlockController::class, 'store'])->name('api.v1.profile.blocks.store');
            Route::post('/reorder', [ProfileBlockController::class, 'reorder'])->name('api.v1.profile.blocks.reorder');
            Route::get('/{block}', [ProfileBlockController::class, 'show'])->name('api.v1.profile.blocks.show');
            Route::patch('/{block}', [ProfileBlockController::class, 'update'])->name('api.v1.profile.blocks.update');
            Route::delete('/{block}', [ProfileBlockController::class, 'destroy'])->name('api.v1.profile.blocks.destroy');
        });

        // Authenticated Contact Submissions Inbox
        Route::prefix('profile/contact-submissions')->group(function () {
            Route::get('/', [ContactSubmissionController::class, 'index'])->name('api.v1.profile.contact.index');
            Route::delete('/{submission}', [ContactSubmissionController::class, 'destroy'])->name('api.v1.profile.contact.destroy');
        });

        // Authenticated Profile Custom Domains Management
        Route::prefix('profile/domains')->group(function () {
            Route::get('/', [ProfileDomainController::class, 'index'])->name('api.v1.profile.domains.index');
            Route::post('/', [ProfileDomainController::class, 'store'])->name('api.v1.profile.domains.store');
            Route::post('/{domain}/verify', [ProfileDomainController::class, 'verify'])->name('api.v1.profile.domains.verify');
            Route::post('/{domain}/activate', [ProfileDomainController::class, 'activate'])->name('api.v1.profile.domains.activate');
            Route::post('/{domain}/primary', [ProfileDomainController::class, 'setPrimary'])->name('api.v1.profile.domains.primary');
            Route::post('/{domain}/disable', [ProfileDomainController::class, 'disable'])->name('api.v1.profile.domains.disable');
            Route::delete('/{domain}', [ProfileDomainController::class, 'destroy'])->name('api.v1.profile.domains.destroy');
        });

        // Authenticated Profile Analytics Reporting
        Route::prefix('profile/analytics')->group(function () {
            Route::get('/overview', [ProfileAnalyticsController::class, 'overview'])->name('api.v1.profile.analytics.overview');
            Route::get('/timeseries', [ProfileAnalyticsController::class, 'timeseries'])->name('api.v1.profile.analytics.timeseries');
            Route::get('/blocks', [ProfileAnalyticsController::class, 'blocks'])->name('api.v1.profile.analytics.blocks');
            Route::get('/referrers', [ProfileAnalyticsController::class, 'referrers'])->name('api.v1.profile.analytics.referrers');
        });

        // Authenticated Profile SEO Management
        Route::prefix('profile/seo')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\ProfileSeoController::class, 'show'])->name('api.v1.profile.seo.show');
            Route::patch('/', [\App\Http\Controllers\Api\V1\ProfileSeoController::class, 'update'])->name('api.v1.profile.seo.update');
            Route::put('/', [\App\Http\Controllers\Api\V1\ProfileSeoController::class, 'update']);
        });

        // Authenticated Subscription & Entitlements
        Route::prefix('subscription')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\SubscriptionController::class, 'show'])->name('api.v1.subscription.show');
            Route::post('/checkout', [\App\Http\Controllers\Api\V1\SubscriptionController::class, 'checkout'])->name('api.v1.subscription.checkout');
            Route::post('/portal', [\App\Http\Controllers\Api\V1\SubscriptionController::class, 'portal'])->name('api.v1.subscription.portal');
            Route::post('/change-plan', [\App\Http\Controllers\Api\V1\SubscriptionController::class, 'changePlan'])->name('api.v1.subscription.change-plan');
            Route::post('/cancel', [\App\Http\Controllers\Api\V1\SubscriptionController::class, 'cancel'])->name('api.v1.subscription.cancel');
            Route::post('/resume', [\App\Http\Controllers\Api\V1\SubscriptionController::class, 'resume'])->name('api.v1.subscription.resume');
        });
        // Authenticated In-App Notifications
        Route::prefix('notifications')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\NotificationController::class, 'index'])->name('api.v1.notifications.index');
            Route::get('/unread-count', [\App\Http\Controllers\Api\V1\NotificationController::class, 'unreadCount'])->name('api.v1.notifications.unread-count');
            Route::patch('/read-all', [\App\Http\Controllers\Api\V1\NotificationController::class, 'markAllAsRead'])->name('api.v1.notifications.read-all');
            Route::patch('/{id}/read', [\App\Http\Controllers\Api\V1\NotificationController::class, 'markAsRead'])->name('api.v1.notifications.read');
            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\NotificationController::class, 'destroy'])->name('api.v1.notifications.destroy');
        });

        // Authenticated Notification Preferences
        Route::prefix('profile/notification-preferences')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\NotificationPreferenceController::class, 'show'])->name('api.v1.profile.notification-preferences.show');
            Route::patch('/', [\App\Http\Controllers\Api\V1\NotificationPreferenceController::class, 'update'])->name('api.v1.profile.notification-preferences.update');
            Route::put('/', [\App\Http\Controllers\Api\V1\NotificationPreferenceController::class, 'update']);
        });

        // Authenticated Account & Security Management
        Route::prefix('account')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\AccountController::class, 'show'])->name('api.v1.account.show');
            Route::patch('/', [\App\Http\Controllers\Api\V1\AccountController::class, 'update'])->name('api.v1.account.update');
            Route::put('/', [\App\Http\Controllers\Api\V1\AccountController::class, 'update']);
            Route::post('/change-password', [\App\Http\Controllers\Api\V1\AccountController::class, 'changePassword'])
                ->middleware('throttle:password-change')
                ->name('api.v1.account.change-password');
            Route::post('/confirm-password', [\App\Http\Controllers\Api\V1\AccountController::class, 'confirmPassword'])
                ->middleware('throttle:password-confirm')
                ->name('api.v1.account.confirm-password');
            Route::delete('/', [\App\Http\Controllers\Api\V1\AccountController::class, 'destroy'])
                ->middleware('throttle:account-delete')
                ->name('api.v1.account.destroy');

            // Account Sessions
            Route::get('/sessions', [\App\Http\Controllers\Api\V1\AccountSessionController::class, 'index'])->name('api.v1.account.sessions.index');
            Route::delete('/sessions/{id}', [\App\Http\Controllers\Api\V1\AccountSessionController::class, 'destroy'])
                ->middleware('throttle:session-revoke')
                ->name('api.v1.account.sessions.destroy');
            Route::post('/sessions/revoke-others', [\App\Http\Controllers\Api\V1\AccountSessionController::class, 'revokeOthers'])
                ->middleware('throttle:session-revoke')
                ->name('api.v1.account.sessions.revoke-others');

            // Account Security Audit Events
            Route::get('/security-events', [\App\Http\Controllers\Api\V1\AccountSecurityEventController::class, 'index'])->name('api.v1.account.security-events.index');
        });

        Route::get('/entitlements', [\App\Http\Controllers\Api\V1\EntitlementController::class, 'index'])->name('api.v1.entitlements.index');

        // Admin Control Plane & Governance
        Route::prefix('admin')->middleware('admin')->group(function () {
            // Platform Overview
            Route::get('/overview', [\App\Http\Controllers\Api\V1\Admin\AdminOverviewController::class, 'index'])->name('api.v1.admin.overview');

            // Platform Analytics (signups chart etc.)
            Route::get('/analytics/platform', [\App\Http\Controllers\Api\V1\Admin\AdminAnalyticsController::class, 'platform'])->name('api.v1.admin.analytics.platform');
            Route::get('/analytics/signups/monthly', [\App\Http\Controllers\Api\V1\Admin\AdminAnalyticsController::class, 'signupsMonthly'])->name('api.v1.admin.analytics.signups-monthly');

            // User Management
            Route::get('/users', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'index'])->name('api.v1.admin.users.index');
            Route::post('/users', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'store'])->name('api.v1.admin.users.store');
            // Fixed paths must come before /users/{id}, or "expiring" is treated as a user id (404).
            Route::get('/users/expiring', [\App\Http\Controllers\Api\V1\Admin\AdminExpiryController::class, 'expiring'])->name('api.v1.admin.users.expiring');
            Route::get('/users/expired', [\App\Http\Controllers\Api\V1\Admin\AdminExpiryController::class, 'expired'])->name('api.v1.admin.users.expired');
            Route::get('/users/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'show'])->name('api.v1.admin.users.show');
            Route::patch('/users/{id}/status', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'updateStatus'])->name('api.v1.admin.users.status');
            Route::patch('/users/{id}/role', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'updateRole'])->name('api.v1.admin.users.role');
            Route::patch('/users/{id}/username', [\App\Http\Controllers\Api\V1\UsernameController::class, 'updateForUser'])->name('api.v1.admin.users.username');
            Route::delete('/users/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'destroy'])->name('api.v1.admin.users.destroy');
            Route::post('/users/{id}/impersonate', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'impersonate'])->name('api.v1.admin.users.impersonate');

            // Profile Moderation
            Route::get('/profiles', [\App\Http\Controllers\Api\V1\Admin\AdminProfileController::class, 'index'])->name('api.v1.admin.profiles.index');
            Route::get('/profiles/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminProfileController::class, 'show'])->name('api.v1.admin.profiles.show');
            Route::patch('/profiles/{id}/moderation', [\App\Http\Controllers\Api\V1\Admin\AdminProfileController::class, 'moderate'])->name('api.v1.admin.profiles.moderate');

            // Abuse Reports
            Route::get('/reports', [\App\Http\Controllers\Api\V1\Admin\AdminReportController::class, 'index'])->name('api.v1.admin.reports.index');
            Route::get('/reports/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminReportController::class, 'show'])->name('api.v1.admin.reports.show');
            Route::patch('/reports/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminReportController::class, 'update'])->name('api.v1.admin.reports.update');

            // Moderation Actions & Audit Logs
            Route::get('/moderation-actions', [\App\Http\Controllers\Api\V1\Admin\AdminModerationActionController::class, 'index'])->name('api.v1.admin.moderation-actions.index');
            Route::get('/audit-logs', [\App\Http\Controllers\Api\V1\Admin\AdminAuditLogController::class, 'index'])->name('api.v1.admin.audit-logs.index');

            // ── Validity & Expiry Management ──────────────────────────────────────────
            Route::post('/users/{id}/convert', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'convert'])->name('api.v1.admin.users.convert');
            Route::post('/users/{id}/renew', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'renew'])->name('api.v1.admin.users.renew');
            // Admin Direct Cards: correct the fee (keeps Accounts revenue in step) and the login details.
            Route::patch('/users/{id}/fee', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'updateFee'])->name('api.v1.admin.users.fee');
            Route::patch('/users/{id}/credentials', [\App\Http\Controllers\Api\V1\Admin\AdminUserController::class, 'updateCredentials'])->name('api.v1.admin.users.credentials');

            // ── Validity Plans (Settings > Plan Prices) ───────────────────────────────
            Route::get('/validity-plans', [\App\Http\Controllers\Api\V1\Admin\AdminValidityPlanController::class, 'index'])->name('api.v1.admin.validity-plans.index');
            Route::post('/validity-plans', [\App\Http\Controllers\Api\V1\Admin\AdminValidityPlanController::class, 'store'])->name('api.v1.admin.validity-plans.store');
            Route::patch('/validity-plans/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminValidityPlanController::class, 'update'])->name('api.v1.admin.validity-plans.update');
            Route::delete('/validity-plans/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminValidityPlanController::class, 'destroy'])->name('api.v1.admin.validity-plans.destroy');

            // ── Sales & Revenue (Accounts Menu) ───────────────────────────────────────
            Route::get('/sales/overview', [\App\Http\Controllers\Api\V1\Admin\AdminSalesController::class, 'overview'])->name('api.v1.admin.sales.overview');
            Route::get('/sales/chart/monthly', [\App\Http\Controllers\Api\V1\Admin\AdminSalesController::class, 'monthlyChart'])->name('api.v1.admin.sales.chart.monthly');
            Route::get('/sales/chart/daily', [\App\Http\Controllers\Api\V1\Admin\AdminSalesController::class, 'dailyChart'])->name('api.v1.admin.sales.chart.daily');
            Route::get('/sales/table', [\App\Http\Controllers\Api\V1\Admin\AdminSalesController::class, 'salesTable'])->name('api.v1.admin.sales.table');

            // ── Admin Settings ────────────────────────────────────────────────────────
            Route::patch('/settings/password', [\App\Http\Controllers\Api\V1\Admin\AdminSettingsController::class, 'changePassword'])->name('api.v1.admin.settings.password');

            // ── Access Requests (landing page requests) ───────────────────────────────
            Route::get('/access-requests', [\App\Http\Controllers\Api\V1\AccessRequestController::class, 'index'])->name('api.v1.admin.access-requests.index');
            Route::patch('/access-requests/{id}/review', [\App\Http\Controllers\Api\V1\AccessRequestController::class, 'review'])->name('api.v1.admin.access-requests.review');
            Route::delete('/access-requests/{id}', [\App\Http\Controllers\Api\V1\AccessRequestController::class, 'destroy'])->name('api.v1.admin.access-requests.destroy');

            // ── Admin Messages (broadcast notifications) ─────────────────────────
            Route::prefix('broadcasts')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\V1\Admin\AdminBroadcastController::class, 'index'])->name('api.v1.admin.broadcasts.index');
                Route::get('/audiences', [\App\Http\Controllers\Api\V1\Admin\AdminBroadcastController::class, 'audiences'])->name('api.v1.admin.broadcasts.audiences');
                Route::get('/recipients', [\App\Http\Controllers\Api\V1\Admin\AdminBroadcastController::class, 'recipients'])->name('api.v1.admin.broadcasts.recipients');
                Route::post('/', [\App\Http\Controllers\Api\V1\Admin\AdminBroadcastController::class, 'store'])
                    ->middleware('throttle:broadcast')
                    ->name('api.v1.admin.broadcasts.store');
                Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminBroadcastController::class, 'destroy'])->name('api.v1.admin.broadcasts.destroy');
            });

            // ── Admin Franchise Management ─────────────────────────────────────────
            // Franchise package catalogue ("₹25,000 for 200 card credits") and package figures.
            Route::prefix('franchise-packages')->group(function () {
                $pk = \App\Http\Controllers\Api\V1\Admin\AdminFranchisePackageController::class;
                Route::get('/', [$pk, 'index'])->name('api.v1.admin.franchise-packages.index');
                Route::post('/', [$pk, 'store'])->name('api.v1.admin.franchise-packages.store');
                Route::get('/summary', [$pk, 'summary'])->name('api.v1.admin.franchise-packages.summary');
                Route::put('/{id}', [$pk, 'update'])->name('api.v1.admin.franchise-packages.update');
                Route::delete('/{id}', [$pk, 'destroy'])->name('api.v1.admin.franchise-packages.destroy');
            });
            Route::prefix('franchises')->group(function () {
                $c = \App\Http\Controllers\Api\V1\Admin\AdminFranchiseController::class;
                Route::get('/', [$c, 'index'])->name('api.v1.admin.franchises.index');
                Route::post('/', [$c, 'store'])->name('api.v1.admin.franchises.store');
                Route::get('/{id}', [$c, 'show'])->name('api.v1.admin.franchises.show');
                Route::put('/{id}', [$c, 'update'])->name('api.v1.admin.franchises.update');
                Route::delete('/{id}', [$c, 'destroy'])->name('api.v1.admin.franchises.destroy');
                Route::get('/{id}/plans', [$c, 'plans'])->name('api.v1.admin.franchises.plans');
                Route::put('/{id}/plans', [$c, 'updatePlans'])->name('api.v1.admin.franchises.plans.update');
                // Money the franchise paid the admin (fee / per-card charges).
                Route::get('/{id}/payments', [$c, 'payments'])->name('api.v1.admin.franchises.payments.index');
                Route::post('/{id}/payments', [$c, 'recordPayment'])->name('api.v1.admin.franchises.payments.store');
                Route::delete('/{id}/payments/{paymentId}', [$c, 'deletePayment'])->name('api.v1.admin.franchises.payments.destroy');
                // Packages this franchise bought (bills it and adds card credits).
                $pk = \App\Http\Controllers\Api\V1\Admin\AdminFranchisePackageController::class;
                Route::get('/{id}/packages', [$pk, 'purchases'])->name('api.v1.admin.franchises.packages.index');
                Route::post('/{id}/packages', [$pk, 'sell'])->name('api.v1.admin.franchises.packages.store');
                Route::delete('/{id}/packages/{purchaseId}', [$pk, 'cancel'])->name('api.v1.admin.franchises.packages.destroy');
            });

            // ── Admin Agent Management ─────────────────────────────────────────────
            Route::prefix('agents')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'index'])->name('api.v1.admin.agents.index');
                Route::post('/', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'store'])->name('api.v1.admin.agents.store');
                Route::get('/dashboard', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'dashboard'])->name('api.v1.admin.agents.dashboard');
                Route::get('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'show'])->name('api.v1.admin.agents.show');
                Route::put('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'update'])->name('api.v1.admin.agents.update');
                Route::patch('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'update']);
                Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'destroy'])->name('api.v1.admin.agents.destroy');
                Route::post('/{id}/activate', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'activate'])->name('api.v1.admin.agents.activate');
                Route::post('/{id}/deactivate', [\App\Http\Controllers\Api\V1\Admin\AdminAgentController::class, 'deactivate'])->name('api.v1.admin.agents.deactivate');
            });

            // ── Admin Agent Sites (domain + landing page) ──────────────────────────
            Route::prefix('agents/{id}/site')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\V1\Admin\AdminAgentSiteController::class, 'show'])->name('api.v1.admin.agents.site.show');
                Route::put('/domain', [\App\Http\Controllers\Api\V1\Admin\AdminAgentSiteController::class, 'setDomain'])->name('api.v1.admin.agents.site.domain');
                Route::post('/domain/check', [\App\Http\Controllers\Api\V1\Admin\AdminAgentSiteController::class, 'checkDomain'])->name('api.v1.admin.agents.site.domain.check');
                Route::post('/domain/activate', [\App\Http\Controllers\Api\V1\Admin\AdminAgentSiteController::class, 'activateDomain'])->name('api.v1.admin.agents.site.domain.activate');
                Route::delete('/domain', [\App\Http\Controllers\Api\V1\Admin\AdminAgentSiteController::class, 'removeDomain'])->name('api.v1.admin.agents.site.domain.remove');
                Route::patch('/landing', [\App\Http\Controllers\Api\V1\Admin\AdminAgentSiteController::class, 'setLanding'])->name('api.v1.admin.agents.site.landing');
            });

            // ── Admin Agent Cards ──────────────────────────────────────────────────
            Route::prefix('agent-cards')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\V1\Admin\AdminAgentCardController::class, 'index'])->name('api.v1.admin.agent-cards.index');
                Route::get('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentCardController::class, 'show'])->name('api.v1.admin.agent-cards.show');
                Route::put('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentCardController::class, 'update'])->name('api.v1.admin.agent-cards.update');
                Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Admin\AdminAgentCardController::class, 'destroy'])->name('api.v1.admin.agent-cards.destroy');
                Route::post('/{id}/activate', [\App\Http\Controllers\Api\V1\Admin\AdminAgentCardController::class, 'activate'])->name('api.v1.admin.agent-cards.activate');
                Route::post('/{id}/deactivate', [\App\Http\Controllers\Api\V1\Admin\AdminAgentCardController::class, 'deactivate'])->name('api.v1.admin.agent-cards.deactivate');
            });

            // ── Admin Agent Finance ────────────────────────────────────────────────
            Route::prefix('agent-finance')->group(function () {
                Route::get('/dashboard', [\App\Http\Controllers\Api\V1\Admin\AdminAgentFinanceController::class, 'dashboard'])->name('api.v1.admin.agent-finance.dashboard');
                Route::get('/revenue', [\App\Http\Controllers\Api\V1\Admin\AdminAgentFinanceController::class, 'revenue'])->name('api.v1.admin.agent-finance.revenue');
                Route::get('/payments', [\App\Http\Controllers\Api\V1\Admin\AdminAgentFinanceController::class, 'payments'])->name('api.v1.admin.agent-finance.payments');
                Route::post('/payments', [\App\Http\Controllers\Api\V1\Admin\AdminAgentFinanceController::class, 'recordPayment'])->name('api.v1.admin.agent-finance.payments.store');
            });

            // Operational Health & Reliability (Phase 17)
            Route::prefix('operations')->group(function () {
                Route::get('/health', [\App\Http\Controllers\Api\V1\Admin\OperationsController::class, 'health'])->name('api.v1.admin.operations.health');
                Route::get('/queue', [\App\Http\Controllers\Api\V1\Admin\OperationsController::class, 'queue'])->name('api.v1.admin.operations.queue');
                Route::get('/scheduler', [\App\Http\Controllers\Api\V1\Admin\OperationsController::class, 'scheduler'])->name('api.v1.admin.operations.scheduler');
                Route::get('/metrics', [\App\Http\Controllers\Api\V1\Admin\OperationsController::class, 'metrics'])->name('api.v1.admin.operations.metrics');
                Route::post('/metrics/refresh', [\App\Http\Controllers\Api\V1\Admin\OperationsController::class, 'refreshMetrics'])->name('api.v1.admin.operations.metrics.refresh');

                // Failed Jobs Management
                Route::get('/failed-jobs', [\App\Http\Controllers\Api\V1\Admin\FailedJobController::class, 'index'])->name('api.v1.admin.failed-jobs.index');
                Route::post('/failed-jobs/retry-all', [\App\Http\Controllers\Api\V1\Admin\FailedJobController::class, 'retryAll'])->name('api.v1.admin.failed-jobs.retry-all');
                Route::post('/failed-jobs/flush', [\App\Http\Controllers\Api\V1\Admin\FailedJobController::class, 'flush'])->name('api.v1.admin.failed-jobs.flush');
                Route::post('/failed-jobs/{id}/retry', [\App\Http\Controllers\Api\V1\Admin\FailedJobController::class, 'retry'])->name('api.v1.admin.failed-jobs.retry');
                Route::delete('/failed-jobs/{id}', [\App\Http\Controllers\Api\V1\Admin\FailedJobController::class, 'destroy'])->name('api.v1.admin.failed-jobs.destroy');
            });
        });
    });

    // Public Active Plans
    Route::get('/plans', [\App\Http\Controllers\Api\V1\PlanController::class, 'index'])->name('api.v1.plans.index');

    // ── Agent Auth (Public, Rate-Limited) ───────────────────────────────────
    Route::prefix('agent/auth')->group(function () {
        Route::post('/login', [\App\Http\Controllers\Api\V1\Agent\AgentAuthController::class, 'login'])
            ->middleware('throttle:login')
            ->name('api.v1.agent.auth.login');
    });

    // ── Agent Panel (Protected: auth + agent role) ──────────────────────────
    Route::prefix('agent')->middleware(['auth:sanctum', 'agent'])->group(function () {
        // Agent Auth
        Route::post('/auth/logout', [\App\Http\Controllers\Api\V1\Agent\AgentAuthController::class, 'logout'])->name('api.v1.agent.auth.logout');
        Route::get('/auth/me', [\App\Http\Controllers\Api\V1\Agent\AgentAuthController::class, 'me'])->name('api.v1.agent.auth.me');

        // Agent Profile Management
        Route::prefix('profile')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Agent\AgentProfileController::class, 'show'])->name('api.v1.agent.profile.show');
            Route::put('/', [\App\Http\Controllers\Api\V1\Agent\AgentProfileController::class, 'update'])->name('api.v1.agent.profile.update');
            Route::post('/avatar', [\App\Http\Controllers\Api\V1\Agent\AgentProfileController::class, 'uploadAvatar'])->name('api.v1.agent.profile.avatar.upload');
            Route::delete('/avatar', [\App\Http\Controllers\Api\V1\Agent\AgentProfileController::class, 'deleteAvatar'])->name('api.v1.agent.profile.avatar.delete');
            Route::post('/password', [\App\Http\Controllers\Api\V1\Agent\AgentProfileController::class, 'updatePassword'])->name('api.v1.agent.profile.password.update');
        });

        // Agent Dashboard
        Route::get('/dashboard', [\App\Http\Controllers\Api\V1\Agent\AgentDashboardController::class, 'index'])->name('api.v1.agent.dashboard');

        // Agent Card Management
        Route::prefix('cards')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'index'])->name('api.v1.agent.cards.index');
            Route::post('/', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'store'])->name('api.v1.agent.cards.store');
            Route::get('/limits', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'limits'])->name('api.v1.agent.cards.limits');
            Route::get('/plans', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'plans'])->name('api.v1.agent.cards.plans');
            Route::get('/expiring', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'expiring'])->name('api.v1.agent.cards.expiring');
            Route::get('/{id}', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'show'])->name('api.v1.agent.cards.show');
            Route::put('/{id}', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'update'])->name('api.v1.agent.cards.update');
            Route::patch('/{id}/username', [\App\Http\Controllers\Api\V1\UsernameController::class, 'updateForAgentCard'])->name('api.v1.agent.cards.username');
            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'destroy'])->name('api.v1.agent.cards.destroy');
            Route::post('/{id}/publish', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'publish'])->name('api.v1.agent.cards.publish');
            Route::post('/{id}/unpublish', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'unpublish'])->name('api.v1.agent.cards.unpublish');
            Route::post('/{id}/impersonate', [\App\Http\Controllers\Api\V1\Agent\AgentCardController::class, 'impersonate'])->name('api.v1.agent.cards.impersonate');
        });

        // Agent Messages (to the customers this agent created)
        Route::prefix('messages')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Agent\AgentMessageController::class, 'index'])->name('api.v1.agent.messages.index');
            Route::get('/recipients', [\App\Http\Controllers\Api\V1\Agent\AgentMessageController::class, 'recipients'])->name('api.v1.agent.messages.recipients');
            Route::post('/', [\App\Http\Controllers\Api\V1\Agent\AgentMessageController::class, 'store'])
                ->middleware('throttle:broadcast')
                ->name('api.v1.agent.messages.store');
            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Agent\AgentMessageController::class, 'destroy'])->name('api.v1.agent.messages.destroy');
        });

        // Agent landing page + leads
        Route::prefix('site')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'show'])->name('api.v1.agent.site.show');
            Route::put('/', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'update'])->name('api.v1.agent.site.update');
            Route::post('/publish', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'publish'])->name('api.v1.agent.site.publish');
            Route::post('/images', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'uploadImage'])
                ->middleware('throttle:30,1')
                ->name('api.v1.agent.site.images');
        });
        Route::get('/leads', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'leads'])->name('api.v1.agent.leads.index');
        Route::patch('/leads/{id}/read', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'markLeadRead'])->name('api.v1.agent.leads.read');
        Route::delete('/leads/{id}', [\App\Http\Controllers\Api\V1\Agent\AgentSiteController::class, 'destroyLead'])->name('api.v1.agent.leads.destroy');

        // Agent Earnings
        Route::get('/earnings', [\App\Http\Controllers\Api\V1\Agent\AgentEarningsController::class, 'summary'])->name('api.v1.agent.earnings');
        Route::get('/earnings/transactions', [\App\Http\Controllers\Api\V1\Agent\AgentEarningsController::class, 'transactions'])->name('api.v1.agent.earnings.transactions');

        // Agent Templates & Themes (reuse existing public endpoints)
        Route::get('/templates', [TemplateController::class, 'index'])->name('api.v1.agent.templates');
    });

    // ── Franchise Auth (Public, Rate-Limited) ───────────────────────────────
    Route::post('/franchise/auth/login', [\App\Http\Controllers\Api\V1\Franchise\FranchiseAuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('api.v1.franchise.auth.login');

    // ── Franchise Panel (owner + staff; some routes owner only) ─────────────
    Route::prefix('franchise')->middleware(['auth:sanctum', 'franchise'])->group(function () {
        $auth = \App\Http\Controllers\Api\V1\Franchise\FranchiseAuthController::class;
        $cards = \App\Http\Controllers\Api\V1\Franchise\FranchiseCardController::class;
        $staff = \App\Http\Controllers\Api\V1\Franchise\FranchiseStaffController::class;

        Route::post('/auth/logout', [$auth, 'logout'])->name('api.v1.franchise.auth.logout');
        Route::get('/auth/me', [$auth, 'me'])->name('api.v1.franchise.auth.me');
        Route::post('/auth/password', [$auth, 'updatePassword'])->name('api.v1.franchise.auth.password');

        Route::get('/dashboard', [$staff, 'dashboard'])->name('api.v1.franchise.dashboard');
        Route::get('/analytics', [$staff, 'analytics'])->name('api.v1.franchise.analytics');
        Route::get('/templates', [TemplateController::class, 'index'])->name('api.v1.franchise.templates');
        Route::get('/payments', [$staff, 'payments'])->name('api.v1.franchise.payments.index');

        // Cash handovers: staff hand collected money (minus commission) to the owner, who confirms it.
        Route::get('/handovers', [$staff, 'handovers'])->name('api.v1.franchise.handovers.index');
        Route::post('/handovers', [$staff, 'recordHandover'])->name('api.v1.franchise.handovers.store');
        Route::delete('/handovers/{id}', [$staff, 'deleteHandover'])->name('api.v1.franchise.handovers.destroy');
        Route::post('/handovers/{id}/confirm', [$staff, 'confirmHandover'])->middleware('franchise:owner')->name('api.v1.franchise.handovers.confirm');
        Route::post('/handovers/{id}/reject', [$staff, 'rejectHandover'])->middleware('franchise:owner')->name('api.v1.franchise.handovers.reject');

        Route::prefix('cards')->group(function () use ($cards) {
            Route::get('/', [$cards, 'index'])->name('api.v1.franchise.cards.index');
            Route::post('/', [$cards, 'store'])->name('api.v1.franchise.cards.store');
            Route::get('/limits', [$cards, 'limits'])->name('api.v1.franchise.cards.limits');
            Route::get('/plans', [$cards, 'plans'])->name('api.v1.franchise.cards.plans');
            Route::get('/expiring', [$cards, 'expiring'])->name('api.v1.franchise.cards.expiring');
            Route::get('/{id}', [$cards, 'show'])->name('api.v1.franchise.cards.show');
            Route::put('/{id}', [$cards, 'update'])->name('api.v1.franchise.cards.update');
            Route::delete('/{id}', [$cards, 'destroy'])->middleware('franchise:owner')->name('api.v1.franchise.cards.destroy');
            Route::post('/{id}/publish', [$cards, 'publish'])->name('api.v1.franchise.cards.publish');
            Route::post('/{id}/unpublish', [$cards, 'unpublish'])->name('api.v1.franchise.cards.unpublish');
            Route::post('/{id}/impersonate', [$cards, 'impersonate'])->name('api.v1.franchise.cards.impersonate');
            Route::post('/{id}/renew', [$cards, 'renew'])->name('api.v1.franchise.cards.renew');
            Route::patch('/{id}/username', [$cards, 'username'])->name('api.v1.franchise.cards.username');
        });

        // The franchise's own card plans and selling prices (owner manages; staff can list).
        $cardPlans = \App\Http\Controllers\Api\V1\Franchise\FranchiseCardPlanController::class;
        Route::get('/card-plans', [$cardPlans, 'index'])->name('api.v1.franchise.card-plans.index');
        Route::post('/card-plans', [$cardPlans, 'store'])->middleware('franchise:owner')->name('api.v1.franchise.card-plans.store');
        Route::put('/card-plans/{id}', [$cardPlans, 'update'])->middleware('franchise:owner')->name('api.v1.franchise.card-plans.update');

        Route::prefix('staff')->middleware('franchise:owner')->group(function () use ($staff) {
            Route::get('/', [$staff, 'index'])->name('api.v1.franchise.staff.index');
            Route::post('/', [$staff, 'store'])->name('api.v1.franchise.staff.store');
            Route::put('/{id}', [$staff, 'update'])->name('api.v1.franchise.staff.update');
            Route::delete('/{id}', [$staff, 'destroy'])->name('api.v1.franchise.staff.destroy');
            Route::post('/{id}/payments', [$staff, 'recordPayment'])->name('api.v1.franchise.staff.payments.store');
            Route::post('/{id}/impersonate', [$staff, 'impersonate'])->name('api.v1.franchise.staff.impersonate');
        });
        Route::delete('/payments/{paymentId}', [$staff, 'deletePayment'])->middleware('franchise:owner')->name('api.v1.franchise.payments.destroy');

        // Franchise landing page + own domain + leads — owner only, same handlers as the agent's site.
        Route::middleware('franchise:owner')->group(function () {
            $site = \App\Http\Controllers\Api\V1\Agent\AgentSiteController::class;
            Route::get('/site', [$site, 'show'])->name('api.v1.franchise.site.show');
            Route::put('/site', [$site, 'update'])->name('api.v1.franchise.site.update');
            Route::post('/site/publish', [$site, 'publish'])->name('api.v1.franchise.site.publish');
            Route::put('/site/domain', [$site, 'setDomain'])->middleware('throttle:10,1')->name('api.v1.franchise.site.domain');
            Route::post('/site/domain/check', [$site, 'checkDomain'])->middleware('throttle:10,1')->name('api.v1.franchise.site.domain.check');
            Route::delete('/site/domain', [$site, 'removeDomain'])->name('api.v1.franchise.site.domain.remove');
            Route::post('/site/images', [$site, 'uploadImage'])->middleware('throttle:30,1')->name('api.v1.franchise.site.images');
            Route::get('/leads', [$site, 'leads'])->name('api.v1.franchise.leads.index');
            Route::patch('/leads/{id}/read', [$site, 'markLeadRead'])->name('api.v1.franchise.leads.read');
            Route::delete('/leads/{id}', [$site, 'destroyLead'])->name('api.v1.franchise.leads.destroy');
        });
    });

    // Public Webhooks
    Route::post('/webhooks/stripe', [\App\Http\Controllers\Api\V1\WebhookController::class, 'handleStripe'])->name('api.v1.webhooks.stripe');

    // Internal Server-to-Server Protected Domain & Sitemap Resolution
    Route::get('/internal/domains/resolve', [InternalDomainResolutionController::class, 'resolve'])->name('api.v1.internal.domains.resolve');
    Route::get('/internal/sitemap-profiles', [\App\Http\Controllers\Api\V1\InternalSitemapController::class, 'index'])->name('api.v1.internal.sitemap-profiles');
});
