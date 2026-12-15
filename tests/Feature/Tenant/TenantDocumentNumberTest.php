<?php

declare(strict_types=1);

use App\Modules\Inventory\Stock\Models\StockCount;
use App\Modules\Inventory\Suppliers\Models\PurchaseOrder;
use App\Modules\Inventory\Suppliers\Models\Supplier;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;

it('starts purchase order and stock count numbers at 1 for each tenant', function (): void {
    $first = Tenant::factory()->create(['plan' => 'pro', 'status' => 'active']);
    $second = Tenant::factory()->create(['plan' => 'pro', 'status' => 'active']);

    app()->instance('tenant', $first);
    $firstBranch = Branch::factory()->create(['tenant_id' => $first->id]);
    $firstSupplier = Supplier::query()->create([
        'tenant_id' => $first->id,
        'name' => 'First supplier',
    ]);

    $firstOrder = PurchaseOrder::create([
        'tenant_id' => $first->id,
        'branch_id' => $firstBranch->id,
        'supplier_id' => $firstSupplier->id,
        'status' => 'draft',
    ]);
    $secondOrder = PurchaseOrder::create([
        'tenant_id' => $first->id,
        'branch_id' => $firstBranch->id,
        'supplier_id' => $firstSupplier->id,
        'status' => 'draft',
    ]);
    $firstCount = StockCount::create([
        'tenant_id' => $first->id,
        'branch_id' => $firstBranch->id,
        'status' => 'draft',
    ]);

    app()->instance('tenant', $second);
    $secondBranch = Branch::factory()->create(['tenant_id' => $second->id]);
    $secondSupplier = Supplier::query()->create([
        'tenant_id' => $second->id,
        'name' => 'Second supplier',
    ]);
    $otherOrder = PurchaseOrder::create([
        'tenant_id' => $second->id,
        'branch_id' => $secondBranch->id,
        'supplier_id' => $secondSupplier->id,
        'status' => 'draft',
    ]);
    $otherCount = StockCount::create([
        'tenant_id' => $second->id,
        'branch_id' => $secondBranch->id,
        'status' => 'draft',
    ]);

    expect($firstOrder->number)->toBe(1)
        ->and($secondOrder->number)->toBe(2)
        ->and($otherOrder->number)->toBe(1)
        ->and($firstCount->number)->toBe(1)
        ->and($otherCount->number)->toBe(1);
});
