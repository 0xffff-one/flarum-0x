<?php

namespace Flarum0x\Extend\Misc;

use Flarum\Discussion\Event\Saving;

class GenerateCustomSlugWhenSaving
{
    public function handle(Saving $event): void
    {
        $event->discussion->slug = '';
    }
}
