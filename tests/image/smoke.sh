#!/usr/bin/env bash
# Local images only. Never attach a site volume or publish ports.
set -euo pipefail
image=$(docker image inspect --format '{{.Id}}' "${1:?local image required}")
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
# The installer needs write access to the base directory. Use a disposable layer.
docker run --rm -i "${args[@]}" "$image" sh -ec '
    umask 027
    for dir in cache formatter less locale logs sessions tmp views; do
        mkdir -p /data/flarum/storage/$dir
    done
    tee /tmp/setup.json >/dev/null
    php flarum install --file /tmp/setup.json --config config.php
    chgrp www-data /data/flarum/config.php
    chown -R www-data:www-data /data/flarum/storage /data/flarum/assets
' <<JSON
{"debug":false,"baseUrl":"http://127.0.0.1","databaseConfiguration":{"driver":"mysql","host":"mysql","port":3306,"database":"forum","username":"forum","password":"$secret","prefix":"test_"},"adminUser":{"username":"TestAdmin","password":"$(openssl rand -hex 16)","email":"admin@example.invalid"},"settings":{"default_locale":"en","forum_title":"Synthetic Forum","mail_driver":"log"},"extensions":"flarum-lang-english,flarum-flags,flarum-approval"}
JSON
docker run --rm "${args[@]}" -u www-data "$image" php -r '
    $container = (require "site.php")->bootApp()->getContainer();
    $manager = $container->make(Flarum\Extension\ExtensionManager::class);
    foreach (["fof-sitemap", "fof-first-post-approval", "fof-upload", "hikarilan-passkey-login", "the-turk-diff", "the-turk-mathren"] as $id) {
        $manager->enable($id);
    }'
docker run -d --name "$name" "${args[@]}" "$image" >/dev/null
app() { docker exec -u www-data "$name" "$@"; }
app sh -ec 'test ! -w config.php && test ! -w vendor && test -w public/assets && test -w /data/flarum/storage'
app curl --retry 6 --retry-delay 1 --retry-connrefused -fsS http://127.0.0.1/ -o /dev/null
app curl -fsS http://127.0.0.1/api | jq -e '.data.attributes.title == "Synthetic Forum"'
app php flarum info
app /start-app.sh publish-assets
app curl -fsS http://127.0.0.1/assets/xslt-polyfill/xslt-polyfill.min.js | cmp - <(app cat vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js)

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
parallel_four reply
[[ $(sql 'select group_concat(number order by number) from test_posts where discussion_id=1') == 1,2,3,4,5 ]]
[[ $(sql 'select allocated_number from test_discussions where id=1') == 5 ]]
[[ $(sql "select count(*) from information_schema.columns where table_schema=database() and table_name='test_discussions' and column_name='allocated_number'") == 1 ]]
[[ $(sql "select count(*) from information_schema.triggers where trigger_schema=database() and event_object_table='test_posts'") == 0 ]]
echo 'Four concurrent replies: numbers 2–5'
docker exec -i -u www-data "$name" php < "$(dirname "$0")/posting-veto.php"
approve() {
    app php -r '
        (require "site.php")->bootApp();
        $post = Flarum\Post\Post::where("number", 2)->firstOrFail();
        $event = new Flarum\Approval\Event\PostWasApproved($post, $post->user);
        (new FoF\FirstPostApproval\Listeners\CountPostApprovals())->handle($event);'
}
before=$(sql 'select first_post_approval_count from test_users where id=1')
parallel_four approve
[[ $(sql 'select first_post_approval_count from test_users where id=1') == $((before+1)) ]]
echo 'Four concurrent approval listener calls: one increment'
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

# Only the disposable volume is changed here. Start a new CLI process after switching drivers.
docker exec "$name" php -r '
    $config = require "config.php";
    $config["redisConfig"] = ["host"=>"127.0.0.1", "port"=>6379, "database"=>0, "prefix"=>"isolated:"];
    file_put_contents("config.php", "<?php return ".var_export($config,true).";");
'
app php flarum info | grep -Ei 'queue driver|session driver'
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
