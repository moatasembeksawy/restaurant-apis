<?php

declare(strict_types=1);

use App\Modules\Delivery\Aggregators\Http\Controllers\AggregatorWebhookController;
use App\Modules\Delivery\QRMenu\Http\Controllers\QRMenuController;
use App\Modules\Delivery\QRMenu\Http\Controllers\QRMenuThemeFileController;
use App\Modules\Delivery\Telephony\Http\Controllers\IncomingCallController;
use App\Modules\Delivery\WhatsApp\Http\Controllers\WhatsAppWebhookController;
use App\Modules\POS\Offline\Http\Controllers\LocalHubController;
use App\Modules\Tenant\Http\Controllers\FawryWebhookController;
use App\Modules\Tenant\Http\Controllers\OnboardingController;
use App\Modules\Tenant\Http\Controllers\PaymobWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {

    // ── Public onboarding ──────────────────────────────────────────────────────
    Route::post('onboarding/register', [OnboardingController::class, 'register']);

    // ── Auth (public + authenticated — handled inside module) ──────────────────
    require base_path('app/Modules/Auth/routes/api.php');

    // ── Platform admin (SaaS operator — no tenant context) ─────────────────────
    Route::prefix('admin')->group(function (): void {
        require base_path('app/Modules/Platform/routes/api.php');
    });

    // ── Authenticated + tenant-resolved routes ─────────────────────────────────
    Route::middleware(['auth:sanctum', 'tenant', 'tenant.rate_limit', 'verified.email', 'branch.access'])->group(function (): void {

        // Phase 1 — POS
        require base_path('app/Modules/POS/routes/api.php');

        // Phase 2 — Delivery (scaffolded, features behind plan gate)
        require base_path('app/Modules/Delivery/routes/api.php');

        // Phase 3 — Inventory (scaffolded, features behind plan gate)
        require base_path('app/Modules/Inventory/routes/api.php');

        // Phase 4 — Intelligence (scaffolded, features behind plan gate)
        require base_path('app/Modules/Intelligence/routes/api.php');

        // Tenant / Subscription management
        require base_path('app/Modules/Tenant/routes/api.php');
    });

    // ── LAN POS hub (no tenant/MySQL — kitchen and POS on the restaurant LAN) ─
    Route::prefix('hub')->middleware('hub.enabled')->group(function (): void {
        Route::get('health', [LocalHubController::class, 'health']);
        Route::middleware('hub.token')->group(function (): void {
            Route::get('snapshot', [LocalHubController::class, 'snapshot']);
            Route::post('snapshot', [LocalHubController::class, 'storeSnapshot']);
            Route::get('events', [LocalHubController::class, 'events']);
            Route::post('events', [LocalHubController::class, 'publish']);
            Route::get('kitchen/queue', [LocalHubController::class, 'kitchenQueue']);
            Route::patch('kitchen/items/{clientItemId}/done', [LocalHubController::class, 'markItemReady'])
                ->whereUuid('clientItemId');
            Route::post('cloud-sync', [LocalHubController::class, 'cloudSync']);
        });
    });

    // ── Caller-ID devices (branch-scoped device token, no staff login) ─────────
    Route::post('telephony/incoming-call', [IncomingCallController::class, 'store'])
        ->middleware(['telephony.device', 'feature:customers', 'throttle:120,1']);

    // ── Public routes (no auth — QR menus, webhook receivers) ─────────────────
    Route::prefix('qr')->group(function (): void {
        Route::get('{token}/menu', [QRMenuController::class, 'show']);
        Route::post('{token}/orders', [QRMenuController::class, 'placeOrder']);
    });

    Route::get('qr-themes/{theme}/files/{filename}', [QRMenuThemeFileController::class, 'show'])
        ->whereNumber('theme')
        ->where('filename', '[a-z0-9][a-z0-9_-]{0,40}\.css');

    // ── Inbound webhooks ───────────────────────────────────────────────────────
    Route::prefix('webhook')->group(function (): void {
        Route::any('whatsapp', [WhatsAppWebhookController::class, 'handle']);
        Route::post('paymob', [PaymobWebhookController::class, 'handle']);
        Route::post('fawry', [FawryWebhookController::class, 'handle']);
        Route::post('aggregators/talabat', [AggregatorWebhookController::class, 'talabat']);
        Route::post('aggregators/elmenus', [AggregatorWebhookController::class, 'elmenus']);
    });
});
