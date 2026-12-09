<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Support;

use Closure;

/**
 * Public social profiles for a restaurant. Stored compactly; API responses always
 * include every platform so clients can bind a stable form.
 */
final class SocialLinks
{
    /** @var list<string> */
    public const PLATFORMS = [
        'facebook',
        'instagram',
        'tiktok',
        'snapchat',
        'youtube',
        'x',
        'whatsapp',
        'website',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $rules = [
            'social_links' => ['sometimes', 'nullable', 'array:'.implode(',', self::PLATFORMS)],
        ];

        foreach (self::PLATFORMS as $platform) {
            $rules['social_links.'.$platform] = $platform === 'whatsapp'
                ? ['nullable', 'string', 'max:255', self::whatsappRule()]
                : ['nullable', 'url:http,https', 'max:255'];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>|null  $stored
     * @return array<string, string|null>
     */
    public static function present(?array $stored): array
    {
        $links = [];

        foreach (self::PLATFORMS as $platform) {
            $value = $stored[$platform] ?? null;
            $links[$platform] = is_string($value) && $value !== '' ? $value : null;
        }

        return $links;
    }

    /**
     * Merge a partial update into the stored links. Null clears every link.
     *
     * @param  array<string, mixed>|null  $stored
     * @param  array<string, mixed>|null  $incoming
     * @return array<string, string>|null
     */
    public static function merge(?array $stored, ?array $incoming): ?array
    {
        if ($incoming === null) {
            return null;
        }

        $links = self::present($stored);

        foreach (self::PLATFORMS as $platform) {
            if (array_key_exists($platform, $incoming)) {
                $links[$platform] = self::normalize($platform, $incoming[$platform]);
            }
        }

        $compact = array_filter($links, fn (?string $value): bool => $value !== null);

        return $compact === [] ? null : $compact;
    }

    public static function normalize(string $platform, mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if ($platform === 'whatsapp' && ! str_contains($value, '://')) {
            $digits = preg_replace('/\D+/', '', $value) ?? '';

            if (strlen($digits) < 8 || strlen($digits) > 15) {
                return null;
            }

            return 'https://wa.me/'.$digits;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $value;
    }

    private static function whatsappRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (self::normalize('whatsapp', $value) === null) {
                $fail(__('validation.whatsapp_link', [
                    'attribute' => __('validation.attributes.social_links.whatsapp'),
                ]));
            }
        };
    }
}
