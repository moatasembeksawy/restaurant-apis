<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Models;

use App\Modules\Delivery\Customers\Models\Customer;
use App\Shared\Domain\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallLog extends BaseModel
{
    protected $fillable = [
        'tenant_id',
        'branch_id',
        'telephony_device_id',
        'customer_id',
        'phone',
        'source',
    ];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<TelephonyDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(TelephonyDevice::class, 'telephony_device_id');
    }
}
