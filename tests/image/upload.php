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
        [null, "unknown", true],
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

$util = $app->make(FoF\Upload\Helpers\Util::class);
$handler = $app->make(FoF\Upload\Commands\UploadHandler::class);
$template = $util->getTemplate('markdown-image');
if (!$template instanceof Flarum0x\Feature\Upload\MarkdownImageTemplate
    || !$app->make(FoF\Upload\Adapters\Manager::class) instanceof Flarum0x\Feature\Upload\Manager
    || !(new ReflectionProperty($handler, 'files'))->getValue($handler) instanceof Flarum0x\Feature\Upload\FileRepository) {
    throw new RuntimeException('Stale upload dependencies');
}
$private = $app->make(Illuminate\Contracts\Filesystem\Factory::class)->disk('private-shared');
$actor = Flarum\User\User::findOrFail(1);
$identified = 0;
$app->make('events')->listen(FoF\Upload\Events\Adapter\Identified::class, function () use (&$identified) {
    ++$identified;
});
$requests = fn () => file('/tmp/media-requests', FILE_IGNORE_NEW_LINES);
$upload = static function (string $bytes, bool $hidden, bool $shared) use ($handler, $actor) {
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $bytes);
    rewind($stream);
    $file = new Laminas\Diactoros\UploadedFile($stream, strlen($bytes), UPLOAD_ERR_OK, 'sample.png', 'image/png');

    return $handler->handle(new FoF\Upload\Commands\Upload(collect([$file]), $actor, $hidden, $shared))->sole();
};
ob_start();
imagepng(imagecreatetruecolor(32, 32));
$png = ob_get_clean();
$db = $app->make('db')->connection();
$db->beginTransaction();
try {
    $settings = $app->make(Flarum\Settings\SettingsRepositoryInterface::class);
    foreach ([
        'awsS3Region' => 'us-east-1', 'awsS3Endpoint' => 'http://127.0.0.1:18765',
        'awsS3UsePathStyleEndpoint' => '1', 'awsS3Bucket' => 'synthetic',
        'awsS3Key' => 'fixture', 'awsS3Secret' => 'fixture',
        'awsS3CustomUrl' => 'http://127.0.0.1:18765/synthetic/forum-test',
        'mimeTypes' => json_encode(['.*' => ['adapter' => 'aws-s3', 'template' => 'markdown-image']]),
    ] as $key => $value) {
        $settings->set('fof-upload.'.$key, $value);
    }
    $forbidden = resolve(Symfony\Contracts\Translation\TranslatorInterface::class)->trans("fof-upload.api.upload_errors.forbidden_type");
    foreach ([[false, false], [true, false], [false, true], [true, true]] as [$hidden, $shared]) {
        $before = [$identified, $requests(), $private->allFiles(), File::count()];
        try {
            $upload('<?xml version="1.0"?><!--fixture--><s:svg xmlns:s="http://www.w3.org/2000/svg"/>', $hidden, $shared);
            throw new RuntimeException('SVG accepted');
        } catch (ValidationException $e) {
            if (($e->getAttributes()["upload"] ?? null) !== $forbidden || $before !== [$identified, $requests(), $private->allFiles(), File::count()]) {
                throw new RuntimeException('SVG reached storage');
            }
        }
        $saved = $upload($png, $hidden, $shared);
        if (!$saved->exists || $identified !== $before[0] + 1 || $template->preview($saved) !== '![]('.$saved->url.')') {
            throw new RuntimeException('PNG or Markdown failed');
        }
        $writes = array_slice($requests(), count($before[1]));
        if ($hidden && $shared) {
            if ($writes || !$private->exists($saved->path)) {
                throw new RuntimeException('Private disk routing failed');
            }
            $private->delete($saved->path);
        } elseif (!array_filter($writes, fn ($line) => str_starts_with($line, 'PUT /synthetic/forum-test/'.$saved->path.' '))) {
            throw new RuntimeException('Unexpected S3 writes: '.json_encode($writes));
        }
    }
} finally {
    $db->rollBack();
}
echo "UploadHandler: four modes, PNG, S3 prefix, private storage, empty alt and zero SVG writes passed\n";
