<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Factory;

$container = (require dirname(__DIR__, 2).'/site.php')->bootApp()->getContainer();
$disk = $container->make(Factory::class)->disk('flarum-assets');

$loaderSource = dirname(__DIR__, 2).'/resources/assets/hljs-loader/loader.min.js';
$loaderBytes = is_file($loaderSource) ? file_get_contents($loaderSource) : false;
if (!is_string($loaderBytes) || $loaderBytes === '') {
    fwrite(STDERR, "Missing bundled hljs-loader source: {$loaderSource}\n");
    exit(1);
}

$disk->put('hljs-loader/loader.min.js', $loaderBytes, [
    'visibility' => 'public',
    'ContentType' => 'application/javascript; charset=utf-8',
]);

$required = [
    'extensions/the-turk-mathren/katex/katex.min.js',
    'extensions/the-turk-mathren/katex/katex.min.css',
    'hljs-loader/loader.min.js',
];

foreach ($required as $path) {
    if (!$disk->exists($path) || (int) $disk->size($path) <= 0) {
        fwrite(STDERR, "Required asset missing or empty on flarum-assets disk: {$path}\n");
        exit(1);
    }
}
