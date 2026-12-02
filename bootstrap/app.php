<?php

declare(strict_types=1);

use App\Modules\Tenant\Subscription\Exceptions\PlanLimitExceededException;
use App\Shared\Support\Authorization\BranchAccessDeniedException;
use App\Shared\Support\Authorization\InventoryAccessDeniedException;
use App\Shared\Support\Http\Middleware\AuthenticatePosHub;
use App\Shared\Support\Http\Middleware\EnsureBranchAccess;
use App\Shared\Support\Http\Middleware\EnsureEmailVerified;
use App\Shared\Support\Http\Middleware\EnsurePermission;
use App\Shared\Support\Http\Middleware\EnsurePlanFeature;
use App\Shared\Support\Http\Middleware\EnsurePlatformAdmin;
use App\Shared\Support\Http\Middleware\EnsurePosHubEnabled;
use App\Shared\Support\Http\Middleware\ResolveLocale;
use App\Shared\Support\Http\Middleware\TenantMiddleware;
use App\Shared\Support\Http\Middleware\TenantRateLimitMiddleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(ResolveLocale::class);

        $middleware->alias([
            'tenant' => TenantMiddleware::class,
            'feature' => EnsurePlanFeature::class,
            'tenant.rate_limit' => TenantRateLimitMiddleware::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'verified.email' => EnsureEmailVerified::class,
            'permission' => EnsurePermission::class,
            'branch.access' => EnsureBranchAccess::class,
            'hub.enabled' => EnsurePosHubEnabled::class,
            'hub.token' => AuthenticatePosHub::class,
        ]);

        $middleware->appendToPriorityList(SubstituteBindings::class, EnsureBranchAccess::class);

        $middleware->redirectGuestsTo(null);

        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always return JSON for API routes
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*'),
        );

        // 402 — Plan limit exceeded
        $exceptions->render(function (PlanLimitExceededException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => [[
                    'message' => __($e->getMessage()),
                    'code' => 'PLAN_LIMIT_EXCEEDED',
                    'resource' => $e->resource,
                    'limit' => $e->limit,
                    'upgrade_url' => url('/api/v1/subscription/upgrade'),
                ]],
            ], 402);
        });

        // 403 — Staff tried to use a branch they are not assigned to
        $exceptions->render(function (BranchAccessDeniedException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => [['message' => __($e->getMessage()), 'code' => 'BRANCH_ACCESS_DENIED']],
            ], 403);
        });

        // 403 — Staff tried to use an inventory they are not assigned to
        $exceptions->render(function (InventoryAccessDeniedException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => [['message' => __($e->getMessage()), 'code' => 'INVENTORY_ACCESS_DENIED']],
            ], 403);
        });

        // 401 — Authentication failed
        $exceptions->render(function (AuthenticationException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => [['message' => __('Unauthenticated.'), 'code' => 'UNAUTHENTICATED']],
            ], 401);
        });

        // 429 — Rate limit exceeded
        $exceptions->render(function (ThrottleRequestsException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => [['message' => __('Too many attempts. Please try again later.'), 'code' => 'TOO_MANY_ATTEMPTS']],
            ], 429, $e->getHeaders());
        });

        // 422 — Validation errors in consistent format
        $exceptions->render(function (ValidationException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => collect($e->errors())
                    ->map(fn ($messages, $field) => [
                        'message' => $messages[0],
                        'code' => 'VALIDATION_ERROR',
                        'field' => $field,
                    ])
                    ->values()
                    ->all(),
            ], 422);
        });

        // 404 — Model not found
        $exceptions->render(function (NotFoundHttpException $e, Request $request): mixed {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'errors' => [['message' => __('Resource not found.'), 'code' => 'NOT_FOUND']],
            ], 404);
        });
    })->create();
