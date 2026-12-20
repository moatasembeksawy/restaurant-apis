<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QRMenuThemeFile extends Model
{
    protected $table = 'qr_menu_theme_files';

    protected $fillable = [
        'qr_menu_theme_id',
        'filename',
        'path',
        'sort_order',
    ];

    /** @return BelongsTo<QRMenuTheme, $this> */
    public function theme(): BelongsTo
    {
        return $this->belongsTo(QRMenuTheme::class, 'qr_menu_theme_id');
    }
}
