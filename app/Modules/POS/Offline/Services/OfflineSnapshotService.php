<?php

declare(strict_types=1);

namespace App\Modules\POS\Offline\Services;

use App\Models\User;
use App\Modules\POS\Menu\Models\MenuBranchCategoryOverride;
use App\Modules\POS\Menu\Models\MenuBranchItemOverride;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Models\MenuItemPart;
use App\Modules\POS\Menu\Models\MenuItemPartOption;
use App\Modules\POS\Menu\Models\MenuItemSize;
use App\Modules\POS\Menu\Services\BranchMenuService;
use App\Modules\POS\Menu\Services\BranchMenuState;
use App\Modules\POS\Offers\Models\Offer;
use App\Modules\POS\Offline\Models\OfflineHub;
use App\Modules\POS\Offline\Support\OfflineOperations;
use App\Modules\POS\Orders\Http\Resources\OrderResource;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Packages\Models\MenuPackage;
use App\Modules\POS\Print\Models\KitchenStation;
use App\Modules\POS\Print\Models\Printer;
use App\Modules\POS\Print\Models\PrintRoute;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\BusinessDays\Http\Resources\BusinessDayResource;
use App\Modules\Tenant\BusinessDays\Services\BusinessDayService;
use App\Modules\Tenant\Districts\Models\District;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Staff\Models\StaffShift;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class OfflineSnapshotService
{
    public function __construct(
        private readonly BusinessDayService $businessDays,
        private readonly BranchMenuService $branchMenus,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function bootstrap(Request $request, User $user, Tenant $tenant, int $branchId): array
    {
        $generatedAt = now()->toISOString();

        return array_merge(
            $this->catalog($tenant, $branchId),
            [
                'schema_version' => OfflineOperations::SCHEMA_VERSION,
                'generated_at' => $generatedAt,
                'cursor' => $generatedAt,
                'supported_operations' => OfflineOperations::ALL,
                'branch' => $this->branchPayload(Branch::query()->findOrFail($branchId), $tenant),
                'open_orders' => OrderResource::collection(
                    $this->ordersQuery($branchId)
                        ->whereIn('status', ['pending', 'active', 'cooking', 'ready'])
                        ->get(),
                )->resolve($request),
                'current_shift' => $this->currentShift($user),
                'business_day' => $this->businessDay($request, $branchId),
                'lan_hub' => $this->lanHub($branchId),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function changes(
        Request $request,
        Tenant $tenant,
        int $branchId,
        CarbonInterface $since,
    ): array {
        $generatedAt = now()->toISOString();

        return array_merge(
            $this->catalog($tenant, $branchId, $since),
            [
                'schema_version' => OfflineOperations::SCHEMA_VERSION,
                'generated_at' => $generatedAt,
                'cursor' => $generatedAt,
                'since' => $since->toISOString(),
                'supported_operations' => OfflineOperations::ALL,
                'orders' => OrderResource::collection(
                    $this->changedSince($this->ordersQuery($branchId), $since)->get(),
                )->resolve($request),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function catalog(Tenant $tenant, int $branchId, ?CarbonInterface $since = null): array
    {
        $state = $this->branchMenus->forBranch($branchId);
        $changedCategoryIds = $since === null ? [] : $this->changedOverrideIds(
            MenuBranchCategoryOverride::class,
            'menu_category_id',
            $branchId,
            $since,
        );
        $changedItemIds = $since === null ? [] : $this->changedOverrideIds(
            MenuBranchItemOverride::class,
            'menu_item_id',
            $branchId,
            $since,
        );

        $categories = MenuCategory::query()
            ->when($since !== null, function (Builder $query) use ($since, $changedCategoryIds): void {
                $query->where(function (Builder $inner) use ($since, $changedCategoryIds): void {
                    $this->changedSince($inner, $since);
                    if ($changedCategoryIds !== []) {
                        $inner->orWhereIn('id', $changedCategoryIds);
                    }
                });
            })
            ->orderBy('sort_order')
            ->get();

        $categoryIds = MenuCategory::query()->pluck('id');

        return [
            'categories' => $categories->map(fn (MenuCategory $category): array => [
                'id' => $category->id,
                'name_ar' => $category->name_ar,
                'name_en' => $category->name_en,
                'description_ar' => $category->description_ar,
                'photo_url' => $category->photoUrl(),
                'sort_order' => $category->sort_order,
                'is_visible' => $state->categoryVisible($category),
                'updated_at' => $category->updated_at?->toISOString(),
            ])->values(),
            'menu_items' => MenuItem::query()
                ->with([
                    'category',
                    'sizes',
                    'parts.options.menuItem',
                    'parts.options.ingredient',
                    'parts.defaultMenuItem',
                    'parts.ingredient',
                ])
                ->whereIn('category_id', $categoryIds)
                ->when($since !== null, function (Builder $query) use ($since, $changedItemIds, $changedCategoryIds): void {
                    $query->where(function (Builder $inner) use ($since, $changedItemIds, $changedCategoryIds): void {
                        $this->changedSince($inner, $since);
                        if ($changedItemIds !== []) {
                            $inner->orWhereIn('id', $changedItemIds);
                        }
                        if ($changedCategoryIds !== []) {
                            $inner->orWhereIn('category_id', $changedCategoryIds);
                        }
                    });
                })
                ->orderBy('sort_order')
                ->get()
                ->map(function (MenuItem $item) use ($state): array {
                    $available = $state->itemAvailable($item);

                    return [
                        'id' => $item->id,
                        'category_id' => $item->category_id,
                        'name_ar' => $item->name_ar,
                        'name_en' => $item->name_en,
                        'description_ar' => $item->description_ar,
                        'price' => (float) $state->price($item),
                        'photo_url' => $item->photoUrl(),
                        'is_available' => $available,
                        'is_sellable' => $available && $item->isSellable(),
                        'preparation_time' => $item->preparation_time,
                        'sort_order' => $item->sort_order,
                        'updated_at' => $item->updated_at?->toISOString(),
                        'sizes' => $item->sizes->map(fn (MenuItemSize $size): array => [
                            'id' => $size->id,
                            'name_ar' => $size->name_ar,
                            'name_en' => $size->name_en,
                            'price' => (float) $state->sizePrice($item, $size),
                            'is_default' => $size->is_default,
                            'is_available' => $size->is_available,
                            'sort_order' => $size->sort_order,
                        ])->values()->all(),
                        'parts' => $this->serializeParts($item),
                    ];
                })
                ->values(),
            'packages' => $tenant->hasFeature('menu_packages')
                ? $this->packages($categoryIds, $since, $state, $changedCategoryIds)
                : [],
            'offers' => $tenant->hasFeature('offers') ? $this->offers($since) : [],
            'tables' => FloorTable::query()
                ->where('branch_id', $branchId)
                ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
                ->orderBy('section')
                ->orderBy('name')
                ->get([
                    'id',
                    'branch_id',
                    'name',
                    'section',
                    'capacity',
                    'status',
                    'position_x',
                    'position_y',
                    'is_active',
                    'updated_at',
                ]),
            'districts' => District::query()
                ->where('branch_id', $branchId)
                ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
                ->orderBy('sort_order')
                ->get(['id', 'branch_id', 'name', 'delivery_fee', 'is_active', 'sort_order', 'updated_at']),
            'staff' => User::query()
                ->where(function ($query) use ($branchId): void {
                    $query->where('branch_id', $branchId)
                        ->orWhereIn('role', ['owner', 'manager']);
                })
                ->where('is_active', true)
                ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'branch_id', 'is_active', 'updated_at']),
            'printing' => $this->printing($branchId, $since),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function branchPayload(Branch $branch, Tenant $tenant): array
    {
        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'name_ar' => $branch->name_ar,
            'timezone' => $branch->timezone,
            'printing_mode' => $branch->printing_mode,
            'tax_rate' => (float) ($branch->tax_rate ?? $tenant->tax_rate ?? 0),
            'tax_rate_applies_to' => $branch->tax_rate_applies_to ?? $tenant->tax_rate_applies_to ?? [],
            'service_charge_rate' => (float) ($branch->service_charge_rate ?? $tenant->service_charge_rate ?? 0),
            'service_charge_applies_to' => $branch->service_charge_applies_to ?? $tenant->service_charge_applies_to ?? [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeParts(MenuItem $item): array
    {
        return $item->parts->map(function (MenuItemPart $part): array {
            $defaultItem = $part->defaultMenuItem;
            $ingredient = $part->ingredient;

            $nameAr = $part->name_ar;
            if ($nameAr === null && $defaultItem !== null) {
                $nameAr = $defaultItem->name_ar;
            }
            if ($nameAr === null && $ingredient !== null) {
                $nameAr = $ingredient->name_ar;
            }

            $nameEn = $part->name_en;
            if ($nameEn === null && $defaultItem !== null) {
                $nameEn = $defaultItem->name_en;
            }
            if ($nameEn === null && $ingredient !== null) {
                $nameEn = $ingredient->name_en;
            }

            return [
                'id' => $part->id,
                'type' => $part->type,
                'name_ar' => $nameAr,
                'name_en' => $nameEn,
                'default_menu_item_id' => $part->default_menu_item_id,
                'ingredient_id' => $part->ingredient_id,
                'quantity' => (int) $part->quantity,
                'included_quantity' => $part->included_quantity !== null ? (float) $part->included_quantity : null,
                'unit' => $part->unit,
                'price_per_unit' => $part->price_per_unit !== null ? (float) $part->price_per_unit : null,
                'min_select' => (int) $part->min_select,
                'max_select' => (int) $part->max_select,
                'sort_order' => (int) $part->sort_order,
                'default_menu_item' => $defaultItem ? [
                    'id' => $defaultItem->id,
                    'name_ar' => $defaultItem->name_ar,
                    'name_en' => $defaultItem->name_en,
                    'price' => (float) $defaultItem->price,
                    'is_available' => $defaultItem->is_available,
                ] : null,
                'ingredient' => $ingredient ? [
                    'id' => $ingredient->id,
                    'name_ar' => $ingredient->name_ar,
                    'name_en' => $ingredient->name_en,
                    'unit' => $ingredient->unit,
                    'is_active' => $ingredient->is_active,
                ] : null,
                'options' => $part->options->map(function (MenuItemPartOption $option): array {
                    $menuItem = $option->menuItem;
                    $ingredient = $option->ingredient;

                    $optionNameAr = $menuItem !== null ? $menuItem->name_ar : null;
                    if ($optionNameAr === null && $ingredient !== null) {
                        $optionNameAr = $ingredient->name_ar;
                    }

                    $optionNameEn = $menuItem !== null ? $menuItem->name_en : null;
                    if ($optionNameEn === null && $ingredient !== null) {
                        $optionNameEn = $ingredient->name_en;
                    }

                    return [
                        'id' => $option->id,
                        'menu_item_id' => $option->menu_item_id,
                        'ingredient_id' => $option->ingredient_id,
                        'name_ar' => $optionNameAr,
                        'name_en' => $optionNameEn,
                        'extra_price' => (float) $option->extra_price,
                        'price_per_unit' => $option->price_per_unit !== null ? (float) $option->price_per_unit : null,
                        'is_available' => $option->is_available,
                        'is_sellable' => $option->isSellable(),
                    ];
                })->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, int|string>  $categoryIds
     * @param  list<int>  $changedCategoryIds
     * @return list<array<string, mixed>>
     */
    private function packages(Collection $categoryIds, ?CarbonInterface $since, BranchMenuState $state, array $changedCategoryIds): array
    {
        return MenuPackage::query()
            ->with(['category', 'slots.options', 'slots.menuItem'])
            ->whereIn('category_id', $categoryIds)
            ->when($since !== null, function (Builder $query) use ($since, $changedCategoryIds): void {
                $query->where(function (Builder $inner) use ($since, $changedCategoryIds): void {
                    $this->changedSince($inner, $since);
                    if ($changedCategoryIds !== []) {
                        $inner->orWhereIn('category_id', $changedCategoryIds);
                    }
                });
            })
            ->orderBy('sort_order')
            ->get()
            ->map(fn (MenuPackage $package): array => [
                'id' => $package->id,
                'category_id' => $package->category_id,
                'name_ar' => $package->name_ar,
                'name_en' => $package->name_en,
                'description_ar' => $package->description_ar,
                'price' => (float) $package->price,
                'photo_url' => $package->photoUrl(),
                'is_available' => $package->is_available
                    && ($package->category === null || $state->categoryVisible($package->category)),
                'preparation_time' => $package->preparation_time,
                'sort_order' => $package->sort_order,
                'updated_at' => $package->updated_at?->toISOString(),
                'slots' => $package->slots->map(fn ($slot): array => [
                    'id' => $slot->id,
                    'type' => $slot->type,
                    'menu_item_id' => $slot->menu_item_id,
                    'menu_item_size_id' => $slot->menu_item_size_id,
                    'quantity' => $slot->quantity,
                    'name_ar' => $slot->name_ar,
                    'name_en' => $slot->name_en,
                    'min_select' => $slot->min_select,
                    'max_select' => $slot->max_select,
                    'sort_order' => $slot->sort_order,
                    'options' => $slot->options->map(fn ($option): array => [
                        'id' => $option->id,
                        'menu_item_id' => $option->menu_item_id,
                        'menu_item_size_id' => $option->menu_item_size_id,
                        'extra_price' => (float) $option->extra_price,
                        'is_available' => $option->is_available,
                    ])->values()->all(),
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function offers(?CarbonInterface $since): array
    {
        return Offer::query()
            ->where('is_active', true)
            ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
            ->orderBy('name_ar')
            ->get()
            ->map(fn (Offer $offer): array => $offer->toArray())
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function printing(int $branchId, ?CarbonInterface $since): array
    {
        return [
            'printers' => Printer::query()
                ->where('branch_id', $branchId)
                ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
                ->orderBy('name')
                ->get(),
            'stations' => KitchenStation::query()
                ->where('branch_id', $branchId)
                ->with('printers:id')
                ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
                ->orderBy('name')
                ->get()
                ->map(fn (KitchenStation $station): array => [
                    'id' => $station->id,
                    'name' => $station->name,
                    'is_active' => $station->is_active,
                    'printer_ids' => $station->printers->pluck('id')->all(),
                    'updated_at' => $station->updated_at?->toISOString(),
                ])
                ->values(),
            'routes' => PrintRoute::query()
                ->where('branch_id', $branchId)
                ->when($since !== null, fn (Builder $query): Builder => $this->changedSince($query, $since))
                ->get([
                    'id',
                    'menu_category_id',
                    'menu_item_id',
                    'printer_id',
                    'kitchen_station_id',
                    'updated_at',
                ]),
        ];
    }

    /** @return array<string, mixed> */
    private function lanHub(int $branchId): array
    {
        $hub = OfflineHub::query()->where('branch_id', $branchId)->first();
        $port = (int) config('pos-hub.port');
        $host = (string) config('pos-hub.discovery_host');

        return [
            'hub_id' => $hub?->id,
            'port' => $port,
            'discovery_host' => $host,
            'urls' => array_values(array_unique(array_filter([
                $hub?->lan_url,
                "http://{$host}:{$port}",
                "http://127.0.0.1:{$port}",
            ]))),
            'health_path' => '/api/v1/hub/health',
            'events_path' => '/api/v1/hub/events',
            'kitchen_queue_path' => '/api/v1/hub/kitchen/queue',
            'last_seen_at' => $hub?->last_seen_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function currentShift(User $user): ?array
    {
        $shift = StaffShift::query()
            ->where('user_id', $user->id)
            ->whereNull('clock_out')
            ->first();

        if (! $shift instanceof StaffShift) {
            return null;
        }

        return [
            'id' => $shift->id,
            'number' => (int) $shift->number,
            'branch_id' => $shift->branch_id,
            'business_day_id' => $shift->business_day_id,
            'clock_in' => $shift->clock_in,
            'opening_float' => $shift->opening_float,
        ];
    }

    /** @return array<string, mixed>|null */
    private function businessDay(Request $request, int $branchId): ?array
    {
        $day = $this->businessDays->current($branchId);

        return $day !== null ? (new BusinessDayResource($day))->resolve($request) : null;
    }

    /**
     * @param  class-string<MenuBranchCategoryOverride|MenuBranchItemOverride>  $model
     * @return list<int>
     */
    private function changedOverrideIds(string $model, string $column, int $branchId, CarbonInterface $since): array
    {
        return $model::query()
            ->where('branch_id', $branchId)
            ->where('updated_at', '>=', $since->utc()->format('Y-m-d H:i:s'))
            ->pluck($column)
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function changedSince(Builder $query, CarbonInterface $since, string $column = 'updated_at'): Builder
    {
        return $query->where($column, '>=', $since->utc()->format('Y-m-d H:i:s'));
    }

    private function ordersQuery(int $branchId): Builder
    {
        return Order::query()
            ->where('branch_id', $branchId)
            ->with(['items.children', 'payment.splits', 'adjustments'])
            ->orderBy('created_at');
    }
}
