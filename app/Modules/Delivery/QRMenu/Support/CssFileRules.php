<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

final class CssFileRules
{
    public const FILENAME = '/^[a-z0-9][a-z0-9_-]{0,40}\.css$/';

    /** @return array<string, mixed> */
    public static function rules(bool $required): array
    {
        return [
            'files' => [$required ? 'required' : 'sometimes', 'array', 'min:1', 'max:10'],
            'files.*' => ['file', 'max:512'],
        ];
    }

    public static function validate(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $files = $validator->getData()['files'] ?? null;

            if (! is_array($files)) {
                return;
            }

            $seen = [];

            foreach ($files as $index => $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                $name = strtolower($file->getClientOriginalName());

                if (! preg_match(self::FILENAME, $name)) {
                    $validator->errors()->add(
                        "files.{$index}",
                        'Use a CSS filename such as theme.css (lowercase letters, numbers, and hyphens).',
                    );

                    continue;
                }

                if (isset($seen[$name])) {
                    $validator->errors()->add("files.{$index}", 'Each CSS filename can be uploaded once.');

                    continue;
                }

                $seen[$name] = true;
                $contents = $file->getContent();

                if (str_contains($contents, "\0") || preg_match('/<script/i', $contents)) {
                    $validator->errors()->add("files.{$index}", 'This CSS file contains unsupported content.');
                }
            }
        });
    }
}
