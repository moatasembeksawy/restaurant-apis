<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Controllers;

use App\Models\User;
use App\Modules\Delivery\Telephony\Http\Requests\IndexCallLogRequest;
use App\Modules\Delivery\Telephony\Http\Resources\CallLogResource;
use App\Modules\Delivery\Telephony\Models\CallLog;
use App\Shared\Support\Authorization\BranchAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use App\Shared\Support\Phone\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * @group Telephony
 */
class CallLogController extends Controller
{
    /**
     * List recent calls
     *
     * Newest first, so cashiers can call back or start an order for a call they missed.
     * Pass `after_id` (the newest call id the screen has seen) to poll for new calls
     * on hosting without a WebSocket server.
     */
    public function index(IndexCallLogRequest $request): JsonResponse
    {
        $validated = $request->validated();
        /** @var User $user */
        $user = $request->user();

        $calls = BranchAccess::constrain(CallLog::query(), $user, $validated['branch_id'] ?? null)
            ->with('customer.addresses.district')
            ->when($validated['phone'] ?? null, fn ($q, $phone) => $q->where('phone', PhoneNormalizer::normalize($phone)))
            ->when(isset($validated['after_id']), fn ($q) => $q->where('id', '>', (int) $validated['after_id']))
            ->latest()
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 25));

        return ApiResponse::paginated($calls, CallLogResource::class);
    }
}
