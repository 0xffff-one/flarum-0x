# MathRen

## Provenance

Upstream is [the-turk/flarum-mathren](https://github.com/the-turk/flarum-mathren).
The vendored package retains its extension ID and [MIT license](LICENSE).

## Local integration

Flarum 2 exposes settings through ForumResource fields. The 1.x branch uses
ForumSerializer. Preserve the formatter tags and delimiter aliases used in
historical posts. The default KaTeX script comes from cdnjs. Verify the
integrity hash whenever the URL or version changes.

With pnpm 11, export `PNPM_CONFIG_SHAMEFULLY_HOIST=true` so webpack can resolve the shared Babel loader. Run `pnpm install --frozen-lockfile`, `pnpm build` and `pnpm build:2.x` in
`js/`. The version branch in `extend.php` selects `js/dist/` for 1.x and
`js/dist-2.x/` for 2.x. Retire the legacy serializer and build after the 2.x
rollback window closes. Return to upstream once its stable release renders
the historical inline and block samples, preserves code spans and passes
editor preview checks without rewriting stored content.

## Editor compatibility

Flarum 1.x builds its text editor synchronously. In 2.x the driver loads
after `oncreate`, so a textarea lookup there can fail. Restore aliases in
`EditPostComposer.initAttrs` before core seeds the content stream, and
convert the outgoing `data()` copy only for native composers. Custom editors
can use explicit tags. Preserve code spans and fenced blocks during preview,
save and edit. A display-only repair previously masked changes to stored code.

From `js/` run `node --test tests/*.test.mjs` with Node 24, then both builds
above. Verify each composer on a cold browser load with aliases enabled.
Check the editor value against the content stream, the outgoing request and
stored XML against literal code samples, and the refreshed KaTeX source
against the original formula. Include historical numbered and unnumbered
tags. These changes do not migrate existing posts.
