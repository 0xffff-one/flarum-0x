import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const id = 'hikarilan-passkey-login';
for (const [folder, api] of [['dist', 'extensionData'], ['dist-2.x', 'registry']]) {
  const settings = [];
  const app = {
    initializers: {add(name, fn) { fn(); }},
    translator: {trans: key => key},
    [api]: {
      for(name) { assert.equal(name, id); return this; },
      registerSetting({setting}) { settings.push(setting); return this; },
    },
  };
  const flarum = api === 'registry'
    ? {reg: {get(scope, name) { assert.equal(scope, 'core'); assert.equal(name, 'admin/app'); return app; }}}
    : {core: {compat: {'admin/app': app}}};
  const file = new URL('../../packages/hikarilan/flarum-passkey-login/js/' + folder + '/admin.js', import.meta.url);
  vm.runInNewContext(readFileSync(file, 'utf8'), {flarum, module: {exports: {}}});
  assert.deepEqual(settings, ['relying_party.name', 'relying_party.id', 'timeout'].map(key => id + '.' + key));
}
console.log('Passkey admin settings registered in both bundles');
