<?php

declare(strict_types=1);

namespace App\Modules\POS\Billing\Models;

use App\Shared\Support\Traits\AssignsTenantNumber;
use App\Shared\Support\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $number
 */
class Invoice extends Model
{
    use AssignsTenantNumber, BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'number',
        'payment_id',
        'eta_uuid',
        'eta_qr_url',
        'eta_status',
        'eta_response',
        'pdf_url',
        'retry_count',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'eta_response' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
