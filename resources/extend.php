<?php

use Flarum\Extend;
use Flarum\Frontend\Document;

$config = is_file(__DIR__ . '/../config.php') ? require __DIR__ . '/../config.php' : [];

return [
    (new Extend\Frontend('forum'))
        ->css(__DIR__ . '/less/post-table.less')
        ->css(__DIR__ . '/less/custom.less')
        ->js(__DIR__ . '/js/forum.js')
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
