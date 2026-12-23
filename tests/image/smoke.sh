#!/usr/bin/env bash
# Local images only. Never attach a site volume or publish ports.
set -euo pipefail
image=$(docker image inspect --format '{{.Id}}' "${1:?local image required}")
docker run --rm -i --network none "$image" sh -ec "cd vendor && sha256sum -c -" < "$(dirname "$0")/upstream-notifications.sha256"
docker run --rm -i --network none "$image" sh -ec "cd vendor && sha256sum -c -" < "$(dirname "$0")/upstream-media.sha256"
name=forum-test-$(openssl rand -hex 8)
db=$name-db
secret=$(openssl rand -hex 24)
cleanup() {
    docker rm -fv "$name" "$db" >/dev/null 2>&1 || true
    docker volume rm "$name" >/dev/null
    docker network rm "$name" >/dev/null
}
docker network create --internal "$name" >/dev/null
docker volume create "$name" >/dev/null
trap cleanup EXIT
docker run --pull never -d --network "$name" --name "$db" --network-alias mysql \
    -e MYSQL_RANDOM_ROOT_PASSWORD=yes -e MYSQL_DATABASE=forum -e MYSQL_USER=forum \
    -e MYSQL_PASSWORD="$secret" mysql:8.4 >/dev/null
sql() {
    docker exec -e MYSQL_PWD="$secret" "$db" mysql -h127.0.0.1 -uforum -NBr forum -e "$1"
}
for i in {1..60}; do
    if sql 'select 1' >/dev/null 2>&1; then break; fi
    sleep 1
done
sql 'select version()'
args=(--network "$name" -v "$name:/data")
legacy=${2:-}
installer=$image
if [[ -n $legacy ]]; then installer=$(docker image inspect --format "{{.Id}}" "$legacy"); fi
# The installer needs write access to the base directory. Use a disposable layer.
docker run --rm -i "${args[@]}" --entrypoint sh "$installer" -ec '
    umask 027
    mkdir -p /data/flarum/assets/avatars
    test -d public/assets || ln -s /data/flarum/assets public/assets
    for dir in cache formatter less locale logs sessions tmp views; do
        mkdir -p /data/flarum/storage/$dir
    done
    tee /tmp/setup.json >/dev/null
    php -d error_reporting=8191 flarum install --file /tmp/setup.json --config config.php
    # A real forumConfig prefix exercises the S3 adapter.
    php -r '\''$cfg = require "config.php"; $cfg["fof_upload_prefix"] = "forum-test"; file_put_contents("config.php", "<?php return ".var_export($cfg,true).";");'\''
    chgrp www-data /data/flarum /data/flarum/config.php
    chown -R www-data:www-data /data/flarum/storage /data/flarum/assets
' <<JSON
{"debug":false,"baseUrl":"http://127.0.0.1","databaseConfiguration":{"driver":"mysql","host":"mysql","port":3306,"database":"forum","username":"forum","password":"$secret","prefix":"test_"},"adminUser":{"username":"TestAdmin","password":"$(openssl rand -hex 16)","email":"admin@example.invalid"},"settings":{"default_locale":"en","forum_title":"Synthetic Forum","mail_driver":"log"},"extensions":"flarum-lang-english,flarum-flags,flarum-approval"}
JSON
docker run -d --name "$name" "${args[@]}" -u www-data "$image" sleep 900 >/dev/null
site() { docker exec "$name" /start-app.sh "$@"; }
reject() {
    local expected=$1 result
    shift
    if result=$("$@" 2>&1); then echo "Expected rejection: $expected" >&2; exit 1; fi
    grep -Fq "$expected" <<< "$result" || { echo "$result" >&2; exit 1; }
    echo "Rejected: $expected"
}
if [[ -n $legacy ]]; then
    source "$(dirname "$0")/upgrade.sh"
else
    site site-migrate --offline --fresh
    site site-migrate --offline --fresh
fi
[[ $(sql "select count(*) from test_site_migrations where status='done' and completed_at is not null and length(checksum)=64") == 2 ]]
[[ $(sql "select count(*) from test_migrations where migration like '%allocate_post_numbers%' or migration like '%first_post_approval_counted%'") == 0 ]]
[[ $(sql "select count(*) from information_schema.triggers where trigger_schema=database()") == 0 ]]
[[ $(sql "select count(*) from information_schema.columns where table_schema=database() and
     ((table_name='test_discussions' and column_name='allocated_number') or
      (table_name='test_posts' and column_name='first_post_approval_counted'))") == 2 ]]
echo 'Both site columns and ledger verified, no vendor migration records or triggers'
docker rm -f "$name" >/dev/null
docker run --rm "${args[@]}" -u www-data "$image" php -r '
    $container = (require "site.php")->bootApp()->getContainer();
    $manager = $container->make(Flarum\Extension\ExtensionManager::class);
    foreach (["fof-sitemap", "fof-first-post-approval", "fof-upload", "fof-oauth", "hikarilan-passkey-login", "the-turk-diff", "the-turk-mathren"] as $id) {
        $manager->enable($id);
    }'
if [[ -n $legacy ]]; then
    docker run -d --name "$name" "${args[@]}" -u www-data "$image" sleep 300 >/dev/null
    site site-check
    sql "update test_site_migrations set status='running',completed_at=null where stage='post'"
    for role in app queue scheduler; do
        reject 'Incomplete site migration' timeout 20 docker exec "$name" /start-app.sh "$role"
    done
    site site-migrate --offline
    site site-check
    sql "update test_site_migrations set checksum=repeat(0,64) where stage='pre-core'"
    reject "Invalid site migration record" site site-check
    sql "delete from test_site_migrations where stage='pre-core'"
    reject 'No trusted post number' site site-migrate --offline
    reject 'Fresh mode requires' site site-migrate --offline --fresh
    echo 'Upgrade recovery and startup gates passed'
    exit 0
fi
docker run -d --name "$name" "${args[@]}" "$image" >/dev/null
app() { docker exec -u www-data "$name" "$@"; }
app sh -ec 'test ! -w config.php && test ! -w vendor && test -w public/assets && test -w /data/flarum/storage'
app curl --retry 6 --retry-delay 1 --retry-connrefused -fsS http://127.0.0.1/ -o /dev/null
app curl -fsS http://127.0.0.1/api | jq -e '.data.attributes.title == "Synthetic Forum"'
app php flarum info
app /start-app.sh publish-assets
app curl -fsS http://127.0.0.1/assets/xslt-polyfill/xslt-polyfill.min.js | cmp - <(app cat vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js)
app curl -fsS http://127.0.0.1/ | grep -q "/assets/xslt-polyfill/xslt-polyfill.min.js?v="

token=$(openssl rand -hex 24)
sql "insert into test_api_keys (\`key\`,user_id,created_at) values ('$token',1,now())"
post() {
    local status
    status=$(app curl -sS -o /dev/null -w '%{http_code}' -H "Authorization: Token $token" \
        -H 'Content-Type: application/json' --data "$2" "http://127.0.0.1/api/$1")
    [[ $status == 201 ]] || { echo "$1 failed: HTTP $status" >&2; return 1; }
}
parallel_four() {
    local jobs=() i pid
    for i in {1..4}; do "$1" "$i" & jobs+=("$!"); done
    for pid in "${jobs[@]}"; do wait "$pid"; done
}
reply() {
    post posts "{\"data\":{\"type\":\"posts\",\"attributes\":{\"content\":\"Reply $1\"},\"relationships\":{\"discussion\":{\"data\":{\"type\":\"discussions\",\"id\":\"1\"}}}}}"
}
post discussions '{"data":{"type":"discussions","attributes":{"title":"Smoke topic","content":"First post"}}}'
# Simulate Supervisor starting the three roles under a briefly held lock.
startup_check() { app /start-app.sh site-check; }
lock="sha2('site-migrate:forum',256)"
sql "select get_lock($lock,0), sleep(3)" >/dev/null &
holder=$!
for i in {1..50}; do
    [[ $(sql "select is_free_lock($lock)") == 0 ]] && break
    sleep 0.1
done
[[ $(sql "select is_free_lock($lock)") == 0 ]]
for round in {1..3}; do parallel_four startup_check; done
wait "$holder"
echo '12 concurrent startup checks passed including short lock contention'
parallel_four reply
[[ $(sql 'select group_concat(number order by number) from test_posts where discussion_id=1') == 1,2,3,4,5 ]]
[[ $(sql 'select allocated_number from test_discussions where id=1') == 5 ]]
[[ $(sql "select count(*) from information_schema.columns where table_schema=database() and table_name='test_discussions' and column_name='allocated_number'") == 1 ]]
[[ $(sql "select count(*) from information_schema.triggers where trigger_schema=database() and event_object_table='test_posts'") == 0 ]]
echo 'Four concurrent replies: numbers 2–5'
docker exec -i -u www-data "$name" php < "$(dirname "$0")/posting-veto.php"
approve() {
    app php -r '
        $c = (require "site.php")->bootApp()->getContainer();
        $post = Flarum\Post\Post::where("discussion_id", 1)->where("number", $argv[1])->firstOrFail();
        $c->make("events")->dispatch(new Flarum\Approval\Event\PostWasApproved($post, $post->user));' "$number"
}
count_approved() { sql 'select first_post_approval_count from test_users where id=1'; }
before=$(count_approved)
number=2
parallel_four approve
approve
[[ $(count_approved) == $((before+1)) ]]
[[ $(sql 'select first_post_approval_counted from test_posts where discussion_id=1 and number=2') == 1 ]]
number=3
sql 'update test_posts set hidden_at=now() where discussion_id=1 and number=3'
approve
[[ $(count_approved) == $((before+1)) ]]
[[ $(sql 'select first_post_approval_counted is null from test_posts where discussion_id=1 and number=3') == 1 ]]
sql 'update test_posts set hidden_at=null where discussion_id=1 and number=3;
     update test_users set first_post_approval_count=255 where id=1'
approve
[[ $(count_approved) == 255 ]]
[[ $(sql 'select first_post_approval_counted from test_posts where discussion_id=1 and number=3') == 1 ]]
sql "update test_users set first_post_approval_count=$((before+1)) where id=1"
echo 'PostWasApproved: four concurrent dispatches and replay counted once, hidden skipped, cap 255'
sql "replace into test_settings (\`key\`,value) values ('fof-oauth.disable_avatars','0')"
app /start-app.sh site-check
# Run only inside the disposable, non-published container.
docker cp "$(dirname "$0")/media-sink.php" "$name:/tmp/media-sink.php"
docker exec -d -u www-data "$name" php -S 127.0.0.1:18765 /tmp/media-sink.php
app curl -fsS --retry 5 --retry-connrefused --retry-delay 1 http://127.0.0.1:18765/control
[[ $(app cat /tmp/media-requests) == 'GET /control 0' ]]
docker exec -i -u www-data "$name" php -d disable_functions=dns_get_record,gethostbynamel < "$(dirname "$0")/avatar.php"
docker exec -i -u www-data "$name" php < "$(dirname "$0")/upload.php"

# The default profile threshold is strictly greater than five comments.
reply 5
reply 6
[[ $(sql "select comment_count from test_users where id=1") -gt 5 ]]
docker exec -i -u www-data "$name" php < "$(dirname "$0")/legacy.php"
reply 7
[[ $(sql "select max(number) from test_posts where discussion_id=1") == 13 ]]
echo 'Checking /sitemap.xml'
xml=$(app curl -fsS http://127.0.0.1/sitemap.xml)
if [[ "$xml" == *'<sitemapindex'* ]]; then
    sets=$(grep -oE '/sitemap-[0-9]+[.]xml' <<< "$xml" | sort -u)
    xml=''
    for set in $sets; do
        echo "Checking $set"
        xml+=$(app curl -fsS "http://127.0.0.1$set")
    done
fi
[[ "$xml" == *'/d/1'* && "$xml" != *'/u/'* ]]
echo 'Sitemap includes the discussion and excludes profiles'
app sh -ec 'grep -l flarum0x-site-fancybox public/assets/forum*.js >/dev/null'
echo 'Site initializer delivered'

# First unread notification across a deleted tail, followed by a contiguous post.
app php -r '(require "site.php")->bootApp()->getContainer()->make(Flarum\Extension\ExtensionManager::class)->enable("flarum-subscriptions");'
sql "replace into test_settings (\`key\`,value) values ('mail_from','noreply@example.invalid');
insert into test_users (id,username,email,password,is_email_confirmed,joined_at)
values (90,'Follower','follower@example.invalid','disabled',1,now()),
       (91,'Behind','behind@example.invalid','disabled',1,now()),
       (92,'Inside','inside@example.invalid','disabled',1,now()),
       (93,'Ahead','ahead@example.invalid','disabled',1,now());
update test_discussions set allocated_number=102 where id=1"
reply 103
sql "insert into test_discussion_user (user_id,discussion_id,subscription,last_read_post_number,last_read_at)
values (90,1,'follow',103,now()),(91,1,'follow',102,now()),
       (92,1,'follow',105,now()),(93,1,'follow',107,now());
update test_discussions set allocated_number=106 where id=1"
alerts() {
    sql "select count(*) from test_notifications where user_id=90 and type='newPost' and subject_id=1 and is_deleted=0 and read_at is null"
}
reply 107
echo "Unread after gap: $(alerts)"
[[ $(sql "select group_concat(user_id order by user_id) from test_notifications where subject_id=1 and type='newPost' and user_id between 90 and 93 and is_deleted=0") == 90,92 ]]
[[ $(alerts) == 1 ]]
reply 108
[[ $(alerts) == 1 ]]
sql "update test_notifications set read_at=now() where user_id=90;
update test_discussion_user set last_read_post_number=108 where user_id=90"
reply 109
[[ $(alerts) == 1 ]]
echo 'First unread, duplicate suppression and contiguous reply passed'

# Isolated network, no TLS listener on loopback.
sql "replace into test_settings (\`key\`,value) values
('flarum-pusher.app_key','test'),('flarum-pusher.app_secret','isolated'),
('flarum-pusher.app_id','1234'),('flarum-pusher.server_hostname','127.0.0.1')"
app php -r '(require "site.php")->bootApp()->getContainer()->make(Flarum\Extension\ExtensionManager::class)->enable("flarum-pusher");'
post discussions '{"data":{"type":"discussions","attributes":{"title":"Offline broadcast","content":"Committed topic"}}}'
[[ $(sql "select count(*) from test_discussions where title='Offline broadcast' and first_post_id is not null") == 1 ]]
sql "update test_notifications set read_at=now() where user_id=90;
update test_discussion_user set last_read_post_number=109 where user_id=90"
reply 110
[[ $(alerts) == 1 ]]
[[ $(sql 'select count(*) from test_posts where discussion_id=1 and number=110') == 1 ]]
[[ $(app grep -Fc "Pusher delivery failed: Pusher\\ApiErrorException" /data/flarum/storage/logs/fpm.log) -ge 3 ]]
echo 'Pusher outage: topic, reply and in-app notification committed'
docker exec -i -u www-data "$name" php < "$(dirname "$0")/broadcast.php"
docker exec -i -u www-data "$name" php < "$(dirname "$0")/subscriptions.php"
# Only the disposable volume is changed here. Start a new CLI process after switching drivers.
docker exec "$name" php -r '
    $config = require "config.php";
    $config["redisConfig"] = ["host"=>"127.0.0.1", "port"=>6379, "database"=>0, "prefix"=>"isolated:"];
    file_put_contents("config.php", "<?php return ".var_export($config,true).";");
'
app php flarum info | grep -Ei 'queue driver|session driver'
# A queued provider avatar predating the policy must complete without egress.
requests=$(app cat /tmp/media-requests)
app php -r '
    $c = (require "site.php")->bootApp()->getContainer();
    $c->make(Illuminate\Contracts\Queue\Queue::class)->push(
        new FoF\OAuth\Jobs\ApplyProviderAvatar(1, "http://127.0.0.1:18765/avatar.png"), "", "avatar-test"
    );'
app php flarum queue:work --queue=avatar-test --once --tries=1 --timeout=30 --verbose | grep 'ApplyProviderAvatar.*DONE'
[[ $(app cat /tmp/media-requests) == "$requests" ]]
[[ $(sql 'select avatar_url is null from test_users where id=1') == 1 ]]
echo 'Redis provider avatar job consumed without HTTP'
# The upstream Pusher job must reach Redis only after commit, then remain retryable.
app php -r '
    $c = (require "site.php")->bootApp()->getContainer();
    $c->make("queue.routes")->set(Flarum\Pusher\SendPusherNotificationsJob::class, "push-test");
    $q = $c->make(Illuminate\Contracts\Queue\Queue::class);
    $post = Flarum\Post\CommentPost::where("discussion_id", 1)->where("number", 110)->firstOrFail();
    $driver = Flarum\Notification\NotificationSyncer::getNotificationDrivers()["pusher"];
    $db = $post->getConnection();
    foreach ([false, true] as $commit) {
        $db->beginTransaction();
        $driver->send(new Flarum\Subscriptions\Notification\NewPostBlueprint($post), [Flarum\User\User::findOrFail(90)]);
        if ($q->size("push-test") !== 0) exit(1);
        $commit ? $db->commit() : $db->rollBack();
    }
    if ($q->size("push-test") !== 1) exit(1);'
app php flarum queue:work --queue=push-test --once --tries=2 --backoff=0 --timeout=30 > /dev/null
app php -r '
    $c = (require "site.php")->bootApp()->getContainer();
    $job = $c->make(Illuminate\Contracts\Queue\Queue::class)->pop("push-test");
    if (!$job || $job->attempts() !== 2 || $job->resolveName() !== Flarum\Pusher\SendPusherNotificationsJob::class) exit(1);
    $job->delete();'
echo 'Redis Pusher rollback, commit and second attempt verified'
app php -r '(require "site.php")->bootApp()->getContainer()->make(Flarum\Extension\ExtensionManager::class)->disable("flarum-pusher");'
app php -r '
    $container = (require "site.php")->bootApp()->getContainer();
    $cache = $container->make(Illuminate\Contracts\Cache\Repository::class);
    $queue = $container->make(Illuminate\Contracts\Queue\Queue::class);
    echo get_class($cache->getStore())," ",get_class($queue->getDriver()),PHP_EOL;
    if (!$cache->getStore() instanceof Illuminate\Cache\RedisStore || !$queue->getDriver() instanceof Illuminate\Queue\RedisQueue) exit(1);
    $cache->put("site-test", "ok", 60);
    if ($cache->get("site-test") !== "ok") exit(1);
    $queue->pushRaw(json_encode(["id"=>"test","attempts"=>0,"job"=>"noop"]), "probe");
    if ($queue->size("probe") !== 1) exit(1);
    echo "Redis cache and isolated queue passed",PHP_EOL;
'

# The disposable cache DB must retain unrelated keys across both release steps.
app redis-cli set release-sentinel "$name" | grep -qx OK
flush_stats() { app redis-cli info commandstats | sed -n '/^cmdstat_flush/p'; }
flush_before=$(flush_stats)
locale_mode=$(app stat -c %a /data/flarum/storage/locale)
app /start-app.sh publish-assets
[[ $(app redis-cli get release-sentinel) == "$name" ]]
revisions() { sql "select file,revision from test_asset_revisions where file like 'js/%' order by file"; }
before=$(revisions)
[[ -n $before ]]
app rm -r public/assets/js
[[ $(revisions) == "$before" ]]
app /start-app.sh recompile-assets
[[ $(revisions) == "$before" ]]
[[ $(app redis-cli get release-sentinel) == "$name" ]]
[[ $(flush_stats) == "$flush_before" ]]
[[ $(app stat -c %a /data/flarum/storage/locale) == "$locale_mode" ]]
app curl -fsS http://127.0.0.1/ -o /dev/null
app sh -ec '
    cd public/assets
    for dir in $(find js -type d); do test "$(stat -c %a "$dir")" = 755; done
    for file in forum.js $(find js -name "*.js"); do
        test -s "$file"
        test "$(stat -c %a "$file")" = 644
        test "$(curl -sS -o /dev/null -w "%{http_code}" "http://127.0.0.1/assets/$file")" = 200
    done
    test "$(curl -sS -o /dev/null -w "%{http_code}" "http://127.0.0.1/assets/xslt-polyfill/xslt-polyfill.min.js")" = 200
    echo "Nginx served forum.js, XSLT and $(find js -name "*.js" | wc -l) rebuilt chunks"
'
docker exec -i -u www-data "$name" sh -ec 'while read -r file revision; do test -s "public/assets/${file%.js}.${revision}.js"; done' <<< "$before"
echo 'Redis sentinel, flush counters and DB revisions preserved'

# Force the FPM worker to create directories, independent of CLI publication.
app rm -r public/assets/js
app php -r '
    $c = (require "site.php")->bootApp()->getContainer();
    foreach ($c->make(Flarum\Frontend\AssetManager::class)->all() as $assets) {
        $c->make(Flarum\Settings\SettingsRepositoryInterface::class)->set("assets_dirty.".$assets->getName(), 1);
    }'
app curl -fsS http://127.0.0.1/ -o /dev/null
app sh -ec '
    cd public/assets
    test "$(stat -c %a:%U js)" = 755:www-data
    chunk=$(find js -name "*.js" | head -1)
    test "$(stat -c %a:%U "$chunk")" = 644:www-data
    curl -fsS "http://127.0.0.1/assets/$chunk" | cmp - "$chunk"
'

app php -r 'imagepng(imagecreatetruecolor(128, 128), "/tmp/avatar.png");'
[[ $(app curl -fsS -H "Authorization: Token $token" -F avatar=@/tmp/avatar.png http://127.0.0.1/api/users/1/avatar -o /dev/null -w "%{http_code}") == 200 ]]
app sh -ec '
    cd public/assets
    test "$(stat -c %a avatars)" = 755
    avatar=$(find avatars -name "*.webp" | head -1)
    test "$(stat -c %a:%U "$avatar")" = 644:www-data
    curl -fsS "http://127.0.0.1/assets/$avatar" | cmp - "$avatar"
'
echo 'Avatar POST 200, FPM generated public chunks and avatar readable by Nginx'

# Distinct authors avoid serializing on the actor lock before tags are attached.
app php -r '(require "site.php")->bootApp()->getContainer()->make(Flarum\Extension\ExtensionManager::class)->enable("flarum-tags");'
tag=$(sql 'select id from test_tags where parent_id is null and position is not null order by position limit 1')
[[ $tag =~ ^[0-9]+$ ]]
initial=$(sql "select discussion_count from test_tags where id=$tag")
declare -a author_keys
for actor in {2..5}; do
    author_keys[$actor]=$(openssl rand -hex 24)
    sql "insert into test_users (id,username,email,password,is_email_confirmed,joined_at)
          values ($actor,'Writer$actor','writer$actor@example.invalid','disabled',1,now());
         insert into test_group_user (user_id,group_id) values ($actor,1);
         insert into test_api_keys (\`key\`,user_id,created_at) values ('${author_keys[$actor]}',$actor,now())"
done
open_topic() {
    local token=${author_keys[$(($1+1))]}
    post discussions "$(jq -cn --arg tag "$tag" --arg n "$round-$1" \
        '{data:{type:"discussions",attributes:{title:("Tagged "+$n),content:("Test "+$n)},relationships:{tags:{data:[{type:"tags",id:$tag}]}}}}')"
}
for round in 1 2 3; do parallel_four open_topic; done
[[ $(sql "select discussion_count from test_tags where id=$tag") == $((initial+12)) ]]
[[ $(sql "select count(distinct d.id) from test_discussions d
           join test_posts p on p.id=d.first_post_id and p.discussion_id=d.id
           join test_discussion_tag dt on dt.discussion_id=d.id
           where dt.tag_id=$tag and p.number=1 and d.allocated_number=1 and d.user_id between 2 and 5") == 12 ]]
echo 'Concurrent tagged discussions: 12 topics, first posts and tag count verified'

# Rehydrate a delayed job after later replies have advanced the discussion.
sql "insert into test_users (id,username,email,password,is_email_confirmed,joined_at)
     values (94,'Queued','queued@example.invalid','disabled',1,now());
     insert into test_discussion_user (user_id,discussion_id,subscription,last_read_post_number,last_read_at)
     values (94,1,'follow',105,now())"
app php -r '
    $c = (require "site.php")->bootApp()->getContainer();
    $post = Flarum\Post\CommentPost::where("discussion_id", 1)->where("number", 107)->firstOrFail();
    $queue = $c->make(Illuminate\Contracts\Queue\Queue::class);
    $c->make("queue.routes")->set(Flarum\Subscriptions\Job\SendReplyNotification::class, "notify-test");
    $post->discussion->last_post_number = 107;
    $c->make(Flarum\Subscriptions\Listener\SendNotificationWhenReplyIsPosted::class)->handle(new Flarum\Post\Event\Posted($post));
    if ($queue->size("notify-test") !== 1) exit(1);'
queued_alerts() {
    sql "select count(*) from test_notifications where user_id=94 and type='newPost' and subject_id=1 and is_deleted=0 and json_extract(data,'$.postNumber')=107"
}
[[ $(queued_alerts) == 0 ]]
app php flarum queue:work --queue=notify-test --once --tries=1 --timeout=30 --verbose
# The subscription job enqueues the alert on the normal queue.
app php flarum queue:work --stop-when-empty --max-jobs=100 --sleep=0 --tries=1 --timeout=30 --verbose
[[ $(queued_alerts) == 1 ]]
[[ $(sql "select count(*) from test_notifications where user_id=90 and type='newPost' and subject_id=1 and is_deleted=0 and read_at is not null and json_extract(data,'$.postNumber')=107") == 1 ]]
echo "Redis delayed gap notification delivered, earlier read alert preserved"

docker exec -i -u www-data "$name" php < "$(dirname "$0")/diff.php"
# ASSET-01: enable flarum-emoji and flarum-bbcode, verify zero jsdelivr CDN defaults.
app php -r '$m=(require "site.php")->bootApp()->getContainer()->make(Flarum\Extension\ExtensionManager::class); $m->enable("flarum-emoji"); $m->enable("flarum-bbcode");'
[[ $(app php -r '$c=(require "site.php")->bootApp()->getContainer(); echo $c->make(Flarum\Settings\SettingsRepositoryInterface::class)->get("flarum-emoji.cdn");') == https://cdnjs.cloudflare.com/ajax/libs/twemoji/17.0.2/ ]]
code_html=$(app php -r '$c=(require "site.php")->bootApp()->getContainer(); $f=$c->make(Flarum\Formatter\Formatter::class); $f->flush(); echo $f->render($f->parse("[code=php]echo 1;[/code]"));')
[[ "$code_html" == *"/assets/hljs-loader/loader.min.js"* && "$code_html" == *"https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.0/"* && "$code_html" != *"jsdelivr"* ]]
echo "ASSET-01: flarum-emoji and hljs-loader CDN overrides verified, zero jsdelivr"

# Verify www-data provisions missing storage/sitemaps on existing volumes and builds cached sitemaps.
app rm -rf /data/flarum/storage/sitemaps
app /start-app.sh site-check
app php -r '$s=(require "site.php")->bootApp()->getContainer()->make(Flarum\Settings\SettingsRepositoryInterface::class); $s->set("fof-sitemap.mode", "cache");'
app php flarum fof:sitemap:build
app test -s public/sitemaps/sitemap.xml
[[ $(app curl -fsS -o /dev/null -w "%{http_code}" http://127.0.0.1/sitemap.xml) == 200 ]]
echo "Sitemap cache mode and writable public/sitemaps symlink verified"

# Verify disk_redis driver for flarum-sitemaps (unit + real fof:sitemap:build E2E with zero local XML writes).
docker exec -i -u www-data "$name" php < tests/site-php/sitemaps-disk-redis.php
docker exec "$name" php -r '$p="/data/flarum/config.php"; $c=require $p; $c["disk_driver"]=["flarum-sitemaps"=>"disk_redis"]; file_put_contents($p, "<?php return ".var_export($c, true).";");'
docker exec "$name" sh -ec 'kill -USR2 $(cat /run/php-fpm.pid 2>/dev/null || pgrep -o php-fpm)'
app sh -ec 'rm -f /data/flarum/storage/sitemaps/*.xml'
app php flarum fof:sitemap:build
app sh -ec 'test -z "$(ls -A /data/flarum/storage/sitemaps/*.xml 2>/dev/null || true)"'
app curl -fsS http://127.0.0.1/sitemap.xml | grep -q '<sitemapindex'
app curl -fsS http://127.0.0.1/sitemap-0.xml | grep -q '<urlset'
docker exec "$name" php -r '$p="/data/flarum/config.php"; $c=require $p; unset($c["disk_driver"]); file_put_contents($p, "<?php return ".var_export($c, true).";");'
docker exec "$name" sh -ec 'kill -USR2 $(cat /run/php-fpm.pid 2>/dev/null || pgrep -o php-fpm)'
echo "SEC-03: flarum-sitemaps disk_redis E2E verified with zero local XML files"

# Verify Apple Web Clip meta tags and OAuth LogInButtons layout CSS.
app php -r '$s=(require "site.php")->bootApp()->getContainer()->make(Flarum\Settings\SettingsRepositoryInterface::class); $s->set("forum_short_name", "");'
home_html=$(app curl -fsS http://127.0.0.1/)
[[ "$home_html" == *'<meta name="apple-mobile-web-app-capable" content="yes">'* ]]
[[ $(grep -o 'name="apple-mobile-web-app-capable"' <<< "$home_html" | wc -l) == 1 ]]
[[ "$home_html" == *'<meta name="apple-mobile-web-app-status-bar-style" content="default">'* ]]
[[ "$home_html" == *'<meta name="apple-mobile-web-app-title" content="Synthetic Forum">'* ]]
forum_css=$(app curl -fsS http://127.0.0.1/assets/forum.css)
[[ "$forum_css" == *".LogInButtons{width:240px"* || "$forum_css" == *".LogInButtons { width: 240px"* ]]
[[ "$forum_css" == *".FoFLogInButton .Button-label{margin-left:0"* || "$forum_css" == *".FoFLogInButton .Button-label { margin-left: 0"* ]]
[[ "$home_html" == *'<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'* ]]
[[ $(grep -o 'name="viewport"' <<< "$home_html" | wc -l) == 1 ]]
[[ "$home_html" == *'<div class="OxStatusBarCap" aria-hidden="true"></div>'* ]]
[[ "$forum_css" == *".OxStatusBarCap"* && ( "$forum_css" == *"z-index:1002"* || "$forum_css" == *"z-index: 1002"* ) && ( "$forum_css" == *"display-mode:standalone"* || "$forum_css" == *"display-mode: standalone"* ) && "$forum_css" == *"safe-area-inset-bottom"* ]]
echo "Apple Web Clip meta tags, standalone status-bar cap, and OAuth LogInButtons CSS verified"

# SEC-01: legacy multi-hop access_tokens.last_ip_address displays only the leading client IP without mutating DB.
read -r legacy_token_id auth_token_id auth_token_val <<< "$(app php -r '
    (require "site.php")->bootApp();
    $legacy = Flarum\Http\SessionAccessToken::generate(1);
    $legacy->last_ip_address = "198.51.100.10,203.0.113.5, 192.0.2.9";
    $legacy->last_user_agent = "SmokeTest";
    $legacy->save();
    $auth = Flarum\Http\RememberAccessToken::generate(1);
    $auth->save();
    echo $legacy->id . " " . $auth->id . " " . $auth->token;
')"
legacy_ip=$(app curl -fsS -b "flarum_remember=${auth_token_val}" http://127.0.0.1/api/access-tokens \
    | jq -r --arg id "$legacy_token_id" '.data[] | select(.id == $id) | .attributes.lastIpAddress')
stored_ip=$(sql "select last_ip_address from test_access_tokens where id=${legacy_token_id}")
sql "delete from test_access_tokens where id in (${legacy_token_id}, ${auth_token_id})"
[[ "$legacy_ip" == "198.51.100.10" ]]
[[ "$stored_ip" == "198.51.100.10,203.0.113.5, 192.0.2.9" ]]
echo "SEC-01: AccessTokenResource legacy IP chain display verified losslessly"

# OPS-05 & ASSET-03: startup-compiled env/secrets config mode (tmpfs + OPcache), frontend extender parity, and empty img_proxy_base guard.
docker exec -i -u www-data "$name" php < tests/site-php/render-config.php
read -r smoke_db_host smoke_db_name smoke_db_user smoke_db_pass smoke_db_prefix <<< "$(app php -r '$c = require "config.php"; $d = $c["database"]; echo $d["host"]." ".$d["database"]." ".$d["username"]." ".$d["password"]." ".$d["prefix"];')"
docker exec -i -u www-data "$name" sh -es -- "$smoke_db_pass" "$smoke_db_host" "$smoke_db_name" "$smoke_db_user" "$smoke_db_prefix" <<'ENVTEST'
umask 077
printf "%s
" "$1" > /tmp/smoke-db-pass
printf "%s
" "<meta name="env-mode-head" content="compiled">" > /tmp/smoke-custom-head.html
FLARUM_CONFIG_MODE=env FLARUM_URL=http://127.0.0.1 FLARUM_DB_HOST="$2" FLARUM_DB_NAME="$3" FLARUM_DB_USER="$4" FLARUM_DB_PREFIX="$5" FLARUM_DB_PASSWORD_FILE=/tmp/smoke-db-pass FLARUM_PREFETCH_URL_LIST="https://env-prefetch.example.test" FLARUM_CUSTOM_HEAD_FILE=/tmp/smoke-custom-head.html /start-app.sh site-check
test -s /run/flarum/config.php
test "$(stat -c %a /run/flarum/config.php)" = "640"
FLARUM_CONFIG_MODE=env php -r '
    $fail = static function (string $msg): never { fwrite(STDERR, "FAIL: {$msg}
"); exit(1); };
    $booted = (require "site.php")->bootApp();
    $app = $booted->getContainer();
    $cfg = $app->make(Flarum\Foundation\Config::class);
    if ((string) $cfg->url() !== "http://127.0.0.1") $fail("env url mismatch");
    $fmt = $app->make(Flarum0x\Extend\ImageSize\FormatImgs::class);
    $ref = new ReflectionProperty($fmt, "imgProxyBuilder");
    $ref->setAccessible(true);
    if ($ref->getValue($fmt) !== "") $fail("Empty img_proxy_base must skip signer init");
    $m = new ReflectionMethod($fmt, "getImageProxyURL");
    $m->setAccessible(true);
    if ($m->invoke($fmt, "https://example.test/a.png") !== "https://example.test/a.png") $fail("getImageProxyURL passthrough mismatch");
    // Verify resources/extend.php consumes compiled customHead and prefetchUrlList from /run/flarum/config.php
    $res = $booted->getRequestHandler()->handle(new Laminas\Diactoros\ServerRequest([], [], "http://127.0.0.1/", "GET"));
    $html = (string) $res->getBody();
    if ($res->getStatusCode() !== 200) $fail("env-mode forum GET / returned " . $res->getStatusCode());
    if (!str_contains($html, "env-mode-head")) $fail("frontend did not receive compiled FLARUM_CUSTOM_HEAD_FILE");
    if (!str_contains($html, "https://env-prefetch.example.test")) $fail("frontend did not receive compiled FLARUM_PREFETCH_URL_LIST");
'
rm -f /tmp/smoke-db-pass /tmp/smoke-custom-head.html /run/flarum/config.php
ENVTEST
echo "OPS-05 & ASSET-03: env/secrets compiled config mode (backend + frontend) and empty img_proxy_base verified"

# FEATURE-04 observability: Passkey ErrorHandler logs scrubbed server diagnostics without leaking internals to client.
docker exec -i -u www-data "$name" php < tests/site-php/passkey-error-handler.php

# OPS-02: container nginx propagates X-Accel-Buffering: no for Flarum 2.1 EventStream (/api/streaming-check) without adding it to normal responses.
api_hdrs=$(app curl -fsS -D - -o /dev/null http://127.0.0.1/api)
if grep -qi '^x-accel-buffering:' <<< "$api_hdrs"; then
    echo "Unexpected X-Accel-Buffering header on /api" >&2
    exit 1
fi
stream_hdrs=$(app curl -fsS -D - -o /dev/null -H "Authorization: Token $token" http://127.0.0.1/api/streaming-check)
grep -qi '^x-accel-buffering: no' <<< "$stream_hdrs"
echo "OPS-02: container nginx X-Accel-Buffering propagation verified via /api/streaming-check"

# ASSET-02: flarum-assets disk_s3 URL prefix and Flysystem site-asset publisher verified.
docker exec -i -u www-data "$name" php < tests/site-php/assets-disk-s3.php
docker exec -i -u www-data "$name" php < tests/site-php/assets-sync-coordinator.php

# OPS-02: explicit PHP-FPM pool bounds, OPcache file cap, and queue worker lifecycle flags.
fpm_cfg=$(docker exec "$name" php-fpm -tt 2>&1)
grep -q 'pm.max_children = 8' <<< "$fpm_cfg"
grep -q 'pm.max_requests = 500' <<< "$fpm_cfg"
grep -q 'request_terminate_timeout = 60s' <<< "$fpm_cfg"
grep -q 'process_control_timeout = 10s' <<< "$fpm_cfg"
docker exec "$name" php -r 'exit((int) ini_get("opcache.max_accelerated_files") >= 20000 ? 0 : 1);'
grep -q -- '--memory=128 --max-time=3600' build/app/start-app.sh
echo "OPS-02: PHP-FPM pool bounds, OPcache max_accelerated_files, and queue worker limits verified"
