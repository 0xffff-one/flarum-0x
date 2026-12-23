<?php

use Flarum\Discussion\Event\Saving;
use Flarum\Extend;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\Post\CommentPost;
use Flarum0x\Extend\DiskRedis\DiskRedisDriver;
use Flarum0x\Extend\DiskS3\DiskS3Driver;
use Flarum0x\Extend\ImageSize\ConfigureImgs;
use Flarum0x\Extend\ImageSize\FormatImgs;
use Flarum0x\Extend\Misc\GenerateCustomSlugWhenSaving;
use Illuminate\Support\Arr;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Psr\Http\Message\ServerRequestInterface;

$configFile = getenv('FLARUM_CONFIG_MODE') === 'env' ? '/run/flarum/config.php' : __DIR__.'/config.php';
$config = is_file($configFile) ? require $configFile : [];

$filesystem = new Extend\Filesystem();
foreach (['flarum-assets' => 'assets', 'flarum-avatars' => 'assets/avatars'] as $disk => $path) {
    $filesystem->disk($disk, static function (Paths $paths, UrlGenerator $url) use ($config, $path) {
        return [
            'root' => "$paths->public/$path",
            'visibility' => 'public',
            'directory_visibility' => 'public',
            'permissions' => ['file' => ['public' => 0644], 'dir' => ['public' => 0755]],
            'url' => empty($config['cdnUrl']) ? $url->to('forum')->path($path) : rtrim($config['cdnUrl'], '/').'/'.$path,
        ];
    });
}
if (!empty($config['disk_s3_config'])) {
    $filesystem->driver('disk_s3', DiskS3Driver::class);
}
if (!empty($config['redisConfig'])) {
    $filesystem->driver('disk_redis', DiskRedisDriver::class);
}

$backendExtenders = [
    (new Extend\ServiceProvider())->register(Flarum0x\Core\SiteServiceProvider::class),
    (new Extend\ServiceProvider())->register(Flarum0x\Asset\AssetSyncServiceProvider::class),
    (new Extend\Console())->command(Flarum0x\Asset\CompensateAssetSyncCommand::class)
        ->schedule(Flarum0x\Asset\CompensateAssetSyncCommand::class, static function (ScheduledEvent $event): void { $event->everyMinute(); }),
    $filesystem,
    empty($config['redisConfig']) ? null : new FoF\Redis\Extend\Redis($config['redisConfig']),
    (new Extend\ServiceProvider())->register(Flarum0x\Security\AvatarServiceProvider::class),
    (new Extend\ServiceProvider())->register(Flarum0x\Feature\Upload\UploadServiceProvider::class),
    (new Extend\Event())->listen(Saving::class, GenerateCustomSlugWhenSaving::class),
    (new Extend\ThrottleApi())->set('preventDuplicate', static function (ServerRequestInterface $request): ?bool {
        if (!in_array($request->getAttribute('routeName'), ['discussions.create', 'posts.create'], true)) {
            return null;
        }
        $actor = RequestUtil::getActor($request);
        $content = Arr::get($request->getParsedBody(), 'data.attributes.content');
        if (!$actor->id || !is_string($content)) {
            return null;
        }
        $latestComment = CommentPost::where('user_id', $actor->id)
            ->where('type', 'comment')
            ->where('created_at', '>=', new DateTimeImmutable('-10 minutes'))
            ->latest('id')->first();

        return $latestComment && $latestComment->content === $content ? true : null;
    }),
    (new Extend\ApiResource(\Flarum\Api\Resource\AccessTokenResource::class))
        ->field('lastIpAddress', static fn (\Flarum\Api\Schema\Str $field) => $field->get(
            static function (\Flarum\Http\AccessToken $token): ?string {
                $raw = $token->last_ip_address;
                if (!is_string($raw)) {
                    return null;
                }
                $raw = trim($raw);
                if ($raw === '') {
                    return '';
                }

                return trim(explode(',', $raw, 2)[0]);
            }
        )),
    (new FoF\Sitemap\Extend\Sitemap())->removeResource(FoF\Sitemap\Resources\User::class),
    (new Extend\Formatter())->render(\Flarum0x\Extend\LegacyXml::class)->render(FormatImgs::class)->configure(ConfigureImgs::class)->configure(\Flarum0x\Asset\ConfigureHighlightJs::class),
];

$frontendExtenders = require __DIR__.'/resources/extend.php';

return array_values(array_filter(array_merge($backendExtenders, $frontendExtenders)));
