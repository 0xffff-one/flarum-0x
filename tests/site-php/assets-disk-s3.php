<?php

declare(strict_types=1);

require '/var/www/flarum/vendor/autoload.php';

use Flarum\Formatter\XsltPolyfill;
use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum0x\Asset\BufferedVersioner;
use Flarum0x\Asset\AssetUploadPhases;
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

// 4. Verify DiskS3Driver extension-first MIME detection prevents finfo misclassifying CSS as text/troff.
$detector = DiskS3Driver::createMimeTypeDetector();
$roffLikeCss = ".foo{color:red}\n.bar{display:block}\n";
expectTrue(
    $detector->detectMimeType('forum.css', $roffLikeCss) === 'text/css; charset=utf-8',
    'Expected CSS to be detected as text/css; charset=utf-8, got: ' . (string) $detector->detectMimeType('forum.css', $roffLikeCss)
);
expectTrue(
    $detector->detectMimeType('forum.js', 'console.log(1);') === 'application/javascript; charset=utf-8',
    'Expected JS to be detected as application/javascript; charset=utf-8'
);
expectTrue(
    $detector->detectMimeType('fonts/fa-solid-900.woff', 'wOFF') === 'font/woff',
    'Expected WOFF to be detected as font/woff'
);
expectTrue(
    $detector->detectMimeType('katex/fonts/KaTeX_Main-Regular.ttf', 'true') === 'font/ttf',
    'Expected TTF to be detected as font/ttf'
);
expectTrue(
    $detector->detectMimeType('forum.js.map', '{"version":3}') === 'application/json; charset=utf-8',
    'Expected sourcemap to be detected as application/json; charset=utf-8'
);
$pngHeader = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";
expectTrue(
    $detector->detectMimeType('blob-without-ext', $pngHeader) === 'image/png',
    'Expected extensionless PNG bytes to fall back to finfo image/png, got: ' . (string) $detector->detectMimeType('blob-without-ext', $pngHeader)
);

// 5. Verify XsltPolyfill::url() resolves static .js path through flarum-assets disk (both S3 prefix and disk_urls).
$xsltVersion = XsltPolyfill::version();
expectTrue(is_string($xsltVersion) && $xsltVersion !== '', 'Expected XsltPolyfill::version() to be non-empty');
$xsltS3Url = XsltPolyfill::url($defaultConfig);
expectTrue(
    $xsltS3Url === 'https://static.example.com/flarum-assets/xslt-polyfill/xslt-polyfill.min.js?v=' . rawurlencode($xsltVersion),
    'Expected XsltPolyfill::url() to resolve via flarum-assets S3 disk, got: ' . (string) $xsltS3Url
);
$container->instance(Factory::class, new class($sameOriginAssetsDisk) implements Factory {
    public function __construct(private $assetsDisk) {}
    public function disk($name = null)
    {
        if ($name === 'flarum-assets') {
            return $this->assetsDisk;
        }
        throw new RuntimeException('Unexpected disk request: ' . (string) $name);
    }
});
$xsltSameOriginUrl = XsltPolyfill::url($overrideConfig);
expectTrue(
    $xsltSameOriginUrl === 'https://forum.example.com/assets/xslt-polyfill/xslt-polyfill.min.js?v=' . rawurlencode($xsltVersion),
    'Expected XsltPolyfill::url() to respect disk_urls override, got: ' . (string) $xsltSameOriginUrl
);

// 6. Verify DiskS3Driver::createS3Client() builds a valid S3Client without leaking custom config keys.
$s3Client = DiskS3Driver::createS3Client($baseS3Config + ['disk_urls' => ['flarum-assets' => 'https://forum.example.com/assets']]);
expectTrue($s3Client instanceof \Aws\S3\S3Client, 'Expected DiskS3Driver::createS3Client() to return Aws\S3\S3Client');

// 7. Verify BufferedVersioner implements VersionerInterface (including allRevisions),
// holds writes in memory without mutating inner on discard, and flushes atomically on commitToInner().
$innerVersioner = new class implements VersionerInterface {
    public array $stored = ['forum.js' => 'old111'];
    public int $flushes = 0;
    public function putRevision(string $file, ?string $revision): void {
        if ($revision === null) { unset($this->stored[$file]); } else { $this->stored[$file] = $revision; }
    }
    public function deferWrites(): void {}
    public function flushWrites(): void { $this->flushes++; }
    public function getRevision(string $file): ?string { return $this->stored[$file] ?? null; }
    public function allRevisions(): array { return $this->stored; }
};
$buffered = new BufferedVersioner($innerVersioner);
$buffered->putRevision('forum.js', 'new222');
$buffered->putRevision('admin.css', 'css333');
expectTrue($buffered->getRevision('forum.js') === 'new222', 'Expected buffered getRevision to reflect pending write');
expectTrue($buffered->allRevisions() === ['forum.js' => 'new222', 'admin.css' => 'css333'], 'Expected buffered allRevisions to merge pending writes');
expectTrue($innerVersioner->stored === ['forum.js' => 'old111'] && $innerVersioner->flushes === 0, 'Expected inner versioner to stay untouched before commitToInner');
$buffered->commitToInner();
expectTrue($innerVersioner->stored === ['forum.js' => 'new222', 'admin.css' => 'css333'] && $innerVersioner->flushes === 1, 'Expected commitToInner to flush buffered writes to inner versioner');

[$phaseOne, $phaseTwo] = AssetUploadPhases::split([
    'assets/js/abc123.js', 'extensions/sample/style.css', 'forum.js', 'admin.css',
    'common.js', 'forum-en.js', 'admin-en.css', 'common-zh-Hans.js', 'forum.js.map',
]);
expectTrue($phaseOne === ['assets/js/abc123.js', 'extensions/sample/style.css', 'forum.js.map'], 'Expected chunks, static files, and maps in phase 1');
expectTrue($phaseTwo === ['forum.js', 'admin.css', 'common.js', 'forum-en.js', 'admin-en.css', 'common-zh-Hans.js'], 'Expected root and locale entry bundles in phase 2');
echo "assets-disk-s3 unit tests passed (26/26)\n";
