import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import vm from 'node:vm';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const entry = read('resources/extend.php');
const forumJs = read('resources/js/forum.js');
const less = read('resources/less/custom.less');
const tableLess = read('resources/less/post-table.less');

assert.match(entry, /return\s*\[/);
assert.match(entry, /\/less\/post-table\.less/);
assert.match(entry, /\/less\/custom\.less/);
assert.match(entry, /\/js\/forum\.js/);
assert.match(entry, /head\[\].*jquery\.fancybox\.min\.css/);
assert.doesNotMatch(entry, /jquery\.fancybox\.min\.js/);
assert.match(forumJs, /createElement\('script'\)/);
assert.match(forumJs, /script\.onload/);
assert.match(forumJs, /script\.onerror/);
assert.match(entry, /dns-prefetch/);
assert.match(entry, /preconnect/);
assert.match(entry, /htmlspecialchars/);
assert.match(less, /\.Post-body/);
assert.match(tableLess, /\.Post-body table/);
assert.doesNotMatch(forumJs, /flarum\.core\.compat/);
assert.match(forumJs, /reg\.onLoad\('core', 'forum\/components\/CommentPost'/);
assert.match(forumJs, /reg\.onLoad\('core', 'common\/components\/Avatar'/);
assert.match(forumJs, /data-orig-src/);
assert.match(forumJs, /\.not\('\.emoji, \.Avatar, \.PostMeta-ip img'\)/);
assert.equal(existsSync(new URL('../../resources/views/jump.html', import.meta.url)), false);

let lifecycle;
let initializer;
const wrappers = [];
const component = { prototype: {} };
const avatarComponent = { prototype: { view(output) { return output; } } };
let pluginScript;
const document = {
  head: { appendChild(script) { pluginScript = script; } },
  createElement(name) {
    assert.equal(name, 'script');
    return {};
  },
};
let imageWrapped = false;
const wrappedImage = {
  source: '/原图/中文标题.png',
  closest(selector) {
    assert.equal(selector, 'a.fancybox');
    return { length: imageWrapped ? 1 : 0 };
  },
  attr(name) {
    return name === 'data-orig-src' ? this.source : '/thumb.png';
  },
  wrap(anchor) {
    wrappers.push(anchor.attrs);
    imageWrapped = true;
  },
};
const collection = {
  not(selector) {
    assert.equal(selector, '.emoji, .Avatar, .PostMeta-ip img');
    return this;
  },
  each(callback) {
    callback.call(wrappedImage);
  },
};
const data = new WeakMap();
function $(value, attrs) {
  if (value === document) {
    return {
      fancybox(options) {
        lifecycle.fancyboxCalls++;
        assert.equal(options.selector, '.Post-body a.fancybox');
      },
    };
  }
  if (value === wrappedImage) return value;
  if (typeof value === 'string' && attrs) return { attrs };
  throw new Error('Unexpected jQuery input');
}
$.data = (target, key, value) => {
  if (value !== undefined) data.set(target, value);
  return data.get(target);
};
$.fn = {};
const modules = {
  'core/forum/app': { default: { initializers: { add(name, callback) {
    assert.equal(name, 'flarum0x-site-fancybox');
    initializer = callback;
  } } } },
  'core/forum/components/CommentPost': { default: component },
  'core/common/components/Avatar': avatarComponent,
  'core/common/extend': { extend(prototype, method, callback) {
    assert.ok(['oncreate', 'view'].includes(method));
    lifecycle[method] = callback;
    const original = prototype[method];
    prototype[method] = function (...args) {
      const output = original ? original.apply(this, args) : undefined;
      callback.apply(this, [output, ...args]);
      return output;
    };
  } },
};
const sandbox = {
  module: {},
  flarum: { reg: {
    get(scope, name) {
      assert.equal(scope, 'core');
      return modules[`${scope}/${name}`];
    },
    onLoad(namespace, id, callback) {
      assert.equal(namespace, 'core');
      callback(modules[`core/${id}`].default ?? modules[`core/${id}`]);
    },
  } },
  window: { jQuery: $ },
  document,
};
lifecycle = { fancyboxCalls: 0 };
sandbox.URL = URL;
sandbox.document.baseURI = 'https://example.invalid/';
vm.runInNewContext(forumJs, sandbox);
assert.ok(sandbox.module.exports, "Flarum bootExtensions requires site-custom exports");
initializer();
assert.equal(typeof lifecycle.oncreate, 'function');
lifecycle.oncreate.call({ $(selector) {
  assert.equal(selector, '.Post-body img');
  return collection;
} });
lifecycle.oncreate.call({ $(selector) {
  assert.equal(selector, '.Post-body img');
  return collection;
} });
assert.equal(JSON.stringify(wrappers), JSON.stringify([{ class: 'fancybox', href: '/原图/中文标题.png' }]));
assert.equal(lifecycle.fancyboxCalls, 0);
assert.match(pluginScript.src, /fancybox\/3\.5\.7\/jquery\.fancybox\.min\.js/);

const avatarImage = { tag: 'img', attrs: { src: 'https://cdn.invalid/avatar.png', srcSet: 'https://cdn.invalid/avatar@2x.png 2x' } };
const untouched = { tag: 'span', attrs: {} };
avatarComponent.prototype.view.call({}, avatarImage);
avatarComponent.prototype.view.call({}, untouched);
assert.equal(avatarImage.attrs.crossOrigin, 'anonymous');
assert.equal(avatarImage.attrs.srcSet, 'https://cdn.invalid/avatar@2x.png 2x');
assert.equal(untouched.attrs.crossOrigin, undefined);

$.fn.fancybox = function () {};
pluginScript.onload();
assert.equal(lifecycle.fancyboxCalls, 1);

let fallbackInitializer;
let fallbackScript;
const fallbackDocument = {
  head: { appendChild(script) { fallbackScript = script; } },
  createElement() { return {}; },
};
const fallbackAvatar = { prototype: { view(output) { return output; } } };
const fallbackApp = { initializers: { add(_name, callback) { fallbackInitializer = callback; } } };
const fallbackModules = {
  'core/forum/app': fallbackApp,
  'core/common/components/Avatar': { default: fallbackAvatar },
  'core/forum/components/CommentPost': { default: { prototype: {} } },
  'core/common/extend': { extend(prototype, method, callback) {
    const original = prototype[method];
    prototype[method] = function (...args) {
      const output = original ? original.apply(this, args) : undefined;
      callback.apply(this, [output, ...args]);
      return output;
    };
  } },
};
function fallbackJQuery() {
  throw new Error('Fancybox must not bind before the plugin loads');
}
fallbackJQuery.fn = {};
fallbackJQuery.data = () => undefined;
vm.runInNewContext(forumJs, {
  module: {},
  flarum: { reg: {
    get(_namespace, id) { return fallbackModules[`core/${id}`]; },
    onLoad(namespace, id, callback) { callback(fallbackModules[`${namespace}/${id}`]); },
  } },
  window: { jQuery: fallbackJQuery },
  document: fallbackDocument,
});
fallbackInitializer();
fallbackScript.onerror();
const fallbackAvatarImage = { tag: 'img', attrs: { src: '/avatar.png', srcSet: '/avatar@2x.png 2x' } };
fallbackAvatar.prototype.view.call({}, fallbackAvatarImage);
assert.equal(fallbackAvatarImage.attrs.crossOrigin, 'anonymous');
assert.equal(fallbackAvatarImage.attrs.srcSet, '/avatar@2x.png 2x');

console.log('site-js checks passed');
