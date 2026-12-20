<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Http\Controllers;

use App\Models\User;
use App\Modules\POS\Menu\Http\Requests\IndexMenuCategoryRequest;
use App\Modules\POS\Menu\Http\Requests\StoreMenuCategoryRequest;
use App\Modules\POS\Menu\Http\Requests\UpdateMenuCategoryRequest;
use App\Modules\POS\Menu\Http\Requests\UploadMenuCategoryPhotoRequest;
use App\Modules\POS\Menu\Http\Resources\MenuCategoryResource;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Services\BranchMenuService;
use App\Modules\Tenant\Models\Branch;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * @group Menu Categories
 */
class MenuCategoryController extends Controller
{
    public function __construct(private readonly BranchMenuService $branchMenus) {}

    public function index(IndexMenuCategoryRequest $request): JsonResponse
    {
        $includeHidden = $request->boolean('include_hidden');

        if ($includeHidden) {
            $this->assertCanIncludeHidden($request->user());
        }

        $categories = MenuCategory::query()
            ->with('availableItems', 'media')
            ->when(! $includeHidden, fn ($query) => $query->where('is_visible', true))
            ->orderBy('sort_order')
            ->get();

        $branchId = $request->validated('branch_id');

        if ($branchId !== null) {
            Branch::query()->findOrFail($branchId);
            $state = $this->branchMenus->forBranch((int) $branchId);
            $categories = $categories
                ->filter(fn (MenuCategory $category): bool => $includeHidden || $state->categoryVisible($category))
                ->each(function (MenuCategory $category) use ($state, $includeHidden): void {
                    $items = $category->availableItems
                        ->filter(fn (MenuItem $item): bool => $includeHidden || $state->itemAvailable($item))
                        ->each(fn (MenuItem $item) => $state->applyPrice($item))
                        ->values();
                    $category->setRelation('availableItems', $items);
                })
                ->values();
        }

        return ApiResponse::success(MenuCategoryResource::collection($categories));
    }

    public function store(StoreMenuCategoryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $category = MenuCategory::create($validated);

        return ApiResponse::created(new MenuCategoryResource($category), 'Category created.');
    }

    public function show(MenuCategory $category): JsonResponse
    {
        return ApiResponse::success(new MenuCategoryResource($category->load('items', 'media')));
    }

    public function update(UpdateMenuCategoryRequest $request, MenuCategory $category): JsonResponse
    {
        $validated = $request->validated();

        $category->update($validated);

        return ApiResponse::success(new MenuCategoryResource($category->fresh()->load('media')), 'Category updated.');
    }

    public function uploadPhoto(UploadMenuCategoryPhotoRequest $request, MenuCategory $category): JsonResponse
    {
        $category->clearMediaCollection('photo');
        $media = $category->addMediaFromRequest('photo')->toMediaCollection('photo');
        $category->update(['photo_url' => $media->getUrl()]);

        return ApiResponse::success(new MenuCategoryResource($category->fresh()->load('media')), 'Photo uploaded.');
    }

    public function deletePhoto(MenuCategory $category): JsonResponse
    {
        $category->clearMediaCollection('photo');
        $category->update(['photo_url' => null]);

        return ApiResponse::success(new MenuCategoryResource($category->fresh()), 'Photo removed.');
    }

    public function destroy(MenuCategory $category): Response
    {
        $category->delete();

        return ApiResponse::noContent();
    }

    private function assertCanIncludeHidden(?User $user): void
    {
        if ($user?->can('menu.update') === true) {
            return;
        }

        throw new HttpResponseException(
            ApiResponse::error('You do not have permission to list hidden menu categories.', 'FORBIDDEN', 403),
        );
    }
}
