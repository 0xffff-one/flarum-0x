import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { stripTypeScriptTypes } from 'node:module';
import { runInNewContext } from 'node:vm';

// Use the pinned image's client code, not a copy of the URL check. No browser or HTTP client.
const image = process.argv[2];
assert.ok(image, 'local image required');
function source(file) {
  return execFileSync('docker', ['run', '--rm', '--pull=never', '--network=none', image,
    'cat', `vendor/flarum/core/js/src/common/${file}`], { encoding: 'utf8' });
}
const guard = source('utils/hasParentSegment.ts').replace('export default ', '');
const method = source('Application.tsx').match(/^  protected sendRequest<[^]*?^  }/m)?.[0];
assert.ok(method, 'review upstream request boundary');
const calls = [];
const client = runInNewContext(stripTypeScriptTypes(`${guard}\nclass Fixture {\n${method}\n}\nnew Fixture()`), {
  m: {
    buildPathname: url => url,
    request: ({ url }) => { calls.push(url); return Promise.resolve(); },
  },
  XMLHttpRequest: class {},
  RequestError: class extends Error {
    constructor(status, message) { super(message); this.status = status; }
  },
});
await client.sendRequest({ url: '/fixture/item' });
await assert.rejects(client.sendRequest({ url: '/fixture/../item' }), { status: 404, message: /^Not sent:/ });
assert.deepEqual(calls, ['/fixture/item']);
console.log('Offline Flarum client: parent segment rejected before transport');
