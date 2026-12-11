<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Delivery\QRMenu\Http\Resources\QRMenuThemeResource;
use App\Modules\Delivery\QRMenu\Models\QRMenuTheme;
use App\Modules\Delivery\QRMenu\Models\QRMenuThemeFile;
use App\Modules\Delivery\QRMenu\Services\QRMenuThemeService;
use App\Modules\Platform\Http\Requests\StoreAdminQRMenuThemeRequest;
use App\Modules\Platform\Http\Requests\UpdateAdminQRMenuThemeRequest;
use App\Modules\Platform\Http\Requests\UploadQRMenuThemeFilesRequest;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Platform Admin — QR Menu Themes
 */
class AdminQRMenuThemeController extends Controller
{
    public function __construct(private readonly QRMenuThemeService $themes) {}

    /**
     * List QR menu themes and their CSS files.
     */
    public function index(): JsonResponse
    {
        return ApiResponse::success(QRMenuThemeResource::collection($this->themes->listForAdmin()));
    }

    /**
     * Create a QR menu theme with one or more CSS files.
     */
    public function store(StoreAdminQRMenuThemeRequest $request): JsonResponse
    {
        $theme = $this->themes->create(
            $request->safe()->except('files'),
            $this->uploadedFiles($request),
        );

        return ApiResponse::created(
            new QRMenuThemeResource($this->themes->presentAdmin($theme)),
            'Theme created.',
        );
    }

    /**
     * Show one QR menu theme, including its CSS file URLs.
     */
    public function show(QRMenuTheme $theme): JsonResponse
    {
        $theme->load('files')->loadCount('tenants');

        return ApiResponse::success(new QRMenuThemeResource($this->themes->presentAdmin($theme)));
    }

    /**
     * Update a theme name, slug, description, or active flag.
     */
    public function update(UpdateAdminQRMenuThemeRequest $request, QRMenuTheme $theme): JsonResponse
    {
        $theme = $this->themes->update($theme, $request->validated());

        return ApiResponse::success(new QRMenuThemeResource($this->themes->presentAdmin($theme)), 'Theme updated.');
    }

    /**
     * Delete a theme. Restaurants registered on it are unregistered.
     */
    public function destroy(QRMenuTheme $theme): JsonResponse
    {
        $this->themes->delete($theme);

        return ApiResponse::success(null, 'Theme deleted.');
    }

    /**
     * Add or replace CSS files on a theme. A matching filename replaces that file.
     */
    public function storeFiles(UploadQRMenuThemeFilesRequest $request, QRMenuTheme $theme): JsonResponse
    {
        $theme = $this->themes->addFiles($theme, $this->uploadedFiles($request));

        return ApiResponse::success(new QRMenuThemeResource($this->themes->presentAdmin($theme)), 'CSS files saved.');
    }

    /**
     * Remove one CSS file. A theme must keep at least one file.
     */
    public function destroyFile(QRMenuTheme $theme, QRMenuThemeFile $file): JsonResponse
    {
        if ($file->qr_menu_theme_id !== $theme->id) {
            return ApiResponse::error('Resource not found.', 'NOT_FOUND', 404);
        }

        try {
            $theme = $this->themes->deleteFile($theme, $file);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'THEME_FILE_DELETE_FAILED', 422);
        }

        return ApiResponse::success(new QRMenuThemeResource($this->themes->presentAdmin($theme)), 'CSS file removed.');
    }

    /** @return list<UploadedFile> */
    private function uploadedFiles(Request $request): array
    {
        $files = $request->file('files', []);

        if ($files instanceof UploadedFile) {
            return [$files];
        }

        return is_array($files) ? array_values($files) : [];
    }
}
