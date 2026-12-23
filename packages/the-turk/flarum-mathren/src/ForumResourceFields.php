<?php

/*
 * This file is part of MathRen.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace TheTurk\MathRen;

use Flarum\Api\Schema;

/**
 * Flarum 2.x forum payload fields.
 *
 * Keeps the 1.x flat attribute names (`mathren.*`) and values, so the existing
 * frontend contract and stored settings do not change with the framework port.
 */
class ForumResourceFields
{
    public function __invoke(): array
    {
        $values = resolve(LoadSettings::class)();

        $boolKeys = [
            'mathren.allow_asciimath',
            'mathren.enable_editor_buttons',
            'mathren.aliases_as_primary',
            'mathren.enable_copy_tex',
        ];

        $arrayKeys = [
            'mathren.katex_options',
            'mathren.bbcode_delimiters',
            'mathren.alias_delimiters',
            'mathren.explicit_bbcode_delimiters',
        ];

        $fields = [];

        foreach ($values as $key => $value) {
            if (in_array($key, $boolKeys, true)) {
                $field = Schema\Boolean::make($key);
            } elseif (in_array($key, $arrayKeys, true) || str_starts_with($key, 'mathren.primary_')) {
                $field = Schema\Arr::make($key);
            } else {
                $field = Schema\Str::make($key);
            }

            $fields[] = $field->get(fn () => $value);
        }

        $fields[] = Schema\Str::make('mathren.katex_css_url')->get(static function (): string {
            return resolve('filesystem')->disk('flarum-assets')
                ->url('extensions/the-turk-mathren/katex/katex.min.css');
        });

        return $fields;
    }
}
