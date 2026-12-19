<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Events;

use App\Modules\Delivery\Telephony\Http\Resources\CallLogResource;
use App\Modules\Delivery\Telephony\Models\CallLog;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IncomingCall implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly CallLog $call) {}

    public function broadcastOn(): Channel
    {
        return new PrivateChannel("branch.{$this->call->branch_id}");
    }

    public function broadcastAs(): string
    {
        return 'call.incoming';
    }

    public function broadcastWith(): array
    {
        return (new CallLogResource($this->call->loadMissing('customer.addresses.district')))->resolve();
    }
}
