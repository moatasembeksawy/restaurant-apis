<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Models;

use App\Modules\Tenant\Models\Branch;
use App\Shared\Domain\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TelephonyDevice extends BaseModel
{
    /** @var list<string> */
    public const SOURCES = ['android', 'landline', 'voip'];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'source',
        'token_hash',
        'last_seen_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    /** @return array{last_seen_at: 'datetime'} */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function newToken(): string
    {
        return Str::password(48, symbols: false);
    }
}
