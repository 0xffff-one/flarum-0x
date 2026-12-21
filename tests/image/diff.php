<?php

declare(strict_types=1);

use Flarum\Api\Client;
use Flarum\Post\Event\Revised;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\User\User;
use TheTurk\Diff\Models\Diff;

// Run only on the disposable smoke database. Exercise the registered API routes.
$c = (require 'site.php')->bootApp()->getContainer();
$db = $c->make('db')->connection();
$admin = User::findOrFail(1);
$api = $c->make(Client::class)->withActor($admin)->withoutErrorHandling();
$failures = [];
$check = static function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
    if (!$ok) {
        $failures[] = $label;
    }
};
$db->beginTransaction();
try {
    $db->table('group_permission')->insertOrIgnore(['group_id' => 3, 'permission' => 'selfDeleteEditHistory']);
    $member = static function (string $name) use ($db): User {
        $id = $db->table('users')->insertGetId([
            'username' => $name, 'email' => $name.'@example.invalid', 'password' => 'disabled',
            'joined_at' => \Carbon\Carbon::now(), 'is_email_confirmed' => 1,
        ]);

        return User::findOrFail($id);
    };
    $owner = $member('DiffOwner');
    $other = $member('DiffOther');
    $discussion = $db->table('discussions')->insertGetId([
        'title' => 'History', 'slug' => 'history', 'created_at' => \Carbon\Carbon::now(), 'user_id' => $owner->id,
        'is_private' => false, 'is_approved' => true, 'allocated_number' => 1,
    ]);
    $id = $db->table('posts')->insertGetId([
        'discussion_id' => $discussion, 'number' => 1, 'type' => 'comment', 'user_id' => $owner->id,
        'content' => '<t>Original</t>', 'created_at' => \Carbon\Carbon::now(), 'is_private' => false, 'is_approved' => true,
    ]);
    $db->table('discussions')->where('id', $discussion)->update(['first_post_id' => $id, 'last_post_id' => $id]);
    for ($i = 1; $i <= 11; ++$i) {
        $response = $api->withBody(['data' => [
            'type' => 'posts', 'id' => (string) $id, 'attributes' => ['content' => "Revision **$i**"],
        ]])->patch("/posts/$id");
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Fixture edit failed');
        }
    }
    $revision = static fn (int $n) => Diff::where('post_id', $id)->where('revision', $n)->firstOrFail();
    $list = static fn ($query) => json_decode((string) $api->withQueryParams($query)->get('/diff')->getBody(), true, 512, JSON_THROW_ON_ERROR);
    $numbers = static fn ($page) => array_column(array_column($page['data'], 'attributes'), 'revision');
    $db->table('users')->where('id', $admin->id)->update(['avatar_url' => 'diff-avatar.webp']);
    $first = $list(['id' => $id]);
    $includedUsers = [];
    foreach ($first['included'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'users') {
            $includedUsers[$item['id']] = $item['attributes'] ?? [];
        }
    }
    $resolvedAdmin = User::findOrFail($admin->id);
    $adminAttrs = $includedUsers[(string) $admin->id] ?? [];
    $check(($adminAttrs['avatarUrl'] ?? null) === $resolvedAdmin->avatar_url
        && str_contains((string) ($adminAttrs['avatarUrl'] ?? ''), '://')
        && str_ends_with((string) ($adminAttrs['avatarUrl'] ?? ''), '/diff-avatar.webp')
        && ($adminAttrs['displayName'] ?? null) === $resolvedAdmin->display_name
        && ($adminAttrs['slug'] ?? '') !== '', 'included users resolve avatar URLs and display attributes');
    $next = $first['links']['next'] ?? '';
    parse_str((string) parse_url($next, PHP_URL_QUERY), $query);
    $second = $list($query ?: ['id' => $id, 'page' => ['offset' => 10]]);
    $check($numbers($first) === range(11, 2) && $numbers($second) === [1, 0]
        && str_ends_with((string) parse_url($next, PHP_URL_PATH), '/api/diff')
        && (int) ($query['id'] ?? 0) === $id && (int) ($query['page']['offset'] ?? 0) === 10
        && isset($first['links']['first'], $second['links']['prev'])
        && !isset($first['links']['prev'], $second['links']['next'])
        && $first['meta']['moreResults'] && !$second['meta']['moreResults'], 'pagination 10 + 2');

    $events = [];
    foreach ([Saving::class, Revised::class] as $type) {
        $c->make('events')->listen($type, static function ($event) use (&$events, $id) {
            if ($event->post->id === $id) {
                $events[] = get_class($event);
            }
        });
    }
    $target = $revision(0);
    $response = $api->post('/diff/'.$target->id);
    $marker = Diff::where('post_id', $id)->where('revision', 12)->first();
    $check($response->getStatusCode() === 200 && Post::findOrFail($id)->content === 'Original'
        && $events === [Saving::class, Revised::class] && $revision(11)->content === 'Revision **11**'
        && $marker && $marker->content === null && $marker->actor_id === $admin->id
        && $target->refresh()->rollbacked_to === $marker->id && $target->rollbacked_user_id === $admin->id
        && $target->rollbacked_at !== null, 'rollback preserves source, events and marker');

    $edited = $revision(1);
    $check($edited->actor_id !== $owner->id && $owner->can('selfDeleteEditHistory')
        && !$owner->can('deleteEditHistory') && !$other->can('deleteEditHistory'), 'author-only permission fixture');
    $edited->actor_id = $other->id;
    $edited->save();
    $check($api->withActor($other)->delete('/diff/'.$edited->id)->getStatusCode() === 403
        && $edited->refresh()->deleted_at === null, 'non-owner revision editor denied');
    $check($api->withActor($owner)->delete('/diff/'.$edited->id)->getStatusCode() === 204
        && $edited->refresh()->deleted_user_id === $owner->id && $edited->content === null, 'owner deletes another editor revision');

    // Simulate a listener veto after core has saved the edit and PostActions has run.
    $veto = $revision(2);
    $c->make('events')->listen('eloquent.saving: '.Diff::class, static function (Diff $row) use ($veto) {
        if ($row->id === $veto->id && $row->rollbacked_to !== null) {
            return false;
        }
    });
    $aborted = false;
    try {
        $api->post('/diff/'.$veto->id);
    } catch (RuntimeException $e) {
        $aborted = $e->getMessage() === 'Could not record the rollback marker';
    }
    $check($aborted && Post::findOrFail($id)->content === 'Original'
        && $revision(12)->content === null && $veto->refresh()->rollbacked_to === null
        && Diff::where('post_id', $id)->count() === 13, 'veto rolls back post, tail and marker');

    // Even if the listener appends a marker, a failed snapshot must not lose the old source.
    $c->make('events')->listen('eloquent.saving: '.Diff::class, static function (Diff $row) use ($id) {
        if ($row->post_id === $id && $row->revision === 12) {
            return false;
        }
    });
    $aborted = false;
    try {
        $api->post('/diff/'.$revision(3)->id);
    } catch (RuntimeException $e) {
        $aborted = $e->getMessage() === 'Rollback did not preserve the previous revision';
    }
    $check($aborted && Post::findOrFail($id)->content === 'Original'
        && $revision(12)->content === null && Diff::where('post_id', $id)->count() === 13,
        'vetoed snapshot cannot silently discard the previous source');
} finally {
    $db->rollBack();
}
if ($failures) {
    throw new RuntimeException(implode(', ', $failures));
}
