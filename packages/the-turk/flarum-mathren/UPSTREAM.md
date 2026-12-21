# MathRen

## Provenance

Upstream is [the-turk/flarum-mathren](https://github.com/the-turk/flarum-mathren).
The vendored package retains its extension ID and [MIT license](LICENSE).

## Local integration

Flarum 2 exposes settings through ForumResource fields. The 1.x branch uses
ForumSerializer. Preserve the formatter tags and delimiter aliases used in
historical posts. The default KaTeX assets are bundled below.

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

## KaTeX 0.16.9

[Official npm tarball](https://registry.npmjs.org/katex/-/katex-0.16.9.tgz)
from [KaTeX v0.16.9](https://github.com/KaTeX/KaTeX/releases/tag/v0.16.9).
Verify the archive against the registry integrity value before extraction.
Copy `dist/katex.min.js`, `dist/katex.min.css`, all of `dist/fonts/` and
the [MIT license](assets/katex/LICENSE) unchanged into `assets/katex/`.
The CSS references 20 faces in WOFF2, WOFF and TTF formats.

| Artifact | Integrity |
| --- | --- |
| npm archive | `sha512-fsSYjWS0EEOwvy81j3vRA8TEAhQhKiqO+FQaKWp0m39qwOzHVBgAUBIXWj1pB+O2W3fIpNa6Y9KSKCVbfPhyAQ==` |
| katex.min.js | `sha384-XjKyOOlGwcjNTAIQHIpgOno0Hl1YQqzUOEleOLALmuqehneUG+vnGctmUb0ZY0l8` |
| katex.min.css | `sha384-n8MVd4RsNIU0tAv4ct0nTaAbDJwPJzDEaqSD1odI+WdtXRGWt2kTvGFasHpSy3SV` |

Enable MathRen before publishing assets. Flarum 2 validates even CSS-only
Less imports against its compiler directories. The forum page therefore
links the stylesheet directly through the `flarum-assets` disk, following
its configured asset origin. Font URLs resolve relative to that stylesheet.

Existing database settings override defaults. After publishing, update
`the-turk-mathren.cdn_katex` to `/assets/extensions/the-turk-mathren/katex/katex.min.js`
and `the-turk-mathren.sri_katex` to the script integrity above together.
Invalidate and warm the formatter, then recompile the frontend. Revert
the URL and integrity together on rollback. Run `node tests/site-js/katex.mjs`
from the repository root and check a historical formula in a cold browser.
