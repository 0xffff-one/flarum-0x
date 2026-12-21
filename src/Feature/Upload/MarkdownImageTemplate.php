<?php

namespace Flarum0x\Feature\Upload;

use FoF\Upload\File;

final class MarkdownImageTemplate extends \FoF\Upload\Templates\MarkdownImageTemplate
{
    public function preview(File $file, ?string $displayName = null): string
    {
        return '![]('.$file->url.')';
    }
}
