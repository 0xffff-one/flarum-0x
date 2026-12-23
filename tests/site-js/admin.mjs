import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

for (const name of ['mathren', 'diff']) {
  for (const api of ['registry', 'extensionData']) {
    const id = 'the-turk-' + name;
    test([id, 'dist', api].join(' '), () => {
      const permissions = [];
      const settings = new Map();
      let page, render, sections;
      function ExtensionPage() {}
      Object.assign(ExtensionPage.prototype, {
        setting(key, fallback = '') {
          assert.equal(typeof key, 'string');
          assert.ok(key.startsWith(id + '.'));
          if (!settings.has(key)) settings.set(key, fallback);
          return value => value === undefined ? settings.get(key) : settings.set(key, value);
        },
        submitButton() { return {}; },
      });
      const app = {
        initializers: {add(key, init) { assert.equal(key, id); init(app); }},
        translator: {trans: key => key},
        [api]: {
          for(key) { assert.equal(key, id); return this; },
          registerSetting(fn) { render = fn; return this; },
          registerPage(Page) { page = new Page(); return this; },
          registerPermission({permission, allowGuest}, section) {
            assert.equal(allowGuest, false);
            permissions.push([permission, section]);
            return this;
          },
        },
      };
      const m = (tag, attrs, ...children) => ({tag, attrs, children});
      const modules = {
        'common/app': app,
        'common/extend': {extend(proto, method, fn) {
          assert.equal(proto, ExtensionPage.prototype);
          assert.equal(method, 'sections');
          sections = fn;
        }},
        'admin/components/ExtensionPage': ExtensionPage,
        'common/components/Select': {component: m},
        'common/components/Switch': {component: m},
      };
      const flarum = {
        reg: {get(scope, key) { assert.equal(scope, 'core'); return modules[key]; }},
      };
      const file = new URL('../../packages/the-turk/flarum-' + name + '/js/dist/admin.js', import.meta.url);
      vm.runInNewContext(readFileSync(file, 'utf8'), {flarum, module: {exports: {}}, m});
      if (name === 'mathren') {
        assert.ok(render.call(new ExtensionPage()));
        assert.equal(settings.size, 26);
        const items = new Set(['permissions']);
        sections.call({extension: {id}}, {has: k => items.has(k), remove: k => items.delete(k)});
        assert.equal(items.size, 0);
      } else {
        assert.ok(page instanceof ExtensionPage);
        assert.ok(page.content());
        assert.equal(settings.size, 11);
        assert.equal(settings.get(id + '.detailLevel'), 'line');
        assert.deepEqual(permissions, [
          ['viewEditHistory', 'view'],
          ['deleteEditHistory', 'moderate'],
          ['selfDeleteEditHistory', 'moderate'],
          ['rollbackEditHistory', 'moderate'],
          ['selfRollbackEditHistory', 'moderate'],
        ]);
      }
    });
  }
}

const diffSource = readFileSync(new URL('../../packages/the-turk/flarum-diff/js/src/forum/components/DiffDropdown.js', import.meta.url), 'utf8');
assert.match(diffSource, /import\('\.\/DiffList'\)/);
assert.match(readFileSync(new URL('../../packages/the-turk/flarum-diff/js/src/forum/components/DiffList.js', import.meta.url), 'utf8'), /import\('\.\/DiffModal'\)/);
for (const chunk of ['DiffList', 'DiffModal']) {
  assert.ok(readFileSync(new URL(`../../packages/the-turk/flarum-diff/js/dist/forum/components/${chunk}.js`, import.meta.url), 'utf8').length > 0);
}
console.log('Diff history list and modal are emitted as lazy chunks');
