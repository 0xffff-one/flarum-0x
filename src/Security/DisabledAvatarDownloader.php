<?php

namespace Flarum0x\Security;

use FoF\OAuth\Avatar\AvatarDownloader;
use Intervention\Image\Interfaces\ImageInterface;

final class DisabledAvatarDownloader extends AvatarDownloader
{
    public function download(string $url): ?ImageInterface
    {
        return null;
    }
}
