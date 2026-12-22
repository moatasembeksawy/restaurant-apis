<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http\Controllers;

use App\Modules\Auth\Http\Requests\DeviceLoginRequest;
use App\Modules\Auth\Http\Requests\ForgotPasswordRequest;
use App\Modules\Auth\Http\Requests\KitchenDeviceRequest;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Http\Requests\ResetPasswordRequest;
use App\Modules\Auth\Http\Requests\UpdatePasswordRequest;
use App\Modules\Auth\Http\Resources\AuthenticatedUserResource;
use App\Modules\Auth\Http\Resources\AuthTokenResource;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Auth\Services\EmailVerificationService;
use App\Modules\Auth\Services\PasswordResetService;
use App\Shared\Support\Http\Resources\ApiResponse;
use App\Shared\Support\Tenant\TenantResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * @group Authentication
 *
 * All authentication endpoints. No tenant middleware required.
 */
class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly TenantResolver $tenantResolver,
    ) {}

    /**
     * Login (manager / owner)
     *
     * Authenticate with email or phone (`login`) and password. Returns a Sanctum
     * Bearer token scoped to the user's role abilities. The legacy `email` field
     * is still accepted in place of `login`.
     *
     * @unauthenticated
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $tenant = null;

        if ($this->tenantResolver->hostSpecifiesTenant($request)) {
            $tenant = $this->tenantResolver->resolveFromHost($request);

            if (! $tenant) {
                return ApiResponse::error('Tenant not found.', 'TENANT_NOT_FOUND', 404);
            }
        }

        try {
            $result = $this->authService->loginWithPassword(
                login: $request->string('login')->toString(),
                password: $request->string('password')->toString(),
                deviceName: $request->string('device_name', 'web')->toString(),
                tenant: $tenant,
            );

            return ApiResponse::success(new AuthTokenResource($result), 'Login successful.');
        } catch (AuthenticationException) {
            return ApiResponse::error('Invalid credentials.', 'INVALID_CREDENTIALS', 401);
        }
    }

    /**
     * Device login (waiter / cashier)
     *
     * Authenticate with a branch-scoped PIN. Issues a 12-hour token.
     * Requires TenantMiddleware to have resolved the tenant first.
     *
     * @unauthenticated
     */
    public function deviceLogin(DeviceLoginRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->loginWithPin(
                branchId: (int) $request->integer('branch_id'),
                pin: $request->string('pin')->toString(),
                deviceName: $request->string('device_name', 'tablet')->toString(),
            );

            return ApiResponse::success(new AuthTokenResource($result), 'Device login successful.');
        } catch (AuthenticationException) {
            return ApiResponse::error('Invalid PIN or branch.', 'INVALID_PIN', 401);
        }
    }

    /**
     * Kitchen display login
     *
     * Creates a long-lived (1 year) read-only token for a kitchen display device.
     * Token abilities are limited to `kitchen:read` and `orders:read`.
     *
     * @unauthenticated
     */
    public function kitchenLogin(KitchenDeviceRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->loginKitchenDevice(
                branchId: (int) $request->integer('branch_id'),
                deviceSecret: $request->string('device_secret')->toString(),
                deviceName: $request->string('device_name', 'kitchen-display')->toString(),
            );

            return ApiResponse::success(new AuthTokenResource($result), 'Kitchen device registered.');
        } catch (AuthenticationException) {
            return ApiResponse::error('Invalid device secret.', 'INVALID_DEVICE_SECRET', 401);
        }
    }

    /**
     * Get authenticated user
     *
     * Returns the currently authenticated user, their role, and tenant info.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('tenant', 'branch');

        return ApiResponse::success(new AuthenticatedUserResource([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'phone' => $user->phone,
            'phone_verified_at' => $user->phone_verified_at?->toISOString(),
            'role' => $user->role,
            'permissions' => $user->permissionNames(),
            'abilities' => $user->currentAccessToken()->abilities,
            'branch' => $user->branch ? [
                'id' => $user->branch->id,
                'name' => $user->branch->name,
                'name_ar' => $user->branch->name_ar,
                'description' => $user->branch->description,
                'qr_menu_token' => $user->branch->qr_menu_token,
                'qr_menu_url' => $user->branch->qrMenuUrl(),
            ] : null,
            'tenant' => [
                'id' => $user->tenant->id,
                'name' => $user->tenant->name,
                'description' => $user->tenant->description,
                'social_links' => $user->tenant->socialLinks(),
                'logo_url' => $user->tenant->logoUrl(),
                'plan' => $user->tenant->plan,
                'status' => $user->tenant->status,
                'locale' => $user->tenant->locale,
                'qr_menu_token' => $user->branch?->qr_menu_token,
                'qr_menu_url' => $user->branch?->qrMenuUrl(),
            ],
        ]));
    }

    /**
     * Logout
     *
     * Revokes the current Bearer token. All other tokens remain valid.
     */
    public function logout(Request $request): JsonResponse
    {
        $this->authService->revokeCurrentToken($request->user());

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    public function forgotPassword(ForgotPasswordRequest $request, PasswordResetService $passwordReset): JsonResponse
    {
        $passwordReset->sendResetLink($request->string('email')->toString());

        return ApiResponse::success(
            null,
            'If that email exists, a password reset link has been sent.',
        );
    }

    public function resetPassword(ResetPasswordRequest $request, PasswordResetService $passwordReset): JsonResponse
    {
        try {
            $passwordReset->resetPassword(
                email: $request->string('email')->toString(),
                token: $request->string('token')->toString(),
                password: $request->string('password')->toString(),
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'PASSWORD_RESET_FAILED', 422);
        }

        return ApiResponse::success(null, 'Password has been reset.');
    }

    /**
     * Update password
     *
     * Change the authenticated user's password. Requires the current password.
     * Other sessions are revoked; the current token stays valid.
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        try {
            $this->authService->updatePassword(
                user: $request->user(),
                currentPassword: $request->string('current_password')->toString(),
                password: $request->string('password')->toString(),
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_CURRENT_PASSWORD', 422);
        }

        return ApiResponse::success(null, 'Password updated.');
    }

    public function verifyEmail(Request $request, EmailVerificationService $verification): JsonResponse
    {
        try {
            $user = $verification->verify($request);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'EMAIL_VERIFICATION_FAILED', 422);
        }

        return ApiResponse::success([
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
        ], 'Email verified.');
    }

    public function sendVerificationNotification(Request $request, EmailVerificationService $verification): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return ApiResponse::success(null, 'Email already verified.');
        }

        $verification->sendVerificationLink($user);

        return ApiResponse::success(null, 'Verification link sent.');
    }
}
