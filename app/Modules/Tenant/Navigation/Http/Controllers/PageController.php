<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Navigation\Http\Controllers;

use App\Models\User;
use App\Modules\Tenant\Navigation\PageCatalog;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * @group Navigation
 */
class PageController extends Controller
{
    public function __construct(private readonly PageCatalog $pages) {}

    /**
     * List pages the frontend can show.
     *
     * Each page includes the permission that gates it and whether the
     * current user is allowed to see it.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success($this->pages->forUser($user));
    }
}
