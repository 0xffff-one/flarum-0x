import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';

const loader = readFileSync(new URL('../../resources/assets/hljs-loader/loader.min.js', import.meta.url));
const sri = 'sha384-' + createHash('sha384').update(loader).digest('base64');
assert.equal(sri, 'sha384-ENgSnUL5UgeHebIZiuTpRAT4+a3licJ29eIcCndVuHFJvncvtdJoQL0XIBStbgl9');
const php = readFileSync(new URL('../../src/Asset/ConfigureHighlightJs.php', import.meta.url), 'utf8');
assert.ok(php.includes("LOADER_LOCAL = '/assets/hljs-loader/loader.min.js'"));
assert.ok(php.includes("HLJS_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.0/'"));
console.log('hljs-loader SRI and ConfigureHighlightJs URLs verified');
