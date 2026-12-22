<?php

declare(strict_types=1);

namespace App\Modules\POS\Tables\Models;

use App\Modules\POS\Orders\Models\Order;
use App\Modules\Tenant\Models\Branch;
use App\Shared\Domain\Models\BaseModel;
use Database\Factories\FloorTableFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class FloorTable extends BaseModel
{
    use HasFactory;

    public const OPEN_ORDER_STATUSES = ['pending', 'active', 'cooking', 'ready'];

    protected static function newFactory(): Factory
    {
        return FloorTableFactory::new();
    }

    protected $table = 'floor_tables';

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'section',
        'capacity',
        'status',
        'qr_token',
        'qr_url',
        'position_x',
        'position_y',
        'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        parent::booted();

        static::creating(function (self $table): void {
            if (empty($table->qr_token)) {
                $table->qr_token = Str::random(48);
            }
        });
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'floor_table_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function qrMenuUrl(): ?string
    {
        if (! $this->qr_token) {
            return null;
        }

        $this->loadMissing('tenant');

        return $this->tenant->publicBaseUrl().'/table/qr/'.$this->qr_token;
    }

    public function activeOrder(): HasOne
    {
        return $this->hasOne(Order::class, 'floor_table_id')
            ->whereIn('status', self::OPEN_ORDER_STATUSES);
    }

    public static function releaseIfVacant(?int $tableId): void
    {
        if ($tableId === null) {
            return;
        }

        static::query()->find($tableId)?->releaseWhenNoOpenOrder();
    }

    public function releaseWhenNoOpenOrder(): void
    {
        if ($this->status !== 'occupied') {
            return;
        }

        $stillOpen = $this->orders()
            ->whereIn('status', self::OPEN_ORDER_STATUSES)
            ->exists();

        if ($stillOpen) {
            return;
        }

        $this->update(['status' => 'free']);
    }
}
