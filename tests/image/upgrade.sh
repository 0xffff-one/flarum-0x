# Sourced only inside smoke.sh's disposable, non-published network.
[[ $(sql "select value from test_settings where test_settings.key='version'") == 1.8.23 ]]
reject 'Stop writers' docker exec "$name" php flarum migrate
# A competing connection holds the same lock through the attempted upgrade.
lock="sha2('site-migrate:forum',256)"
sql "select get_lock($lock,0), sleep(10)" >/dev/null &
holder=$!
for i in {1..50}; do
    [[ $(sql "select is_free_lock($lock)") == 0 ]] && break
    sleep 0.1
done
reject 'Site migration lock busy' site site-migrate --offline
wait "$holder"
sql "
insert into test_discussions(id,title,slug,created_at,user_id,post_number_index,last_post_number)
values(1,'Tail','tail',now(),1,10,1),(2,'Read','read',now(),1,8,1),(3,'Live','live',now(),1,1,2),(4,'Last','last',now(),1,1,13);
insert into test_posts(discussion_id,number,created_at,user_id,type,content) values
(1,1,now(),1,'comment','one'),(1,10,now(),1,'comment','tail'),(2,1,now(),1,'comment','two'),(3,9,now(),1,'comment','live');
delete from test_posts where discussion_id=1 and number=10;
insert into test_discussion_user(user_id,discussion_id,last_read_post_number) values(1,2,12);
alter table test_discussion_user rename column last_read_post_number to unavailable;
"
# Missing read column forces a real failure after the auto-committed ADD COLUMN.
reject 'Unknown column' site site-migrate --offline
[[ $(sql "select status from test_site_migrations where stage='pre-core'") == running ]]
[[ $(sql 'select sum(allocated_number),max(post_number_index) from test_discussions') == $'0\t10' ]]
sql 'alter table test_discussion_user rename column unavailable to last_read_post_number'
site site-migrate --offline
[[ $(sql "select value from test_settings where test_settings.key='version'") == 2.0.2 ]]
[[ $(sql "select group_concat(allocated_number order by id) from test_discussions") == 10,12,9,13 ]]
[[ $(sql "select count(*) from test_posts where first_post_approval_counted is not null") == 0 ]]
echo '1.8.23 -> 2.0.2 resumed with tail, read, live and last floors 10,12,9,13'
state() {
    sql 'checksum table test_site_migrations,test_migrations,test_discussions,test_posts,test_discussion_user,test_settings'
}
before=$(state)
site site-migrate --offline
[[ $(state) == "$before" ]]
echo 'Repeat upgrade left ledger, core migrations, content, reads and settings unchanged'
