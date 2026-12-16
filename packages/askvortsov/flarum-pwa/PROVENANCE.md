# Provenance

This directory is the upstream `askvortsov/flarum-pwa` release `v3.4.0`
(commit `a28394252566e79a201fdb7f3c215975d0dd31b9`, archive
`https://api.github.com/repos/askvortsov1/flarum-pwa/zipball/a28394252566e79a201fdb7f3c215975d0dd31b9`),
vendored into this repository as a `path` Composer repository so that the
web push stack can be patched and audited in-tree.

The extension identity is unchanged: package name `askvortsov/flarum-pwa`,
extension id `askvortsov-pwa`, the admin/forum settings keys (`askvortsov-pwa.*`,
including the stored VAPID key pair) and the database tables are the same as
the 3.4.0 release.

Differences from the upstream archive, all intentional:

- `composer.json`: `minishlink/web-push` requirement raised from `^7.0` to
  `^9.0.4`. That release accepts `web-token/jwt-library` `^3.3.0|^4.0.0`, and the
  root lock resolves it to 4.3.1: the 3.4 line is still covered by the newer
  advisories (fixed only from 4.2.10 on), while 4.3.1 is clean. No other
  requirement changed.
- `src/PushSender.php`: two fixes.
  - Pass a `topic` that Apple's push service accepts (`BadWebPushTopic`). This
    was previously shipped as the Composer patch
    `patches/askvortsov-flarum-pwa-src-pushsender-php.patch`, now removed.
  - Keep subscriptions on failures that do not prove the subscription is gone:
    prune only on 404/410, never on 401/403 (VAPID misconfiguration), and never
    when a transport failure left the report without a response. This behaviour
    is new in this change and was not part of the earlier patch.

Every other file is byte-identical to the upstream release archive, and the
compiled front-end assets under `js/dist` are the ones shipped by that archive.
