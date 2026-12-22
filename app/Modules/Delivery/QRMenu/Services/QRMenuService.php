<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Services;

use App\Modules\Delivery\Customers\Services\CustomerService;
use App\Modules\Delivery\QRMenu\QRMenuContext;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Models\MenuItemPart;
use App\Modules\POS\Menu\Models\MenuItemSize;
use App\Modules\POS\Menu\Services\BranchMenuService;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Services\OrderPlacementService;
use App\Modules\POS\Orders\Support\OrderFulfillment;
use App\Modules\POS\Packages\Models\MenuPackage;
use App\Modules\POS\Packages\Models\MenuPackageSlot;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use App\Shared\Support\Scopes\TenantScope;
use InvalidArgumentException;
use RuntimeException;

class QRMenuService
{
    public function __construct(
        private readonly OrderPlacementService $orders,
        private readonly CustomerService $customers,
        private readonly BranchMenuService $branchMenus,
        private readonly QRMenuThemeService $themes,
    ) {}

    /**
     * Resolve a public QR token — table token (dine-in) or branch menu token (shareable).
     */
    public function resolve(string $token): QRMenuContext
    {
        $table = FloorTable::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('qr_token', $token)
            ->where('is_active', true)
            ->with(['branch', 'tenant'])
            ->first();

        if ($table) {
            $this->bindTenant($table->tenant);

            return new QRMenuContext($table->tenant, $table->branch, $table);
        }

        $branch = Branch::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('qr_menu_token', $token)
            ->where('is_active', true)
            ->with('tenant')
            ->first();

        if ($branch) {
            $this->bindTenant($branch->tenant);

            return new QRMenuContext($branch->tenant, $branch);
        }

        throw new InvalidArgumentException('Invalid or expired QR code.');
    }

    /** @deprecated Use resolve() — kept for backward compatibility in callers */
    public function resolveTable(string $token): FloorTable
    {
        $context = $this->resolve($token);

        if (! $context->table) {
            throw new InvalidArgumentException('This QR link is a branch menu, not a table code.');
        }

        return $context->table;
    }

    /** @return array<string, mixed> */
    public function menuFor(QRMenuContext $context): array
    {
        $tenant = $context->tenant;
        $branch = $context->branch;

        $state = $this->branchMenus->forBranch($branch->id);

        $categories = MenuCategory::query()
            ->where('is_visible', true)
            ->orderBy('sort_order')
            ->with([
                'media',
                'availableItems' => fn ($q) => $q->orderBy('sort_order')->with([
                    'sizes',
                    'parts.options.menuItem',
                    'parts.options.ingredient',
                    'parts.defaultMenuItem',
                    'parts.ingredient',
                ]),
                ...array_map(fn (string $relation): string => "availablePackages.{$relation}", MenuPackage::SLOT_RELATIONS),
            ])
            ->get()
            ->filter(fn (MenuCategory $cat): bool => $state->categoryVisible($cat))
            ->map(function (MenuCategory $cat) use ($tenant, $state): array {
                $packages = [];
                if ($tenant->hasFeature('menu_packages')) {
                    $packages = $cat->availablePackages
                        ->filter(fn (MenuPackage $package): bool => $package->isSellable())
                        ->map(fn (MenuPackage $package): array => $this->serializePackage($package))
                        ->values()
                        ->all();
                }

                return [
                    'id' => $cat->id,
                    'name_ar' => $cat->name_ar,
                    'name_en' => $cat->name_en,
                    'photo_url' => $cat->photoUrl(),
                    'items' => $cat->availableItems
                        ->filter(fn (MenuItem $item): bool => $state->itemAvailable($item))
                        ->map(fn (MenuItem $item): array => [
                            'id' => $item->id,
                            'name_ar' => $item->name_ar,
                            'name_en' => $item->name_en,
                            'description_ar' => $item->description_ar,
                            'price' => $state->price($item),
                            'photo_url' => $item->photo_url,
                            'preparation_time' => $item->preparation_time,
                            'sizes' => $item->sizes
                                ->filter(fn (MenuItemSize $size): bool => $size->is_available)
                                ->map(fn (MenuItemSize $size): array => [
                                    'id' => $size->id,
                                    'name_ar' => $size->name_ar,
                                    'name_en' => $size->name_en,
                                    'price' => $state->sizePrice($item, $size),
                                    'is_default' => $size->is_default,
                                ])->values()->all(),
                            'parts' => $this->serializeParts($item),
                        ])->values()->all(),
                    'packages' => $packages,
                ];
            })
            ->filter(fn (array $cat) => count($cat['items']) > 0 || count($cat['packages']) > 0)
            ->values()
            ->all();

        $table = $context->table;
        $tenant->loadMissing('qrMenuTheme.files');

        return [
            'source' => $table ? 'table' : 'branch',
            'menu_url' => $this->publicMenuUrl($table?->qr_token ?? $branch->qr_menu_token, $table !== null),
            'theme' => $this->themes->forPublicMenu($tenant->qrMenuTheme),
            'restaurant' => [
                'name' => $tenant->name,
                'description' => $tenant->description,
                'locale' => $tenant->locale,
                'logo_url' => $tenant->logoUrl(),
                'social_links' => $tenant->socialLinks(),
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'name_ar' => $branch->name_ar,
                'description' => $branch->description,
                'address' => $branch->address,
                'phone' => $branch->phone,
                'secondary_phone' => $branch->secondary_phone,
                'complaints_phone' => $branch->complaints_phone,
            ],
            'table' => $table ? [
                'id' => $table->id,
                'name' => $table->name,
                'section' => $table->section,
            ] : null,
            'categories' => $categories,
        ];
    }

    /** @return array<string, mixed> */
    public function menuForTable(FloorTable $table): array
    {
        app()->instance('tenant', $table->tenant);

        if (! $table->tenant->hasFeature('qr_menu')) {
            throw new RuntimeException('QR menu is not enabled for this restaurant.');
        }

        return $this->menuFor(new QRMenuContext($table->tenant, $table->branch, $table));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public function placeOrder(
        QRMenuContext $context,
        array $items,
        ?string $customerName = null,
        ?string $customerPhone = null,
        ?string $notes = null,
        ?string $tableLabel = null,
        ?string $fulfillmentType = null,
        ?string $deliveryAddress = null,
        ?string $couponCode = null,
        ?float $deliveryFee = null,
        bool $deliveryFeeProvided = false,
        ?int $districtId = null,
    ): Order {
        $table = $context->table;

        if ($table && $table->status === 'unavailable') {
            throw new InvalidArgumentException('This table is currently unavailable.');
        }

        if ($table) {
            $fulfillmentType = OrderFulfillment::DINE_IN;
        } elseif ($fulfillmentType === null) {
            $fulfillmentType = OrderFulfillment::TAKEAWAY;
        }

        $customerId = null;
        if ($customerPhone) {
            $customer = $this->customers->findOrCreate(
                phone: $customerPhone,
                name: $customerName,
                address: $fulfillmentType === OrderFulfillment::DELIVERY ? $deliveryAddress : null,
            );
            $customerId = $customer->id;
        }

        $orderNotes = $notes;

        if ($tableLabel && ! $table) {
            $label = trim($tableLabel);
            $orderNotes = $orderNotes
                ? "Table: {$label}\n{$orderNotes}"
                : "Table: {$label}";
        }

        return $this->orders->place(
            branchId: $context->branch->id,
            channel: 'qr',
            items: $items,
            floorTableId: $table?->id,
            customerId: $customerId,
            notes: $orderNotes,
            deliveryAddress: $deliveryAddress,
            fulfillmentType: $fulfillmentType,
            deliveryFee: $deliveryFee,
            deliveryFeeProvided: $deliveryFeeProvided,
            districtId: $districtId,
            couponCode: $couponCode,
        );
    }

    public function publicMenuUrl(?string $token, bool $forTable = false): ?string
    {
        if (! $token || ! app()->bound('tenant')) {
            return null;
        }

        $path = $forTable ? '/table/qr/' : '/qr/';

        return app('tenant')->publicBaseUrl().$path.$token;
    }

    private function bindTenant(Tenant $tenant): void
    {
        app()->instance('tenant', $tenant);

        if (! $tenant->hasFeature('qr_menu')) {
            throw new RuntimeException('QR menu is not enabled for this restaurant.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeParts(MenuItem $item): array
    {
        return $item->parts->map(fn (MenuItemPart $part): array => [
            'id' => $part->id,
            'type' => $part->type,
            'name_ar' => $part->name_ar,
            'name_en' => $part->name_en,
            'quantity' => $part->quantity,
            'default_menu_item_id' => $part->default_menu_item_id,
            'ingredient_id' => $part->ingredient_id,
            'included_quantity' => $part->included_quantity !== null ? (float) $part->included_quantity : null,
            'unit' => $part->unit,
            'price_per_unit' => $part->price_per_unit !== null ? (float) $part->price_per_unit : null,
            'min_select' => $part->min_select,
            'max_select' => $part->max_select,
            'default_menu_item' => $part->defaultMenuItem ? [
                'id' => $part->defaultMenuItem->id,
                'name_ar' => $part->defaultMenuItem->name_ar,
            ] : null,
            'ingredient' => $part->ingredient ? [
                'id' => $part->ingredient->id,
                'name_ar' => $part->ingredient->name_ar,
            ] : null,
            'options' => $part->options->map(fn ($option) => [
                'id' => $option->id,
                'menu_item_id' => $option->menu_item_id,
                'ingredient_id' => $option->ingredient_id,
                'name_ar' => $option->menu_item_id !== null
                    ? $option->menuItem?->name_ar
                    : $option->ingredient?->name_ar,
                'extra_price' => $option->extra_price,
                'price_per_unit' => $option->price_per_unit !== null ? (float) $option->price_per_unit : null,
                'is_available' => $option->isSellable(),
            ])->values()->all(),
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    private function serializePackage(MenuPackage $package): array
    {
        return [
            'id' => $package->id,
            'name_ar' => $package->name_ar,
            'name_en' => $package->name_en,
            'description_ar' => $package->description_ar,
            'price' => $package->price,
            'photo_url' => $package->photoUrl(),
            'preparation_time' => $package->preparation_time,
            'slots' => $package->slots->map(function (MenuPackageSlot $slot): array {
                return [
                    'id' => $slot->id,
                    'type' => $slot->type,
                    'quantity' => $slot->quantity,
                    'name_ar' => $slot->name_ar,
                    'name_en' => $slot->name_en,
                    'min_select' => $slot->min_select,
                    'max_select' => $slot->max_select,
                    'menu_item_id' => $slot->menu_item_id,
                    'menu_item_size_id' => $slot->menu_item_size_id,
                    'menu_item' => $slot->menuItem ? [
                        'id' => $slot->menuItem->id,
                        'name_ar' => $slot->menuItem->nameWithSize($slot->menuItemSize),
                        'price' => $slot->menuItem->price,
                    ] : null,
                    'options' => $slot->options->map(fn ($option) => [
                        'id' => $option->id,
                        'menu_item_id' => $option->menu_item_id,
                        'menu_item_size_id' => $option->menu_item_size_id,
                        'name_ar' => $option->menuItem?->nameWithSize($option->menuItemSize),
                        'extra_price' => $option->extra_price,
                        'is_available' => $option->isSellable(),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }
}
