import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

for (const name of ['mathren', 'diff']) {
  for (const [folder, api] of [['dist', 'extensionData'], ['dist-2.x', 'registry'], ['dist-2.x', 'extensionData']]) {
    const id = 'the-turk-' + name;
    test([id, folder, api].join(' '), () => {
      const permissions = [];
      const settings = new Map();
      let page, render, sections;
      // The legacy bundle calls its transpiled superclass via .apply().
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
      const flarum = folder === 'dist' ? {core: {compat: modules}} : {
        reg: {get(scope, key) { assert.equal(scope, 'core'); return modules[key]; }},
      };
      const file = new URL('../../packages/the-turk/flarum-' + name + '/js/' + folder + '/admin.js', import.meta.url);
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
