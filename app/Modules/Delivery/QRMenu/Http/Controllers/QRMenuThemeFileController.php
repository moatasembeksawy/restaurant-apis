<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Http\Controllers;

use App\Modules\Delivery\QRMenu\Models\QRMenuTheme;
use App\Modules\Delivery\QRMenu\Services\QRMenuThemeService;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * @group QR Menu (Public)
 *
 * @unauthenticated
 */
class QRMenuThemeFileController extends Controller
{
    public function __construct(private readonly QRMenuThemeService $themes) {}

    /**
     * Download one CSS file for a QR menu theme.
     */
    public function show(QRMenuTheme $theme, string $filename): Response
    {
        $css = $this->themes->css($theme, $filename);

        if ($css === null) {
            abort(404);
        }

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
