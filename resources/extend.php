<?php

use Flarum\Extend;
use Flarum\Frontend\Document;
use Flarum\Settings\SettingsRepositoryInterface;

$configFile = getenv('FLARUM_CONFIG_MODE') === 'env' ? '/run/flarum/config.php' : __DIR__ . '/../config.php';
$config = is_file($configFile) ? require $configFile : [];

$appleWebClipHead = static function (Document $document): void {
    $settings = resolve(SettingsRepositoryInterface::class);
    $title = '';
    foreach (['forum_short_name', 'fof-pwa.shortName', 'fof-pwa.longName', 'forum_title'] as $key) {
        $value = trim((string) $settings->get($key, ''));
        if ($value !== '') {
            $title = $value;
            break;
        }
    }

    $document->meta['viewport'] = 'width=device-width, initial-scale=1, viewport-fit=cover';
    $document->meta['apple-mobile-web-app-capable'] = 'yes';
    $document->meta['apple-mobile-web-app-status-bar-style'] = 'default';
    $document->foot[] = '<div class="OxStatusBarCap" aria-hidden="true"></div>';
    if ($title !== '') {
        $document->meta['apple-mobile-web-app-title'] = $title;
    }

};

return [
    (new Extend\Frontend('forum'))
        ->css(__DIR__ . '/less/post-table.less')
        ->css(__DIR__ . '/less/custom.less')
        ->js(__DIR__ . '/js/forum.js')
        ->content($appleWebClipHead)
        ->content(static function (Document $document) use ($config): void {
            $document->head[] = '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/fancybox/3.5.7/jquery.fancybox.min.css">';
            $head = [];
            foreach ($config['prefetchUrlList'] ?? [] as $url) {
                if (!is_string($url) || $url === '') {
                    continue;
                }

                $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $head[] = '<link rel="dns-prefetch" href="' . $href . '">';
                $head[] = '<link rel="preconnect" href="' . $href . '">';
            }

            if (!empty($config['customHead'])) {
                $head[] = $config['customHead'];
            }

            $document->head = array_merge($head, $document->head);
        }),
];
