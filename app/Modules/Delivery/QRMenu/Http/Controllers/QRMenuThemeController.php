<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Http\Controllers;

use App\Modules\Delivery\QRMenu\Http\Resources\QRMenuThemeResource;
use App\Modules\Delivery\QRMenu\Services\QRMenuThemeService;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * @group QR Menu Themes
 */
class QRMenuThemeController extends Controller
{
    public function __construct(private readonly QRMenuThemeService $themes) {}

    /**
     * List active QR menu themes a restaurant can register on.
     */
    public function index(): JsonResponse
    {
        return ApiResponse::success(QRMenuThemeResource::collection($this->themes->listActive()));
    }
}
