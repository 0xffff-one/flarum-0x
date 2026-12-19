#!/bin/sh
# Run once against a clean install. Never patch a shared checkout.
set -eu
cd "$(dirname "$0")/../vendor"
require_version() {
    test ! -L "$1"
    php -r 'require "autoload.php"; exit(Composer\InstalledVersions::getPrettyVersion($argv[1]) === $argv[2] ? 0 : 1);' "$1" "$2"
}
require_version flarum/core v2.0.2
require_version flarum/tags v2.0.2
require_version flarum/subscriptions v2.0.1
require_version flarum/pusher v2.0.0
require_version fof/first-post-approval 2.0.0
require_version fof/upload 2.1.2
sha256sum -c ../patches/upstream.sha256
apply() {
    patch --batch --forward --fuzz=0 -d "$1" -p1 < "../patches/$2.patch"
}
apply flarum/core flarum-core-2.0.2-posting
apply flarum/tags flarum-tags-2.0.2
apply flarum/subscriptions flarum-subscriptions-2.0.1
apply flarum/pusher flarum-pusher-2.0.0
apply flarum/core flarum-core-2.0.2-avatar-public-only
apply fof/first-post-approval fof-first-post-approval-2.0.0
apply fof/upload fof-upload-2.1.2
sha256sum -c ../patches/patched.sha256
while read -r hash file; do
    php -l "$file"
done < ../patches/patched.sha256
