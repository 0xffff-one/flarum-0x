<?php

namespace Flarum0x\Asset;

use RuntimeException;
use s9e\TextFormatter\Configurator;

final class ConfigureHighlightJs
{
    public const LOADER_UPSTREAM = 'https://cdn.jsdelivr.net/gh/s9e/hljs-loader@1.0.36/loader.min.js';
    public const LOADER_LOCAL = '/assets/hljs-loader/loader.min.js';
    public const HLJS_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.0/';

    public function __invoke(Configurator $config): void
    {
        if (!$config->tags->exists('CODE')) {
            return;
        }

        $tag = $config->tags->get('CODE');
        $template = (string) $tag->template;
        $needle = 'src="'.self::LOADER_UPSTREAM.'"';
        if (!str_contains($template, $needle)) {
            if (str_contains($template, 'hljs-loader')) {
                throw new RuntimeException('Unexpected s9e hljs-loader URL in CODE template');
            }

            return;
        }

        $replacement = str_contains($template, 'data-hljs-url=')
            ? 'src="'.self::LOADER_LOCAL.'"'
            : 'data-hljs-url="'.self::HLJS_CDN.'" src="'.self::LOADER_LOCAL.'"';
        $updated = str_replace($needle, $replacement, $template);

        if (str_contains($updated, 'jsdelivr.net')) {
            throw new RuntimeException('CODE template still references jsdelivr.net');
        }

        $tag->template = $updated;
    }
}
