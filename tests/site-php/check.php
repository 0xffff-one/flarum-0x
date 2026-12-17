<?php

declare(strict_types=1);

$root = getenv('FLARUM_ROOT') ?: dirname(__DIR__, 2);
$read = static function (string $path) use ($root): string {
    $localPath = $root.'/'.$path;
    if (!is_file($localPath) && str_starts_with($path, 'vendor/')) {
        $localPath = '/var/www/flarum/'.$path;
    }

    return file_get_contents($localPath) ?: '';
};
$checks = [
    'entrypoint returns backend and resource extenders' => str_contains($read('extend.php'), 'array_merge($backendExtenders, $frontendExtenders)'),
    'IP source trusts only the direct peer' => str_contains($read('vendor/flarum/core/src/Http/Middleware/ProcessIp.php'), "'REMOTE_ADDR'") && !str_contains($read('vendor/flarum/core/src/Http/Middleware/ProcessIp.php'), 'HTTP_X_FORWARDED_FOR'),
    'duplicate guard checks comments' => str_contains($read('extend.php'), 'CommentPost::where'),
    'duplicate guard compares stored formatted content once' => str_contains($read('extend.php'), '$latestComment->content === $content') && !str_contains($read('extend.php'), 'unparse('),
    'duplicate guard has a bounded window' => str_contains($read('extend.php'), "new DateTimeImmutable('-10 minutes')"),
    'Redis extender remains conditional on configuration' => str_contains($read('extend.php'), 'empty($config[\'redisConfig\']) ? null : new FoF\\Redis\\Extend\\Redis'),
    'slug listener and image formatter are registered' => str_contains($read('extend.php'), 'GenerateCustomSlugWhenSaving::class') && str_contains($read('extend.php'), 'FormatImgs::class'),
    'local asset disks preserve roots and support CDN URLs' => str_contains($read('extend.php'), '\'root\' => "$paths->public/$path"') && str_contains($read('extend.php'), 'rtrim($config[\'cdnUrl\'], \'/\')'),
    'Sitemap removes user URLs while retaining other resources' => str_contains($read('extend.php'), '(new FoF\\Sitemap\\Extend\\Sitemap())->removeResource(FoF\\Sitemap\\Resources\\User::class)'),
    'failed image probes are not used as dimensions' => str_contains($read('src/Extend/ImageSize/FormatImgs.php'), '!empty($size[\'failed\'])'),
    'image proxy does not forge a suffix' => !str_contains($read('src/Extend/ImageSize/FormatImgs.php'), "?.jpg"),
    'S3 uses Flysystem v3 adapter' => str_contains($read('src/Extend/DiskS3/DiskS3Driver.php'), 'AwsS3V3Adapter'),
    'provider avatar import is skipped before validation' => !str_contains($read('vendor/flarum/core/src/Api/Resource/UserResource.php'), '$this->uploadAvatarFromUrl('),
    'Docker includes site customization sources' => str_contains($read('Dockerfile'), 'COPY resources/ resources/') && str_contains($read('Dockerfile'), 'COPY src/ src/'),
];

$failed = false;
foreach ($checks as $name => $passed) {
    fwrite($passed ? STDOUT : STDERR, ($passed ? 'PASS' : 'FAIL')." $name\n");
    $failed = $failed || !$passed;
}

exit($failed ? 1 : 0);
