<?php

namespace Flarum0x\Feature\Upload;

use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\AbstractServiceProvider;
use FoF\Upload;
use FoF\Upload\Helpers\Util;
use RuntimeException;

final class UploadServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $app = $this->container;
        if (!$app->make(ExtensionManager::class)->isEnabled('fof-upload')) {
            return;
        }

        $app->singleton(Upload\Adapters\Manager::class, Manager::class);
        $app->bind(Upload\Templates\MarkdownImageTemplate::class, MarkdownImageTemplate::class);
        $app->bind(Upload\Repositories\FileRepository::class, FileRepository::class);
        $app->booted(static function () use ($app) {
            if (!$app->make(Upload\Adapters\Manager::class) instanceof Manager
                || !$app->make(Util::class)->getTemplate('markdown-image') instanceof MarkdownImageTemplate
                || !$app->make(Upload\Repositories\FileRepository::class) instanceof FileRepository) {
                throw new RuntimeException('Site upload bindings missing or stale');
            }
        });
    }
}
