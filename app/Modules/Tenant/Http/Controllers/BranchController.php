<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Http\Controllers;

use App\Modules\Inventory\Stock\Services\IngredientService;
use App\Modules\Inventory\Stock\Services\InventoryService;
use App\Modules\Tenant\Http\Requests\StoreBranchRequest;
use App\Modules\Tenant\Http\Requests\UpdateBranchRequest;
use App\Modules\Tenant\Http\Resources\BranchResource;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Subscription\Exceptions\PlanLimitExceededException;
use App\Modules\Tenant\Subscription\Services\PlanLimitService;
use App\Shared\Support\Audit\AuditLogger;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Branches
 */
class BranchController extends Controller
{
    public function __construct(
        private readonly PlanLimitService $planLimits,
        private readonly IngredientService $ingredients,
        private readonly InventoryService $inventories,
    ) {}

    public function index(): JsonResponse
    {
        $branches = Branch::query()
            ->orderBy('name')
            ->get();

        return ApiResponse::success(BranchResource::collection($branches));
    }

    public function store(StoreBranchRequest $request): JsonResponse
    {
        $this->authorizeBranchManagement($request);

        try {
            $this->planLimits->check('branches');
        } catch (PlanLimitExceededException $e) {
            throw $e;
        }

        $validated = $request->validated();

        $branch = Branch::create([
            ...$validated,
            'timezone' => $validated['timezone'] ?? 'Africa/Cairo',
            'is_default' => Branch::query()->count() === 0,
            'is_active' => true,
        ]);

        AuditLogger::log('branch.created', $branch, ['created_by' => $request->user()->id]);
        $branch->refresh();

        if ($branch->sales_inventory_id !== null) {
            $this->ingredients->ensureVisible(inventoryId: (int) $branch->sales_inventory_id);
        }

        return ApiResponse::created(new BranchResource($branch), 'Branch created.');
    }

    public function update(UpdateBranchRequest $request, Branch $branch): JsonResponse
    {
        $this->authorizeBranchManagement($request);

        $validated = $request->validated();

        if (array_key_exists('sales_inventory_id', $validated)) {
            $inventoryId = $validated['sales_inventory_id'] !== null ? (int) $validated['sales_inventory_id'] : null;
            unset($validated['sales_inventory_id']);

            try {
                $this->inventories->linkBranch($branch, $inventoryId);
            } catch (InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVENTORY_ERROR', 422);
            }
        }

        $branch->update($validated);

        AuditLogger::log('branch.updated', $branch, ['updated_by' => $request->user()->id]);

        return ApiResponse::success(new BranchResource($branch), 'Branch updated.');
    }

    private function authorizeBranchManagement(Request $request): void
    {
        if (! in_array($request->user()->role, ['owner', 'manager'], true)) {
            throw new HttpResponseException(
                ApiResponse::error('Only owners or managers can manage branches.', 'FORBIDDEN', 403),
            );
        }
    }
}
