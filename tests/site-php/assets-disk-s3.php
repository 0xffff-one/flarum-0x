<?php

declare(strict_types=1);

require '/var/www/flarum/vendor/autoload.php';

use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum0x\Asset\ConfigureHighlightJs;
use Flarum0x\Extend\DiskS3\DiskS3Driver;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory;
use s9e\TextFormatter\Configurator;
use TheTurk\MathRen\ConfigureTextFormatter;
use TheTurk\MathRen\Helpers\Util;

function expectTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function makeMemorySettings(array $initial = []): SettingsRepositoryInterface
{
    return new class($initial) implements SettingsRepositoryInterface {
        public function __construct(private array $data) {}
        public function all(): array { return $this->data; }
        public function get(string $key, mixed $default = null): mixed { return $this->data[$key] ?? $default; }
        public function set(string $key, mixed $value): void { $this->data[$key] = $value; }
        public function delete(string $keyLike): void { unset($this->data[$keyLike]); }
    };
}

$driver = new DiskS3Driver();
$baseS3Config = [
    'endpoint' => 'https://s3.example.com',
    'region' => 'auto',
    'bucket' => 'synthetic-bucket',
    'key' => 'synthetic-key',
    'secret' => 'synthetic-secret',
    'public_base_url' => 'https://static.example.com',
];

// 1. Default public_base_url behavior (<public_base_url>/<diskName>/<path>).
$defaultConfig = new Config([
    'url' => 'https://forum.example.com',
    'disk_s3_config' => $baseS3Config,
]);

$assetsDisk = $driver->build('flarum-assets', makeMemorySettings(), $defaultConfig, []);
expectTrue(
    $assetsDisk->url('forum.js') === 'https://static.example.com/flarum-assets/forum.js',
    'Expected flarum-assets S3 URL to use public_base_url/flarum-assets/ prefix, got: ' . $assetsDisk->url('forum.js')
);
expectTrue(
    $assetsDisk->url('hljs-loader/loader.min.js') === 'https://static.example.com/flarum-assets/hljs-loader/loader.min.js',
    'Expected hljs-loader S3 URL to use flarum-assets prefix'
);
expectTrue(
    $assetsDisk->url('extensions/the-turk-mathren/katex/katex.min.js') === 'https://static.example.com/flarum-assets/extensions/the-turk-mathren/katex/katex.min.js',
    'Expected MathRen KaTeX S3 URL to use flarum-assets prefix'
);

// 2. Per-disk URL override (e.g. first-party same-origin /assets reverse-proxied to R2 flarum-assets/).
$overrideConfig = new Config([
    'url' => 'https://forum.example.com',
    'disk_s3_config' => $baseS3Config + [
        'disk_urls' => [
            'flarum-assets' => 'https://forum.example.com/assets/',
        ],
    ],
]);

$sameOriginAssetsDisk = $driver->build('flarum-assets', makeMemorySettings(), $overrideConfig, []);
$avatarsDisk = $driver->build('flarum-avatars', makeMemorySettings(), $overrideConfig, []);
expectTrue(
    $sameOriginAssetsDisk->url('forum.js') === 'https://forum.example.com/assets/forum.js',
    'Expected disk_urls override to map flarum-assets directly to /assets/forum.js, got: ' . $sameOriginAssetsDisk->url('forum.js')
);
expectTrue(
    $sameOriginAssetsDisk->url('/hljs-loader/loader.min.js') === 'https://forum.example.com/assets/hljs-loader/loader.min.js',
    'Expected disk_urls override to normalize leading slash'
);
expectTrue(
    $avatarsDisk->url('abc.png') === 'https://static.example.com/flarum-avatars/abc.png',
    'Expected unconfigured disk to fall back to public_base_url/diskName, got: ' . $avatarsDisk->url('abc.png')
);

// 3. Bind a container with flarum-assets backed by disk_s3 so ConfigureHighlightJs
// and MathRen ConfigureTextFormatter resolve default asset URLs via the disk.
$container = new Container();
$container->instance(Factory::class, new class($assetsDisk) implements Factory {
    public function __construct(private $assetsDisk) {}
    public function disk($name = null)
    {
        if ($name === 'flarum-assets') {
            return $this->assetsDisk;
        }
        throw new RuntimeException('Unexpected disk request: ' . (string) $name);
    }
});
Container::setInstance($container);

$configurator = new Configurator();
$codeTag = $configurator->tags->add('CODE');
$codeTag->template = '<pre><code><xsl:apply-templates/></code>'
    . '<script crossorigin="anonymous" src="' . ConfigureHighlightJs::LOADER_UPSTREAM . '"></script></pre>';
(new ConfigureHighlightJs())($configurator);
$renderedTemplate = (string) $configurator->tags['CODE']->template;
expectTrue(
    str_contains($renderedTemplate, 'src="https://static.example.com/flarum-assets/hljs-loader/loader.min.js"'),
    'Expected ConfigureHighlightJs to rewrite loader src to flarum-assets S3 URL, got: ' . $renderedTemplate
);
expectTrue(
    !str_contains($renderedTemplate, 'jsdelivr.net'),
    'Expected ConfigureHighlightJs to remove jsdelivr.net reference'
);

$resolveMethod = new ReflectionMethod(ConfigureTextFormatter::class, 'resolveKatexUrl');

$defaultMathren = new ConfigureTextFormatter(new Util(makeMemorySettings([
    'the-turk-mathren.cdn_katex' => '/assets/extensions/the-turk-mathren/katex/katex.min.js',
])));
$resolvedDefault = $resolveMethod->invoke($defaultMathren);
expectTrue(
    $resolvedDefault === 'https://static.example.com/flarum-assets/extensions/the-turk-mathren/katex/katex.min.js',
    'Expected MathRen default KaTeX URL to resolve via flarum-assets S3 disk, got: ' . $resolvedDefault
);

$customMathren = new ConfigureTextFormatter(new Util(makeMemorySettings([
    'the-turk-mathren.cdn_katex' => 'https://cdn.example.com/custom/katex.min.js',
])));
$resolvedCustom = $resolveMethod->invoke($customMathren);
expectTrue(
    $resolvedCustom === 'https://cdn.example.com/custom/katex.min.js',
    'Expected MathRen custom CDN override to be preserved, got: ' . $resolvedCustom
);

echo "assets-disk-s3 unit tests passed (10/10)\n";
