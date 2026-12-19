<?php

namespace Flarum0x\Feature\Upload;

use Flarum\Foundation\ValidationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;
use XMLReader;

final class FileRepository extends \FoF\Upload\Repositories\FileRepository
{
    public function sanitizeSvg(UploadedFile $file, ?string $mime): void
    {
        if ($mime === null || str_starts_with(strtolower($mime), 'image/svg') || $this->hasSvgRoot($file)) {
            throw new ValidationException([
                'upload' => resolve(TranslatorInterface::class)->trans('fof-upload.api.upload_errors.forbidden_type'),
            ]);
        }
    }

    private function hasSvgRoot(UploadedFile $file): bool
    {
        $reader = new XMLReader();
        $flags = LIBXML_NONET | LIBXML_NO_XXE | LIBXML_NOERROR | LIBXML_NOWARNING;
        if (!$reader->open($file->getPathname(), null, $flags)) {
            throw new ValidationException([
                'upload' => resolve(TranslatorInterface::class)->trans('fof-upload.api.upload_errors.svg_failure'),
            ]);
        }
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    return strcasecmp($reader->localName, 'svg') === 0;
                }
            }

            return false;
        } finally {
            $reader->close();
        }
    }
}
