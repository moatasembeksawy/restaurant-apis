<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Services;

use App\Modules\Delivery\QRMenu\Models\QRMenuTheme;
use App\Modules\Delivery\QRMenu\Models\QRMenuThemeFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class QRMenuThemeService
{
    private const DISK = 'local';

    /** @return list<array<string, mixed>> */
    public function listForAdmin(): array
    {
        return QRMenuTheme::query()
            ->with('files')
            ->withCount('tenants')
            ->orderBy('name')
            ->get()
            ->map(fn (QRMenuTheme $theme): array => $this->presentAdmin($theme))
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function listActive(): array
    {
        return QRMenuTheme::query()
            ->where('is_active', true)
            ->with('files')
            ->orderBy('name')
            ->get()
            ->map(fn (QRMenuTheme $theme): array => $this->presentCatalog($theme))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $files
     */
    public function create(array $data, array $files): QRMenuTheme
    {
        return DB::transaction(function () use ($data, $files): QRMenuTheme {
            $theme = QRMenuTheme::query()->create([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $this->storeFiles($theme, $files);

            return $this->reload($theme);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(QRMenuTheme $theme, array $data): QRMenuTheme
    {
        $updates = [];

        foreach (['name', 'slug', 'description', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        if ($updates !== []) {
            $theme->update($updates);
        }

        return $this->reload($theme);
    }

    public function delete(QRMenuTheme $theme): void
    {
        $themeId = $theme->id;

        DB::transaction(function () use ($theme): void {
            $theme->delete();
        });

        Storage::disk(self::DISK)->deleteDirectory($this->directory($themeId));
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function addFiles(QRMenuTheme $theme, array $files): QRMenuTheme
    {
        DB::transaction(function () use ($theme, $files): void {
            $this->storeFiles($theme, $files);
        });

        return $this->reload($theme);
    }

    public function deleteFile(QRMenuTheme $theme, QRMenuThemeFile $file): QRMenuTheme
    {
        if ($file->qr_menu_theme_id !== $theme->id) {
            throw new InvalidArgumentException('This CSS file does not belong to the theme.');
        }

        if ($theme->files()->count() <= 1) {
            throw new InvalidArgumentException('A theme must keep at least one CSS file.');
        }

        Storage::disk(self::DISK)->delete($file->path);
        $file->delete();

        return $this->reload($theme);
    }

    public function css(QRMenuTheme $theme, string $filename): ?string
    {
        $file = $theme->files()->where('filename', $filename)->first();

        if (! $file || ! Storage::disk(self::DISK)->exists($file->path)) {
            return null;
        }

        return Storage::disk(self::DISK)->get($file->path);
    }

    public function resolveRegistrationId(mixed $themeId): ?int
    {
        if ($themeId === null) {
            return null;
        }

        $theme = QRMenuTheme::query()->whereKey($themeId)->where('is_active', true)->first();

        if (! $theme) {
            throw new InvalidArgumentException('This QR menu theme is not available.');
        }

        return $theme->id;
    }

    /** @return array<string, mixed> */
    public function presentAdmin(QRMenuTheme $theme): array
    {
        $theme->loadMissing('files');

        if (! array_key_exists('tenants_count', $theme->getAttributes())) {
            $theme->loadCount('tenants');
        }

        return [
            'id' => $theme->id,
            'name' => $theme->name,
            'slug' => $theme->slug,
            'description' => $theme->description,
            'is_active' => $theme->is_active,
            'restaurants_count' => (int) $theme->tenants_count,
            'files' => $this->filesPayload($theme),
        ];
    }

    /** @return array<string, mixed> */
    public function presentCatalog(QRMenuTheme $theme): array
    {
        $theme->loadMissing('files');

        return [
            'id' => $theme->id,
            'name' => $theme->name,
            'slug' => $theme->slug,
            'description' => $theme->description,
            'files' => $this->filesPayload($theme),
        ];
    }

    /** @return array<string, mixed>|null */
    public function forSettings(?QRMenuTheme $theme): ?array
    {
        if (! $theme) {
            return null;
        }

        $theme->loadMissing('files');

        return [
            'id' => $theme->id,
            'name' => $theme->name,
            'slug' => $theme->slug,
            'is_active' => $theme->is_active,
            'files' => $this->filesPayload($theme),
        ];
    }

    /** @return array<string, mixed>|null */
    public function forPublicMenu(?QRMenuTheme $theme): ?array
    {
        if (! $theme || ! $theme->is_active) {
            return null;
        }

        $theme->loadMissing('files');

        return [
            'id' => $theme->id,
            'name' => $theme->name,
            'slug' => $theme->slug,
            'files' => $this->filesPayload($theme),
        ];
    }

    public function fileUrl(int $themeId, string $filename): string
    {
        return rtrim((string) config('app.url'), '/')."/api/v1/qr-themes/{$themeId}/files/{$filename}";
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    private function storeFiles(QRMenuTheme $theme, array $files): void
    {
        $sort = (int) $theme->files()->max('sort_order');

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $filename = strtolower($file->getClientOriginalName());
            $existing = $theme->files()->where('filename', $filename)->first();
            $path = $this->directory($theme->id).'/'.$filename;
            $sortOrder = $existing?->sort_order ?? ++$sort;

            Storage::disk(self::DISK)->put($path, $file->getContent());

            QRMenuThemeFile::query()->updateOrCreate(
                [
                    'qr_menu_theme_id' => $theme->id,
                    'filename' => $filename,
                ],
                [
                    'path' => $path,
                    'sort_order' => $sortOrder,
                ],
            );
        }
    }

    private function reload(QRMenuTheme $theme): QRMenuTheme
    {
        return QRMenuTheme::query()
            ->with('files')
            ->withCount('tenants')
            ->findOrFail($theme->id);
    }

    /** @return list<array<string, mixed>> */
    private function filesPayload(QRMenuTheme $theme): array
    {
        return $theme->files
            ->map(fn (QRMenuThemeFile $file): array => [
                'id' => $file->id,
                'filename' => $file->filename,
                'url' => $this->fileUrl($theme->id, $file->filename),
            ])
            ->values()
            ->all();
    }

    private function directory(int $themeId): string
    {
        return "qr-menu-themes/{$themeId}";
    }
}
