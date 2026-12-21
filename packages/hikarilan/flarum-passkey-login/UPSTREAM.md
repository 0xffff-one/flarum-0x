# UPSTREAM · flarum-passkey-login local package

## Provenance

| 项 | 值 |
|---|---|
| Fork repository | `https://github.com/0xffff-one/flarum-passkey-login` |
| Fixed fork commit | `75b05b8`（`chore: refresh frontend security dependencies`） |
| Upstream repository | `https://github.com/shaokeyibb/flarum-passkey-login`（base commit `132ccc0`） |
| License | Apache-2.0，见 `LICENSE.md` |
| Local changes | 2.x PHP handlers, single 2.x frontend bundle (flarum-webpack-config 3.0.0), updated build dependencies |

## Local integration

Keep authentication routes, credential tables, extension ID and RP settings stable.
Use the 2.x admin registry with the legacy settings API as fallback. Reapply local
changes when updating the fork. The nested frontend workflow belongs to the fork,
not the root repository. Bundlewatch and the unused coverage reporter are retired.

Run `pnpm install --frozen-lockfile`, `pnpm audit`, and `pnpm build`
in the js directory. Type checking requires Flarum core declarations in the
package vendor directory. From the repository root run
`node tests/site-js/passkey.mjs` to verify the 2.x admin and forum bundles.

The forum bundle waits for UserSecurityPage through the 2.x registry and
renders button labels as children. Legacy 1.x controllers, serializer, and dual-track `dist-2.x/` build have been retired; `js/dist/` is the single 2.x bundle. Switch to upstream once registration, login,
challenge replay rejection and existing credential bindings pass on 2.x.
