import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const id = 'hikarilan-passkey-login';
{
  const settings = [];
  const app = {
    initializers: {add(name, fn) { fn(); }},
    translator: {trans: key => key},
    registry: {
      for(name) { assert.equal(name, id); return this; },
      registerSetting({setting}) { settings.push(setting); return this; },
    },
  };
  const flarum = {reg: {get(scope, name) { assert.equal(scope, 'core'); assert.equal(name, 'admin/app'); return app; }}};
  const file = new URL('../../packages/hikarilan/flarum-passkey-login/js/dist/admin.js', import.meta.url);
  vm.runInNewContext(readFileSync(file, 'utf8'), {flarum, module: {exports: {}}});
  assert.deepEqual(settings, ['relying_party.name', 'relying_party.id', 'timeout'].map(key => id + '.' + key));
}
console.log('Passkey admin settings registered in 2.x bundle');

// Exercise the shipped forum bundle before and after the lazy core chunk arrives.
const security = 'forum/components/UserSecurityPage';
const bindings = [];
let onSecurity;
const reg = {
  _webpack_runtimes: {},
  add() {},
  get(scope, name) {
    assert.notEqual(name, security, 'security page resolved during cold boot');
    if (name === 'forum/app') return {initializers: {add(_, init) { init(); }}};
    if (name === 'common/extend') return {extend(target, method) { bindings.push(method); }};
    if (name === 'common/extenders') return {Store: class { add() {} }};
    return class {};
  },
  onLoad(scope, name, callback) {
    assert.equal(scope, 'core');
    assert.equal(name, security);
    onSecurity = callback;
  },
};
const forum = new URL('../../packages/hikarilan/flarum-passkey-login/js/dist/forum.js', import.meta.url);
const flarum = {reg};
vm.runInNewContext(readFileSync(forum, 'utf8'), {
  flarum,
  window: {flarum},
  document: {currentScript: {tagName: 'SCRIPT', src: 'https://example.test/assets/forum.js'}, getElementsByTagName: () => []},
  self: {},
  module: {exports: {}},
});
assert.deepEqual(bindings, ['items']);
class SecurityPage {}
onSecurity(SecurityPage);
onSecurity(SecurityPage);
assert.deepEqual(bindings, ['items', 'settingsItems']);
console.log('Passkey forum defers security settings and mounts only once');
const forumSource = readFileSync(new URL('../../packages/hikarilan/flarum-passkey-login/js/src/forum/extenders/add_passkey_settings.tsx', import.meta.url), 'utf8');
assert.match(forumSource, /import\('\.\.\/components\/PasskeySettings'\)/);
const passkeyHook = readFileSync(new URL('../../packages/hikarilan/flarum-passkey-login/js/src/forum/hooks/passkey.ts', import.meta.url), 'utf8');
assert.match(passkeyHook, /import\('\.\.\/components\/PasskeyAliasSetModal'\)/);
assert.ok(readFileSync(new URL('../../packages/hikarilan/flarum-passkey-login/js/dist/forum/components/PasskeySettings.js', import.meta.url), 'utf8').length > 0);
assert.ok(readFileSync(new URL('../../packages/hikarilan/flarum-passkey-login/js/dist/forum/components/PasskeyAliasSetModal.js', import.meta.url), 'utf8').length > 0);
console.log('Passkey security UI and alias modal are emitted as lazy chunks');
