<?php

declare(strict_types=1);

namespace App\Shared\Support\Http\Middleware;

use App\Models\User;
use App\Shared\Support\Authorization\BranchAccess;
use App\Shared\Support\Authorization\BranchAccessDeniedException;
use App\Shared\Support\Authorization\InventoryAccess;
use App\Shared\Support\Authorization\InventoryAccessDeniedException;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBranchAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $fromBranchId = $request->input('from_branch_id') ?? $request->query('from_branch_id');
        $toBranchId = $request->input('to_branch_id') ?? $request->query('to_branch_id');
        $hasFrom = $fromBranchId !== null && $fromBranchId !== '';
        $hasTo = $toBranchId !== null && $toBranchId !== '';

        if ($hasFrom && $hasTo) {
            if (! BranchAccess::canAccess($user, (int) $fromBranchId) && ! BranchAccess::canAccess($user, (int) $toBranchId)) {
                throw new BranchAccessDeniedException;
            }
        } else {
            if ($hasFrom) {
                BranchAccess::assertCanAccess($user, (int) $fromBranchId);
            }

            if ($hasTo) {
                BranchAccess::assertCanAccess($user, (int) $toBranchId);
            }
        }

        $branchId = $request->input('branch_id') ?? $request->query('branch_id');

        if ($branchId !== null && $branchId !== '') {
            BranchAccess::assertCanAccess($user, (int) $branchId);
        }

        $fromInventoryId = $request->input('from_inventory_id') ?? $request->query('from_inventory_id');
        $toInventoryId = $request->input('to_inventory_id') ?? $request->query('to_inventory_id');

        if (filled($fromInventoryId) && filled($toInventoryId)) {
            if (! InventoryAccess::canAccess($user, (int) $fromInventoryId) && ! InventoryAccess::canAccess($user, (int) $toInventoryId)) {
                throw new InventoryAccessDeniedException;
            }
        }

        $inventoryId = $request->input('inventory_id') ?? $request->query('inventory_id');

        if (filled($inventoryId) && is_numeric($inventoryId)) {
            InventoryAccess::assertCanAccess($user, (int) $inventoryId);
        }

        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof Model) {
                BranchAccess::assertCanAccessModel($user, $parameter);
            }
        }

        return $next($request);
    }
}
