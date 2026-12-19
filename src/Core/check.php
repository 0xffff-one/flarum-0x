<?php

use Flarum\Extension\ExtensionManager;
use Flarum0x\Core\SiteMigrations;

$app = (require dirname(__DIR__, 2).'/site.php')->bootApp()->getContainer();
(new SiteMigrations($app->make('db')->connection()))->check();
foreach (['flarum-approval', 'fof-first-post-approval'] as $extension) {
    if (!$app->make(ExtensionManager::class)->isEnabled($extension)) {
        throw new RuntimeException("Required extension disabled: $extension");
    }
}
