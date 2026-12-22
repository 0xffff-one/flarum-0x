<?php

namespace Flarum0x\Asset;

use Illuminate\Contracts\Filesystem\Factory;
use RuntimeException;
use s9e\TextFormatter\Configurator;
use Throwable;

final class ConfigureHighlightJs
{
    public const LOADER_UPSTREAM = 'https://cdn.jsdelivr.net/gh/s9e/hljs-loader@1.0.36/loader.min.js';
    public const LOADER_PATH = 'hljs-loader/loader.min.js';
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

        $loaderUrl = $this->resolveLoaderUrl();
        $replacement = str_contains($template, 'data-hljs-url=')
            ? 'src="'.$loaderUrl.'"'
            : 'data-hljs-url="'.self::HLJS_CDN.'" src="'.$loaderUrl.'"';
        $updated = str_replace($needle, $replacement, $template);

        if (str_contains($updated, 'jsdelivr.net')) {
            throw new RuntimeException('CODE template still references jsdelivr.net');
        }

        $tag->template = $updated;
    }

    private function resolveLoaderUrl(): string
    {
        if (function_exists('resolve')) {
            try {
                $url = resolve(Factory::class)->disk('flarum-assets')->url(self::LOADER_PATH);
                if (is_string($url) && $url !== '') {
                    return $url;
                }
            } catch (Throwable) {
                // Fall back to relative local path in standalone unit tests without booted container.
            }
        }

        return self::LOADER_LOCAL;
    }
}
