# UPSTREAM · flarum-passkey-login local package

## Provenance

| 项 | 值 |
|---|---|
| Fork repository | `https://github.com/0xffff-one/flarum-passkey-login` |
| Fixed fork commit | `75b05b8`（`chore: refresh frontend security dependencies`） |
| Upstream repository | `https://github.com/shaokeyibb/flarum-passkey-login`（base commit `132ccc0`） |
| License | Apache-2.0，见 `LICENSE.md` |
| Local changes | 2.x PHP compatibility, two frontend bundles, updated build dependencies |

## Local integration

Keep authentication routes, credential tables, extension ID and RP settings stable.
Use the 2.x admin registry with the legacy settings API as fallback. Reapply local
changes when updating the fork. The nested frontend workflow belongs to the fork,
not the root repository. Bundlewatch and the unused coverage reporter are retired.

Run `pnpm install --frozen-lockfile`, `pnpm audit`, `pnpm build` and `pnpm build:2.x`
in the js directory. Type checking requires Flarum core declarations in the
package vendor directory. From the repository root run
`node tests/site-js/passkey.mjs` to verify both admin bundles.

The forum bundle waits for UserSecurityPage through the 2.x registry and
renders button labels as children. Keep `js/dist/` and `js/dist-2.x/` until
the 2.x rollback window closes. Switch to upstream once registration, login,
challenge replay rejection and existing credential bindings pass on 2.x.
