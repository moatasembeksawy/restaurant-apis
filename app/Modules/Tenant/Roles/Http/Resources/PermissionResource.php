<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Roles\Http\Resources;

use App\Shared\Support\Authorization\PermissionLabels;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Permission\Models\Permission;

/** @mixin Permission */
class PermissionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $name = (string) $this->name;
        $group = PermissionLabels::group($name);
        $labels = PermissionLabels::name($name);
        $groupLabels = PermissionLabels::groupName($group);
        $locale = app()->getLocale() === 'ar' ? 'ar' : 'en';

        return [
            'id' => $this->id,
            'name' => $name,
            'label' => $labels[$locale],
            'labels' => $labels,
            'group' => $group,
            'group_label' => $groupLabels[$locale],
            'group_labels' => $groupLabels,
        ];
    }
}
