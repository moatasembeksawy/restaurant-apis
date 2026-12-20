<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Models;

use App\Modules\Tenant\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QRMenuTheme extends Model
{
    protected $table = 'qr_menu_themes';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<QRMenuThemeFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(QRMenuThemeFile::class, 'qr_menu_theme_id')->orderBy('sort_order')->orderBy('id');
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class, 'qr_menu_theme_id');
    }
}
