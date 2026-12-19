# Diff

## Provenance

Upstream is [the-turk/flarum-diff](https://github.com/the-turk/flarum-diff).
The vendored package retains its extension ID and [MIT license](LICENSE).

## Local integration

On Flarum 2, PSR-15 handlers serve the existing JSON:API routes for revision
history, deletion and rollback. PostResource fields replace the 1.x serializer.
Keep revision IDs, authors, archive access and post visibility checks intact.
Test history and rollback with both authorized readers and users who cannot
view the source post.

Run `pnpm install --frozen-lockfile`, `pnpm build` and `pnpm build:2.x` in
`js/`. The version branch in `extend.php` selects `js/dist/` for 1.x and
`js/dist-2.x/` for 2.x. Retire the legacy controllers, serializers and build
after the 2.x rollback window closes. Replace this fork once the upstream
release passes the same history, authorization and archive checks.
