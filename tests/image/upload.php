<?php

use Flarum\Foundation\ValidationException;
use FoF\Upload\File;
use FoF\Upload\Repositories\FileRepository;
use FoF\Upload\Templates\MarkdownImageTemplate;
use Symfony\Component\HttpFoundation\File\UploadedFile;

$app = (require 'site.php')->bootApp()->getContainer();
$repo = $app->make(FileRepository::class);
$path = tempnam(sys_get_temp_dir(), 'upload');
try {
    foreach ([
        ['Image/SVG+xml', 'invalid', true],
        ['image/png', '<!-- disguise --><svg xmlns="http://www.w3.org/2000/svg"/>', true],
        ['text/plain', 'A note about <svg> tags', false],
        ['image/png', "\x89PNG\r\n\x1a\n", false],
    ] as [$mime, $body, $reject]) {
        file_put_contents($path, $body);
        $blocked = false;
        try {
            $repo->sanitizeSvg(new UploadedFile($path, 'fixture.png', $mime, null, true), $mime);
        } catch (ValidationException) {
            $blocked = true;
        }
        if ($blocked !== $reject) {
            throw new RuntimeException("Unexpected SVG decision for $mime");
        }
    }
} finally {
    unlink($path);
}
$file = new File();
$file->url = 'https://example.invalid/test.png';
if ($app->make(MarkdownImageTemplate::class)->preview($file) !== '![]('.$file->url.')') {
    throw new RuntimeException('Unexpected Markdown image');
}
echo "Upload repository SVG checks and Markdown template passed\n";
