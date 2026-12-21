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

Run `pnpm install --frozen-lockfile` and `pnpm build` in `js/`.
Legacy 1.x controllers, serializers, `extend.php` version branch, and the
dual-track `js/dist-2.x/` build have been retired; `js/dist/` is the single
2.x bundle built with `flarum-webpack-config@3.0.0`. Replace this fork once the upstream
release passes the same history, authorization and archive checks.

## Revision lifecycle

Rollback uses the 1.x EditPost command or the 2.x internal post PATCH as
the requesting actor. Both enforce core edit rules and dispatch Saving and
Revised. The transaction verifies the previous source and new marker before
linking the target revision to the marker. Deletion with selfDeleteEditHistory
depends on post ownership, regardless of who wrote the selected revision.

The isolated image smoke test runs tests/image/diff.php against the registered
2.x routes. It checks pagination links and page contents, rollback history,
transaction failure and author-only deletion.
