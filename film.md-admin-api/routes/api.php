<?php

use App\Http\Controllers\Api\Admin\AccountingTransactionController;
use App\Http\Controllers\Api\Admin\AdCampaignController;
use App\Http\Controllers\Api\Admin\AdCampaignReportController;
use App\Http\Controllers\Api\Admin\AdStatsController;
use App\Http\Controllers\Api\Admin\AnalyticsController;
use App\Http\Controllers\Api\Admin\AuditLogController;
use App\Http\Controllers\Api\Admin\AvailabilityWindowController;
use App\Http\Controllers\Api\Admin\BackupController;
use App\Http\Controllers\Api\Admin\BunnyHealthController;
use App\Http\Controllers\Api\Admin\CmsPageController;
use App\Http\Controllers\Api\Admin\ContentController;
use App\Http\Controllers\Api\Admin\ContentCreatorController;
use App\Http\Controllers\Api\Admin\ContentFinancialsController;
use App\Http\Controllers\Api\Admin\ContentReviewController as AdminContentReviewController;
use App\Http\Controllers\Api\Admin\CostSettingsController;
use App\Http\Controllers\Api\Admin\CouponController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\ExportController;
use App\Http\Controllers\Api\Admin\FinanceReportController;
use App\Http\Controllers\Api\Admin\FinancialSummaryController;
use App\Http\Controllers\Api\Admin\GeoStatsController;
use App\Http\Controllers\Api\Admin\HomeCurationController;
use App\Http\Controllers\Api\Admin\MenuController;
use App\Http\Controllers\Api\Admin\MenuItemController;
use App\Http\Controllers\Api\Admin\OfferController;
use App\Http\Controllers\Api\Admin\PaymentTopUpController;
use App\Http\Controllers\Api\Admin\PlatformSettingsController;
use App\Http\Controllers\Api\Admin\PlaybackOpsController;
use App\Http\Controllers\Api\Admin\PricePlanController;
use App\Http\Controllers\Api\Admin\PurchaseReturnController;
use App\Http\Controllers\Api\Admin\ReportingSettlementController;
use App\Http\Controllers\Api\Admin\RightsReportingController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\StorefrontCacheController;
use App\Http\Controllers\Api\Admin\SubtitleController;
use App\Http\Controllers\Api\Admin\TaxonomyController;
use App\Http\Controllers\Api\Admin\UploadController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Admin\WatchPartyController;
use App\Http\Controllers\Api\AdsController;
use App\Http\Controllers\Api\AppleWebhookController;
use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Auth\DeviceAuthController;
use App\Http\Controllers\Api\Auth\InvitationController;
use App\Http\Controllers\Api\BunnyWebhookController;
use App\Http\Controllers\Api\ContentReviewController;
use App\Http\Controllers\Api\CyberSourceThreeDsReturnController;
use App\Http\Controllers\Api\CyberSourceWebhookController;
use App\Http\Controllers\Api\MiaSignalController;
use App\Http\Controllers\Api\OpenApiController;
use App\Http\Controllers\Api\PayFilmotecaCallbackController;
use App\Http\Controllers\Api\PublicCatalogController;
use App\Http\Controllers\Api\PublicCmsController;
use App\Http\Controllers\Api\PublicImageController;
use App\Http\Controllers\Api\PublicPlatformSettingsController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StorefrontAppleIapController;
use App\Http\Controllers\Api\StorefrontController;
use App\Http\Controllers\Api\StorefrontCouponController;
use App\Http\Controllers\Api\StorefrontDeviceController;
use App\Http\Controllers\Api\StorefrontParentalController;
use App\Http\Controllers\Api\StorefrontProfileController;
use App\Http\Controllers\Api\StorefrontSavedCardController;
use App\Http\Controllers\Api\StorefrontTrackingController;
use App\Http\Controllers\Api\StorefrontWalletTopUpController;
use App\Http\Controllers\Api\StorefrontWatchPartyController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
        Route::post('register/verify', [AuthController::class, 'verifyRegistration'])->middleware('throttle:auth-code');
        Route::post('register/resend', [AuthController::class, 'resendRegistrationCode'])->middleware('throttle:auth-code');
        Route::get('register/confirm/{token}', [AuthController::class, 'confirmRegistrationLink'])
            ->where('token', '[A-Fa-f0-9]{64}')
            ->middleware('throttle:30,1')
            ->name('auth.register.confirm');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
        // Two-step login: emailed code, then (if required) a new password.
        Route::post('login/verify', [AuthController::class, 'verifyLogin'])->middleware('throttle:auth-challenge');
        Route::post('login/resend', [AuthController::class, 'resendLoginCode'])->middleware('throttle:auth-challenge');
        Route::post('login/password', [AuthController::class, 'changePasswordOnLogin'])->middleware('throttle:auth-challenge');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-code');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-code');

        // Device pairing (TV "log in with a code", RFC 8628)
        Route::post('device/code', [DeviceAuthController::class, 'requestCode'])->middleware('throttle:30,1');
        Route::post('device/token', [DeviceAuthController::class, 'pollToken'])->middleware('throttle:240,1');
    });

    Route::prefix('invites')->middleware('throttle:auth-invite')->group(function (): void {
        Route::get('{token}', [InvitationController::class, 'show']);
        Route::post('{token}/accept', [InvitationController::class, 'accept']);
    });

    Route::prefix('public')->group(function (): void {
        Route::get('home-version', [PublicCatalogController::class, 'homeVersion']);
        Route::get('home', [PublicCatalogController::class, 'home']);
        Route::get('catalog', [PublicCatalogController::class, 'catalog']);
        Route::get('content/{slug}/share-preview', [PublicCatalogController::class, 'sharePreview']);
        Route::get('content/{slug}', [PublicCatalogController::class, 'show']);
        Route::get('content/{slug}/reviews', [ContentReviewController::class, 'index']);
        Route::get('content/{slug}/premiere', [PublicCatalogController::class, 'premiere']);
        Route::get('pages/{slug}', [PublicCmsController::class, 'page']);
        Route::get('menus/{location}', [PublicCmsController::class, 'menu']);
        Route::get('settings', [PublicPlatformSettingsController::class, 'show']);
        Route::get('images/resize', [PublicImageController::class, 'resize']);

        // Watch parties — public room read access (anonymous viewers can see room state)
        Route::get('watch-parties/{roomCode}', [StorefrontWatchPartyController::class, 'show']);
        Route::get('watch-parties/{roomCode}/chat', [StorefrontWatchPartyController::class, 'chatHistory']);
    });

    Route::prefix('webhooks/bunny')->middleware('throttle:240,1')->group(function (): void {
        Route::post('video', [BunnyWebhookController::class, 'video']);
        Route::post('ads', [BunnyWebhookController::class, 'ads']);
    });

    // Deliberately neutral paths: content blockers match "/ads/" by pattern, so
    // the previous URLs were dropped for a large share of viewers before the
    // request ever reached us — which is indistinguishable from "no campaigns".
    Route::get('playback/break-tag', [AdsController::class, 'vast'])->middleware('throttle:240,1')->name('playback.break_tag');
    // Returns every break for one playback in a single response.
    Route::get('playback/breaks', [AdsController::class, 'vmap'])->middleware('throttle:240,1')->name('playback.breaks');
    // GET for VAST tracking pixels, POST because navigator.sendBeacon() — which
    // is what lets a "complete" or "skip" ping survive the tab closing — always
    // issues a POST.
    Route::match(['get', 'post'], 'playback/beacon', [AdsController::class, 'track'])
        ->middleware('throttle:600,1')
        ->name('playback.beacon');
    Route::post('playback/beacon-batch', [AdsController::class, 'event'])->middleware('throttle:240,1');
    Route::any('payments/pay-filmoteca/callback', PayFilmotecaCallbackController::class)->middleware('throttle:120,1');
    // Victoriabank MIA signals; same handler as /api/signals below, in case the bank lets us choose the path.
    Route::post('payments/mia/signals', MiaSignalController::class)->middleware('throttle:240,1');
    // CyberSource (Victoriabank cards) webhooks — v-c-signature checked in CyberSourcePaymentService.
    Route::post('webhooks/cybersource', CyberSourceWebhookController::class)->middleware('throttle:240,1');
    // 3-D Secure challenge of a saved-card payment: the issuer's page posts back here inside our iframe.
    Route::match(['get', 'post'], 'payments/cybersource/3ds-return/{topUp}', CyberSourceThreeDsReturnController::class)
        ->middleware('throttle:60,1')
        ->name('payments.cybersource.3ds_return');
    // App Store Server Notifications V2 — authenticity comes from Apple's JWS signature
    // (verified in AppleIapService), not a shared secret, so no extra auth middleware here.
    Route::prefix('webhooks/apple')->middleware('throttle:240,1')->group(function (): void {
        Route::post('notifications', [AppleWebhookController::class, 'notifications']);
    });
    Route::get('docs/openapi.json', [OpenApiController::class, 'show']);

    // Short-lived signed links issued by the admin backup page.
    Route::get('backups/download', [BackupController::class, 'download'])
        ->middleware(['signed', 'throttle:30,1'])
        ->name('backups.download');

    Route::middleware('api.token')->group(function (): void {
        Route::prefix('auth')->group(function (): void {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
        });

        Route::prefix('settings')->group(function (): void {
            Route::put('profile', [SettingsController::class, 'updateProfile']);
            Route::put('password', [SettingsController::class, 'updatePassword'])->middleware('throttle:10,1');
            // App Store Review Guideline 5.1.1(v) — in-app account deletion.
            Route::delete('account', [SettingsController::class, 'destroyAccount'])->middleware('throttle:5,1');
        });

        // Device pairing — the logged-in user approves a TV code from their phone/PC.
        Route::get('device/{userCode}', [StorefrontDeviceController::class, 'show']);
        Route::post('device/authorize', [StorefrontDeviceController::class, 'authorize'])->middleware('throttle:30,1');

        Route::prefix('storefront')->middleware('permission:storefront.access')->group(function (): void {
            Route::get('account', [StorefrontController::class, 'account']);
            Route::put('billing-address', [StorefrontController::class, 'updateBillingAddress'])->middleware('throttle:20,1');
            Route::post('profiles', [StorefrontProfileController::class, 'store'])->middleware('permission:profile.manage');
            Route::patch('profiles/{profile}', [StorefrontProfileController::class, 'update'])->middleware('permission:profile.manage');
            Route::delete('profiles/{profile}', [StorefrontProfileController::class, 'destroy'])->middleware('permission:profile.manage');
            Route::put('profiles/{profile}/favorites/{identifier}', [StorefrontProfileController::class, 'favorite'])->middleware('permission:profile.manage');
            Route::delete('profiles/{profile}/favorites/{identifier}', [StorefrontProfileController::class, 'unfavorite'])->middleware('permission:profile.manage');

            // Parental control
            Route::post('profiles/{profile}/parental/pin', [StorefrontParentalController::class, 'setPin'])->middleware(['permission:profile.manage', 'throttle:10,1']);
            Route::delete('profiles/{profile}/parental/pin', [StorefrontParentalController::class, 'clearPin'])->middleware(['permission:profile.manage', 'throttle:10,1']);
            Route::post('profiles/{profile}/parental/unlock', [StorefrontParentalController::class, 'unlock'])->middleware(['permission:profile.manage', 'throttle:10,1']);

            // Coupons
            Route::post('coupons/preview', [StorefrontCouponController::class, 'preview'])->middleware(['permission:content.purchase', 'throttle:30,1']);

            Route::get('wallet/top-up-methods', [StorefrontWalletTopUpController::class, 'methods'])->middleware('permission:wallet.top_up');
            Route::get('wallet/top-ups/latest', [StorefrontWalletTopUpController::class, 'latest'])->middleware('permission:wallet.top_up');
            Route::post('wallet/top-ups', [StorefrontWalletTopUpController::class, 'store'])->middleware(['permission:wallet.top_up', 'throttle:20,1']);
            Route::get('wallet/top-ups/{topUp}', [StorefrontWalletTopUpController::class, 'show'])->middleware('permission:wallet.top_up');
            Route::get('wallet/top-ups/{topUp}/receipt', [StorefrontWalletTopUpController::class, 'receipt'])->middleware(['permission:wallet.top_up', 'throttle:30,1']);
            Route::post('wallet/top-ups/{topUp}/cancel', [StorefrontWalletTopUpController::class, 'cancel'])->middleware(['permission:wallet.top_up', 'throttle:20,1']);
            Route::post('wallet/top-ups/{topUp}/card-result', [StorefrontWalletTopUpController::class, 'cardResult'])->middleware(['permission:wallet.top_up', 'throttle:30,1']);
            Route::post('wallet/top-ups/{topUp}/card-authorize', [StorefrontWalletTopUpController::class, 'cardAuthorize'])->middleware(['permission:wallet.top_up', 'throttle:20,1']);
            // Cards kept as CyberSource TMS tokens: list (retrieve), make default (update), delete.
            Route::get('wallet/cards', [StorefrontSavedCardController::class, 'index'])->middleware('permission:wallet.top_up');
            Route::post('wallet/cards/{card}/default', [StorefrontSavedCardController::class, 'makeDefault'])->middleware(['permission:wallet.top_up', 'throttle:20,1']);
            Route::delete('wallet/cards/{card}', [StorefrontSavedCardController::class, 'destroy'])->middleware(['permission:wallet.top_up', 'throttle:20,1']);
            // iOS-only: StoreKit credit pack redemption. Web/Android/TV keep using wallet/top-ups above.
            Route::get('wallet/apple-iap/packs', [StorefrontAppleIapController::class, 'packs']);
            Route::post('wallet/apple-iap/redeem', [StorefrontAppleIapController::class, 'redeem'])->middleware(['permission:wallet.top_up', 'throttle:20,1']);

            Route::post('offers/{offer}/purchase', [StorefrontController::class, 'purchase'])->middleware('permission:content.purchase');
            Route::get('content/{identifier}/playback', [StorefrontController::class, 'playback'])->middleware('permission:content.watch');
            Route::post('content/{identifier}/playback/session', [StorefrontTrackingController::class, 'startPlaybackSession'])->middleware(['permission:content.watch', 'throttle:180,1']);
            Route::post('tracking/watch-progress', [StorefrontTrackingController::class, 'updateWatchProgress'])->middleware(['permission:content.watch', 'throttle:240,1']);
            Route::post('tracking/heartbeat', [StorefrontTrackingController::class, 'heartbeat'])->middleware(['permission:content.watch', 'throttle:240,1']);
            Route::get('continue-watching', [StorefrontTrackingController::class, 'continueWatching'])->middleware('permission:content.watch');
            Route::get('content/{identifier}/recommendations', [StorefrontTrackingController::class, 'recommendations'])->middleware('permission:content.watch');
            Route::post('content/{identifier}/reviews', [ContentReviewController::class, 'store'])->middleware(['permission:storefront.access', 'throttle:20,1']);
            Route::delete('content/{identifier}/reviews/{review}', [ContentReviewController::class, 'destroy'])->middleware(['permission:storefront.access', 'throttle:20,1']);
            Route::post('content/{identifier}/reviews/{review}/report', [ContentReviewController::class, 'report'])->middleware(['permission:storefront.access', 'throttle:20,1']);
            Route::post('users/{user}/block', [ContentReviewController::class, 'blockUser'])->middleware(['permission:storefront.access', 'throttle:20,1']);
            Route::get('users/blocked', [ContentReviewController::class, 'blockedUsers'])->middleware('permission:storefront.access');
            Route::delete('users/{user}/block', [ContentReviewController::class, 'unblockUser'])->middleware(['permission:storefront.access', 'throttle:20,1']);

            // Watch party participation
            Route::post('watch-parties/{roomCode}/join', [StorefrontWatchPartyController::class, 'join'])->middleware('permission:content.watch');
            Route::post('watch-parties/{roomCode}/chat', [StorefrontWatchPartyController::class, 'postChat'])->middleware(['permission:content.watch', 'throttle:60,1']);
        });

        Route::prefix('admin')->middleware('admin.panel')->group(function (): void {
            Route::get('dashboard', [DashboardController::class, 'index']);
            Route::get('analytics', [AnalyticsController::class, 'index']);
            Route::get('accounting/transactions', [AccountingTransactionController::class, 'index'])->middleware('permission:commerce.view_billing');
            Route::get('financial-summary', [FinancialSummaryController::class, 'show'])->middleware('permission:commerce.view_billing');
            Route::get('reporting', [RightsReportingController::class, 'dashboard'])->middleware('permission:content.view_financials');
            Route::get('reporting/commercial', [RightsReportingController::class, 'commercial'])->middleware('permission:content.view_financials');
            Route::get('reporting/profiles', [RightsReportingController::class, 'profiles'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/holders', [RightsReportingController::class, 'onboardHolder'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/contracts', [RightsReportingController::class, 'storeContract'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/fiscal-profiles', [RightsReportingController::class, 'storeFiscalProfile'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/settings', [RightsReportingController::class, 'storeSettings'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/capture-missing', [RightsReportingController::class, 'captureMissing'])->middleware('permission:reporting.manage_profiles');
            Route::get('reporting/settlements', [ReportingSettlementController::class, 'index'])->middleware('permission:content.view_financials');
            Route::get('reporting/periods', [ReportingSettlementController::class, 'periods'])->middleware('permission:content.view_financials');
            Route::post('reporting/periods/{month}/close', [ReportingSettlementController::class, 'close'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/payouts', [ReportingSettlementController::class, 'storePayout'])->middleware('permission:reporting.manage_profiles');
            Route::patch('reporting/payouts/{payout}', [ReportingSettlementController::class, 'updatePayout'])->middleware('permission:reporting.manage_profiles');
            Route::delete('reporting/payouts/{payout}', [ReportingSettlementController::class, 'destroyPayout'])->middleware('permission:reporting.manage_profiles');
            Route::get('reporting/unvalidated', [ReportingSettlementController::class, 'unvalidated'])->middleware('permission:content.view_financials');
            Route::get('reporting/apple-settlements', [ReportingSettlementController::class, 'appleImports'])->middleware('permission:reporting.manage_profiles');
            Route::post('reporting/apple-settlements', [ReportingSettlementController::class, 'storeAppleImport'])->middleware('permission:reporting.manage_profiles');
            Route::get('payments/top-ups', [PaymentTopUpController::class, 'index'])->middleware('permission:commerce.view_billing');
            Route::post('payments/top-ups/{topUp}/refunds', [PaymentTopUpController::class, 'refund'])->middleware('permission:commerce.process_refunds');
            Route::post('payments/top-ups/{topUp}/manual-refunds', [PaymentTopUpController::class, 'manualRefund'])->middleware('permission:commerce.process_refunds');
            Route::post('wallet-transactions/{transaction}/return', PurchaseReturnController::class)->middleware('permission:commerce.process_refunds');
            Route::post('payments/top-ups/{topUp}/recheck', [PaymentTopUpController::class, 'recheck'])->middleware(['permission:commerce.view_billing', 'throttle:30,1']);
            Route::get('cost-settings', [CostSettingsController::class, 'index'])->middleware('permission:commerce.view_billing');
            Route::post('cost-settings', [CostSettingsController::class, 'store'])->middleware('permission:commerce.manage_costs');
            Route::get('finance/report', [FinanceReportController::class, 'show'])->middleware('permission:content.view_financials');
            Route::get('exports', [ExportController::class, 'index'])->middleware('permission:commerce.view_billing');
            Route::post('exports', [ExportController::class, 'store'])->middleware('permission:content.view_financials');
            Route::get('exports/{exportJob}/download', [ExportController::class, 'download'])->middleware('permission:content.view_financials');
            Route::get('home-curation', [HomeCurationController::class, 'index'])->middleware('permission:settings.edit_home_curation');
            Route::put('home-curation', [HomeCurationController::class, 'update'])->middleware('permission:settings.edit_home_curation');
            Route::delete('cache', [StorefrontCacheController::class, 'destroy'])->middleware('permission:settings.edit_home_curation');
            Route::delete('storefront-cache', [StorefrontCacheController::class, 'destroy'])->middleware('permission:settings.edit_home_curation');
            Route::get('playback/sessions', [PlaybackOpsController::class, 'index'])->middleware('permission:playback.view_sessions');
            Route::post('playback/sessions/{playbackSession}/revoke', [PlaybackOpsController::class, 'revoke'])->middleware('permission:playback.revoke_tokens');
            Route::get('ad-campaigns', [AdCampaignController::class, 'index'])->middleware('permission:advertising.view');
            Route::post('ad-campaigns', [AdCampaignController::class, 'store'])->middleware('permission:advertising.manage');
            Route::patch('ad-campaigns/{campaign}', [AdCampaignController::class, 'update'])->middleware('permission:advertising.manage');
            Route::delete('ad-campaigns/{campaign}', [AdCampaignController::class, 'destroy'])->middleware('permission:advertising.manage');
            Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('permission:moderation.view_audit_log');

            // Geo distribution (caiet §8)
            Route::get('geo-stats', [GeoStatsController::class, 'dashboard'])->middleware('permission:commerce.view_billing');

            // Platform settings (GA4, locales, etc.)
            Route::get('platform-settings', [PlatformSettingsController::class, 'index'])->middleware('permission:settings.edit_home_curation');
            Route::put('platform-settings', [PlatformSettingsController::class, 'update'])->middleware('permission:settings.edit_home_curation');

            // Coupons (caiet §9)
            Route::get('coupons', [CouponController::class, 'index'])->middleware('permission:commerce.view');
            Route::post('coupons', [CouponController::class, 'store'])->middleware('permission:commerce.create_offers');
            Route::patch('coupons/{coupon}', [CouponController::class, 'update'])->middleware('permission:commerce.edit_offers');
            Route::delete('coupons/{coupon}', [CouponController::class, 'destroy'])->middleware('permission:commerce.edit_offers');

            // Watch parties (caiet §14.4)
            Route::get('watch-parties', [WatchPartyController::class, 'index'])->middleware('permission:content.view');
            Route::post('watch-parties', [WatchPartyController::class, 'store'])->middleware('permission:content.edit');
            Route::post('watch-parties/{party}/start', [WatchPartyController::class, 'start'])->middleware('permission:content.edit');
            Route::post('watch-parties/{party}/end', [WatchPartyController::class, 'end'])->middleware('permission:content.edit');
            Route::delete('watch-parties/{party}', [WatchPartyController::class, 'destroy'])->middleware('permission:content.edit');

            // Content creators (admin)
            Route::get('content-creators', [ContentCreatorController::class, 'index'])->middleware('permission:users.view');
            Route::post('content-creators', [ContentCreatorController::class, 'store'])->middleware('permission:users.invite');
            Route::patch('content-creators/{creator}', [ContentCreatorController::class, 'update'])->middleware('permission:users.edit');
            Route::delete('content-creators/{creator}', [ContentCreatorController::class, 'destroy'])->middleware('permission:users.edit');
            Route::post('content-creators/{creator}/access/invite', [ContentCreatorController::class, 'inviteAccess'])->middleware(['permission:users.invite', 'throttle:20,1']);
            Route::post('content-creators/{creator}/access/resend', [ContentCreatorController::class, 'resendAccess'])->middleware(['permission:users.invite', 'throttle:20,1']);
            Route::post('content-creators/{creator}/access/link', [ContentCreatorController::class, 'linkAccess'])->middleware('permission:users.edit');
            Route::delete('content-creators/{creator}/access', [ContentCreatorController::class, 'unlinkAccess'])->middleware('permission:users.edit');
            Route::get('content-creators/{creator}/statements', [ContentCreatorController::class, 'statements'])->middleware('permission:commerce.view_billing');
            Route::get('content-creators/{creator}/statements/{statement}', [ContentCreatorController::class, 'statementDetail'])->middleware('permission:commerce.view_billing');

            // Per-campaign stats (caiet §3 enhanced)
            Route::get('ad-campaigns/{campaign}/stats', [AdStatsController::class, 'show'])->middleware('permission:advertising.view');
            Route::get('ad-campaigns/{campaign}/events', [AdStatsController::class, 'events'])->middleware('permission:advertising.view');
            Route::get('ad-campaigns/{campaign}/report', [AdCampaignReportController::class, 'show'])->middleware('permission:advertising.view');

            // VAST debug — see which campaign would serve, the resolved XML, and why others were excluded

            // Backups (Settings → Backup-uri)
            Route::prefix('backups')->middleware('permission:settings.manage_backups')->group(function (): void {
                Route::get('/', [BackupController::class, 'index']);
                Route::post('/', [BackupController::class, 'store']);
                Route::put('settings', [BackupController::class, 'updateSettings']);
                Route::post('settings/test-remote', [BackupController::class, 'testRemote'])->middleware('throttle:10,1');
                Route::post('settings/test-notification', [BackupController::class, 'testNotification'])->middleware('throttle:5,1');
                Route::post('pre-migration/download-link', [BackupController::class, 'preMigrationLink']);
                Route::get('{backupRun}', [BackupController::class, 'show'])->whereNumber('backupRun');
                Route::patch('{backupRun}', [BackupController::class, 'update'])->whereNumber('backupRun');
                Route::delete('{backupRun}', [BackupController::class, 'destroy'])->whereNumber('backupRun');
                Route::post('{backupRun}/restore-test', [BackupController::class, 'restoreTest'])->whereNumber('backupRun');
                Route::post('{backupRun}/download-link', [BackupController::class, 'downloadLink'])->whereNumber('backupRun');
            });

            // Bunny integration health probe (Settings → Bunny Health)
            Route::get('bunny/health', [BunnyHealthController::class, 'show'])->middleware('permission:settings.edit_home_curation');

            // Per-content subtitles (caiet §13)
            Route::get('content/{content}/subtitles', [SubtitleController::class, 'index'])->middleware('permission:content.view');
            Route::post('content/{content}/subtitles', [SubtitleController::class, 'store'])->middleware('permission:content.edit');
            Route::patch('content/{content}/subtitles/{track}', [SubtitleController::class, 'update'])->middleware('permission:content.edit');
            Route::delete('content/{content}/subtitles/{track}', [SubtitleController::class, 'destroy'])->middleware('permission:content.edit');

            // Per-content availability windows (caiet §4)
            Route::get('content/{content}/availability', [AvailabilityWindowController::class, 'index'])->middleware('permission:content.view');
            Route::post('content/{content}/availability', [AvailabilityWindowController::class, 'store'])->middleware('permission:content.edit');
            Route::patch('content/{content}/availability/{window}', [AvailabilityWindowController::class, 'update'])->middleware('permission:content.edit');
            Route::delete('content/{content}/availability/{window}', [AvailabilityWindowController::class, 'destroy'])->middleware('permission:content.edit');

            Route::get('users', [UserController::class, 'index'])->middleware('permission:users.view');
            Route::post('users/invite', [UserController::class, 'invite'])->middleware('permission:users.invite');
            Route::post('invitations/bulk-cancel', [UserController::class, 'bulkCancelInvitations'])->middleware(['permission:users.invite', 'throttle:20,1']);
            Route::post('invitations/{invitation}/cancel', [UserController::class, 'cancelInvitation'])->middleware('permission:users.invite');
            Route::patch('users/{user}/verify-email', [UserController::class, 'verifyEmail'])->middleware('permission:users.edit');
            Route::patch('users/{user}/wallet', [UserController::class, 'adjustWallet'])->middleware('permission:users.edit');
            Route::patch('users/{user}', [UserController::class, 'update'])->middleware('permission:users.edit');
            Route::post('users/bulk-delete', [UserController::class, 'bulkDestroy'])->middleware(['permission:users.delete', 'throttle:10,1']);
            Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware(['permission:users.delete', 'throttle:20,1']);

            Route::get('roles', [RoleController::class, 'index'])->middleware('permission:settings.manage_roles');
            Route::post('roles', [RoleController::class, 'store'])->middleware('permission:settings.manage_roles');
            Route::patch('roles/{role}', [RoleController::class, 'update'])->middleware('permission:settings.manage_roles');

            Route::post('upload', [UploadController::class, 'store'])->middleware('permission:content.create');
            Route::delete('upload', [UploadController::class, 'destroy'])->middleware('permission:content.edit');
            Route::post('pages/upload', [UploadController::class, 'store'])->middleware('permission:cms.create,cms.edit');

            Route::get('pages', [CmsPageController::class, 'index'])->middleware('permission:cms.view');
            Route::get('pages/options', [CmsPageController::class, 'options'])->middleware('permission:cms.view');
            Route::post('pages', [CmsPageController::class, 'store'])->middleware('permission:cms.create');
            Route::get('pages/{cmsPage}', [CmsPageController::class, 'show'])->middleware('permission:cms.view');
            Route::patch('pages/{cmsPage}', [CmsPageController::class, 'update'])->middleware('permission:cms.edit');
            Route::delete('pages/{cmsPage}', [CmsPageController::class, 'destroy'])->middleware('permission:cms.delete');

            Route::get('menus', [MenuController::class, 'index'])->middleware('permission:cms.view');
            Route::get('menus/options', [MenuController::class, 'options'])->middleware('permission:cms.view');
            Route::post('menus', [MenuController::class, 'store'])->middleware('permission:cms.create');
            Route::get('menus/{menu}', [MenuController::class, 'show'])->middleware('permission:cms.view');
            Route::patch('menus/{menu}', [MenuController::class, 'update'])->middleware('permission:cms.edit');
            Route::delete('menus/{menu}', [MenuController::class, 'destroy'])->middleware('permission:cms.delete');
            Route::post('menus/{menu}/items', [MenuItemController::class, 'store'])->middleware('permission:cms.edit');
            Route::patch('menus/{menu}/items/{item}', [MenuItemController::class, 'update'])->middleware('permission:cms.edit');
            Route::delete('menus/{menu}/items/{item}', [MenuItemController::class, 'destroy'])->middleware('permission:cms.edit');
            Route::put('menus/{menu}/items/reorder', [MenuItemController::class, 'reorder'])->middleware('permission:cms.edit');

            Route::get('content', [ContentController::class, 'index'])->middleware('permission:content.view');
            Route::get('content/options', [ContentController::class, 'options'])->middleware('permission:content.view');
            Route::get('content/{content}', [ContentController::class, 'show'])->middleware('permission:content.view');
            Route::get('content/{content}/financials', [ContentFinancialsController::class, 'show'])->middleware('permission:commerce.view_billing,content.view_financials');
            Route::get('content/{content}/reviews', [AdminContentReviewController::class, 'index'])->middleware('permission:content.view');
            Route::post('content', [ContentController::class, 'store'])->middleware('permission:content.create');
            Route::patch('content/{content}', [ContentController::class, 'update'])->middleware('permission:content.edit');
            Route::delete('content/{content}', [ContentController::class, 'destroy'])->middleware('permission:content.delete');
            Route::get('reviews', [AdminContentReviewController::class, 'index'])->middleware('permission:content.view');
            Route::patch('reviews/{review}', [AdminContentReviewController::class, 'update'])->middleware('permission:content.edit');
            Route::delete('reviews/{review}', [AdminContentReviewController::class, 'destroy'])->middleware('permission:content.edit');

            Route::get('offers', [OfferController::class, 'index'])->middleware('permission:commerce.view');
            Route::post('offers', [OfferController::class, 'store'])->middleware('permission:commerce.create_offers');
            Route::patch('offers/{offer}', [OfferController::class, 'update'])->middleware('permission:commerce.edit_offers');
            Route::delete('offers/{offer}', [OfferController::class, 'destroy'])->middleware('permission:commerce.edit_offers');

            Route::get('price-plans', [PricePlanController::class, 'index'])->middleware('permission:commerce.view');
            Route::post('price-plans', [PricePlanController::class, 'store'])->middleware('permission:commerce.create_offers');
            Route::patch('price-plans/{pricePlan}', [PricePlanController::class, 'update'])->middleware('permission:commerce.edit_offers');
            Route::post('price-plans/{pricePlan}/preview', [PricePlanController::class, 'preview'])->middleware('permission:commerce.view');
            Route::get('price-plans/{pricePlan}/contents', [PricePlanController::class, 'contents'])->middleware('permission:commerce.view');
            Route::post('price-plans/{pricePlan}/apply', [PricePlanController::class, 'apply'])->middleware('permission:commerce.edit_offers');
            Route::post('price-plans/{pricePlan}/detach', [PricePlanController::class, 'detach'])->middleware('permission:commerce.edit_offers');
            Route::put('contents/{content}/price-plans', [PricePlanController::class, 'setForContent'])->middleware('permission:commerce.edit_offers');
            Route::delete('price-plans/{pricePlan}', [PricePlanController::class, 'destroy'])->middleware('permission:commerce.edit_offers');

            Route::get('taxonomies', [TaxonomyController::class, 'index'])->middleware('permission:taxonomies.view');
            Route::post('taxonomies', [TaxonomyController::class, 'store'])->middleware('permission:taxonomies.create');
            Route::patch('taxonomies/{taxonomy}', [TaxonomyController::class, 'update'])->middleware('permission:taxonomies.edit');
            Route::delete('taxonomies/{taxonomy}', [TaxonomyController::class, 'destroy'])->middleware('permission:taxonomies.delete');
        });
    });
});

// Victoriabank MIA posts payment / expiration signals to https://<host>/api/signals —
// a fixed path outside v1. Authenticity comes from the RS256 JWT signed with VBCA.crt.
Route::post('signals', MiaSignalController::class)->middleware('throttle:240,1');
