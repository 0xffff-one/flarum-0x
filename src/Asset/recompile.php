<?php

use Flarum\Frontend\AssetManager;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Frontend\RecompileFrontendAssets;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;

// Offline release step. Commit every compiler even when the DB revision is current.
$container = (require dirname(__DIR__, 2).'/site.php')->bootApp()->getContainer();
$locales = $container->make(LocaleManager::class);
$locales->clearCache();
// Rebuild preview JavaScript without flushing shared Redis.
$container->make(\Flarum\Formatter\Formatter::class)->flush();
$settings = $container->make(SettingsRepositoryInterface::class);
foreach ($container->make(AssetManager::class)->all() as $assets) {
    (new RecompileFrontendAssets(
        $assets,
        $locales,
        versioner: $container->make(VersionerInterface::class)
    ))->recompile();
    $settings->delete('assets_dirty.'.$assets->getName());
    echo 'Recompiled '.$assets->getName().PHP_EOL;
    gc_collect_cycles();
}
