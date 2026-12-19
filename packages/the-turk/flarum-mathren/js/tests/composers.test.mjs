import { test } from 'node:test';
import assert from 'node:assert/strict';
import { eachFlarumComposer, isFlarumComposer } from '../src/forum/utils/getFlarumComposers.js';

test('1.x native composers use the synchronous compat registry', (t) => {
  const compat = {
    'forum/components/DiscussionComposer': class {},
    'forum/components/ReplyComposer': class {},
    'forum/components/EditPostComposer': class {},
  };
  globalThis.flarum = { core: { compat } };
  t.after(() => delete globalThis.flarum);
  const registered = new Map();
  eachFlarumComposer((composer, edit) => registered.set(composer, edit));
  assert.equal(registered.size, 3);
  assert.equal(registered.get(compat['forum/components/EditPostComposer']), true);
  assert.equal(registered.get(compat['forum/components/ReplyComposer']), false);
  assert.equal(isFlarumComposer(undefined), false);
  assert.equal(isFlarumComposer(class {}), false);
});

test('2.x already loaded and delayed composers register exactly once', (t) => {
  const callbacks = new Map();
  class Reply {}
  class Edit {}
  const reg = {
    namespaceAndIdFromPath: (id) => ['core', id.slice('flarum/'.length)],
    checkModule: (_, id) => (id.endsWith('/ReplyComposer') ? Reply : null),
    onLoad: (_, id, callback) => callbacks.set(id, callback),
  };
  globalThis.flarum = { reg };
  t.after(() => delete globalThis.flarum);
  const calls = [];
  eachFlarumComposer((composer, edit) => calls.push([composer, edit]));
  assert.deepEqual(calls, [[Reply, false]]);
  assert.equal(callbacks.size, 2);
  const loaded = callbacks.get('forum/components/EditPostComposer');
  loaded(Edit);
  loaded(Edit);
  assert.deepEqual(calls, [
    [Reply, false],
    [Edit, true],
  ]);
  assert.equal(isFlarumComposer(Edit), true);
});
