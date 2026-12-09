<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Http\Controllers;

use App\Models\User;
use App\Modules\POS\Menu\Http\Requests\UpdateBranchCategoryMenuRequest;
use App\Modules\POS\Menu\Http\Requests\UpdateBranchItemMenuRequest;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Services\BranchMenuService;
use App\Modules\Tenant\Models\Branch;
use App\Shared\Support\Authorization\BranchAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Branch Menu
 */
class MenuBranchController extends Controller
{
    public function __construct(private readonly BranchMenuService $menus) {}

    public function show(Request $request, Branch $branch): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        BranchAccess::assertCanAccess($user, $branch->id);

        return ApiResponse::success($this->menus->show($branch));
    }

    public function updateCategory(
        UpdateBranchCategoryMenuRequest $request,
        Branch $branch,
        MenuCategory $category,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        BranchAccess::assertCanAccess($user, $branch->id);

        try {
            $this->menus->setCategoryVisibility($branch, $category, $request->boolean('is_visible'));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'BRANCH_MENU_VALIDATION_FAILED', 422);
        }

        return ApiResponse::success($this->menus->show($branch), 'Branch menu updated.');
    }

    public function updateItem(
        UpdateBranchItemMenuRequest $request,
        Branch $branch,
        MenuItem $item,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        BranchAccess::assertCanAccess($user, $branch->id);

        try {
            $price = $request->exists('price') && $request->input('price') !== null
                ? (float) $request->input('price')
                : null;
            $this->menus->setItem($branch, $item, $request->boolean('is_available'), $price);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'BRANCH_MENU_VALIDATION_FAILED', 422);
        }

        return ApiResponse::success($this->menus->show($branch), 'Branch menu updated.');
    }
}
