<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Factory;

$root = dirname(__DIR__, 2);
$container = (require $root.'/site.php')->bootApp()->getContainer();
$disk = $container->make(Factory::class)->disk('flarum-assets');

$staticCopies = [
    [
        'source' => $root.'/resources/assets/hljs-loader/loader.min.js',
        'target' => 'hljs-loader/loader.min.js',
        'contentType' => 'application/javascript; charset=utf-8',
    ],
    [
        'source' => $root.'/vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js',
        'target' => 'xslt-polyfill/xslt-polyfill.min.js',
        'contentType' => 'text/javascript; charset=utf-8',
    ],
];

foreach ($staticCopies as $item) {
    $bytes = is_file($item['source']) ? file_get_contents($item['source']) : false;
    if (!is_string($bytes) || $bytes === '') {
        fwrite(STDERR, "Missing bundled static asset source: {$item['source']}\n");
        exit(1);
    }

    $disk->put($item['target'], $bytes, [
        'visibility' => 'public',
        'ContentType' => $item['contentType'],
    ]);
}

$required = [
    'extensions/the-turk-mathren/katex/katex.min.js',
    'extensions/the-turk-mathren/katex/katex.min.css',
    'hljs-loader/loader.min.js',
    'xslt-polyfill/xslt-polyfill.min.js',
];

foreach ($required as $path) {
    if (!$disk->exists($path) || (int) $disk->size($path) <= 0) {
        fwrite(STDERR, "Required asset missing or empty on flarum-assets disk: {$path}\n");
        exit(1);
    }
}
