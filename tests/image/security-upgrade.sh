# Sourced by smoke.sh only for the isolated 2.1.0 installer fixture.
old() { docker run --rm "${args[@]}" -u www-data "$installer" /start-app.sh "$@"; }
setting() { sql "select value from test_settings where test_settings.key='$1'"; }
old site-migrate --offline --fresh
docker run --rm "${args[@]}" -u www-data "$installer" php -r '
    $container = (require "site.php")->bootApp()->getContainer();
    $manager = $container->make(Flarum\Extension\ExtensionManager::class);
    $manager->enable("fof-first-post-approval");
    $manager->enable("the-turk-mathren");'
sql "replace into test_settings (\`key\`,value) values ('show_post_source','0'),('color_scheme','auto'),('allow_user_color_scheme','1')"
old site-check
old publish-assets
[[ $(setting version) == 2.1.0 && $(setting show_post_source) == 0 ]]
docker exec -e MYSQL_PWD="$secret" "$db" sh -ec 'mysqldump -h127.0.0.1 -uforum --no-tablespaces --set-gtid-purged=OFF forum >/tmp/before.sql'
docker run --rm "${args[@]}" "$installer" tar -C /data -cf /data/before.tar flarum
verifyMigration() {
    local scheme=$1 allow=$2 groups=$3 pass
    for pass in 1 2; do
        site site-migrate --offline
        site site-check
        [[ $(setting version) == 2.1.2 && $(setting color_scheme) == "$scheme" && $(setting allow_user_color_scheme) == "$allow" ]]
        [[ $(sql "select count(*) from test_settings where test_settings.key='show_post_source'") == 0 ]]
        [[ $(sql "select group_id from test_group_permission where permission='viewPostSource' order by group_id") == "$groups" ]]
        echo "Migration $pass: 2.1.2, scheme=$scheme, allow=$allow, viewPostSource groups=${groups:-none}"
    done
}
verifyMigration auto 1 ''
site publish-assets
reject 'Site schema incomplete' old site-check
# Restore both snapshots; never bypass the version check on the upgraded DB.
docker exec -e MYSQL_PWD="$secret" "$db" sh -ec 'mysql -h127.0.0.1 -uforum forum </tmp/before.sql'
docker run --rm "${args[@]}" "$installer" sh -ec 'cd /data && mv flarum upgraded && tar -xf before.tar'
old site-check
[[ $(setting version) == 2.1.0 && $(setting show_post_source) == 0 && $(setting color_scheme) == auto ]]
old publish-assets
echo '2.1.0 rollback passed with restored database and asset volume'

# Reuse the restored 2.1.0 fixture. Keep an existing member grant (3);
# the enabled setting must add only the guest grant (2), exactly once.
sql "replace into test_settings (\`key\`,value) values ('show_post_source','1'),('color_scheme','dark'),('allow_user_color_scheme','1')"
sql "insert into test_group_permission (group_id,permission) values (3,'viewPostSource')"
verifyMigration dark 0 $'2\n3'
