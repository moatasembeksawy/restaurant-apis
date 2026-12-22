<?php

declare(strict_types=1);

namespace App\Modules\POS\Tables\Http\Resources;

use App\Modules\POS\Tables\Models\FloorTable;
use App\Shared\Support\Http\Resources\ModelResource;
use Illuminate\Http\Request;

/** @extends ModelResource<FloorTable> */
class FloorTableResource extends ModelResource
{
    /** @return array<string, mixed> */
    protected function extras(Request $request): array
    {
        /** @var FloorTable $table */
        $table = $this->resource;

        return [
            'qr_url' => $table->qrMenuUrl(),
        ];
    }
}
