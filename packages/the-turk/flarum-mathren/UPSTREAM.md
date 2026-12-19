# MathRen

## Provenance

Upstream is [the-turk/flarum-mathren](https://github.com/the-turk/flarum-mathren).
The vendored package retains its extension ID and [MIT license](LICENSE).

## Local integration

Flarum 2 exposes settings through ForumResource fields. The 1.x branch uses
ForumSerializer. Preserve the formatter tags and delimiter aliases used in
historical posts. The default KaTeX script comes from cdnjs. Verify the
integrity hash whenever the URL or version changes.

Run `pnpm install --frozen-lockfile`, `pnpm build` and `pnpm build:2.x` in
`js/`. The version branch in `extend.php` selects `js/dist/` for 1.x and
`js/dist-2.x/` for 2.x. Retire the legacy serializer and build after the 2.x
rollback window closes. Return to upstream once its stable release renders
the historical inline and block samples, preserves code spans and passes
editor preview checks without rewriting stored content.
