<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Models;

use App\Models\User;
use App\Modules\Tenant\Models\Branch;
use App\Shared\Domain\Models\BaseModel;
use App\Shared\Support\Traits\AssignsTenantNumber;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $number
 */
class StockCount extends BaseModel
{
    use AssignsTenantNumber;

    protected $fillable = [
        'tenant_id',
        'number',
        'branch_id',
        'user_id',
        'status',
        'notes',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class);
    }
}
