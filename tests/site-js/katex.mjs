import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';

const root = new URL('../../packages/the-turk/flarum-mathren/', import.meta.url);
const read = path => readFileSync(new URL(path, root));
const integrity = data => 'sha384-' + createHash('sha384').update(data).digest('base64');
const js = read('assets/katex/katex.min.js');
const css = read('assets/katex/katex.min.css');
const extension = read('extend.php').toString();
const path = 'extensions/the-turk-mathren/katex/';

assert.equal(integrity(js), 'sha384-XjKyOOlGwcjNTAIQHIpgOno0Hl1YQqzUOEleOLALmuqehneUG+vnGctmUb0ZY0l8');
assert.equal(integrity(css), 'sha384-n8MVd4RsNIU0tAv4ct0nTaAbDJwPJzDEaqSD1odI+WdtXRGWt2kTvGFasHpSy3SV');
assert.ok(extension.includes(`'the-turk-mathren.cdn_katex', '/assets/${path}katex.min.js'`));
assert.ok(extension.includes(`'the-turk-mathren.sri_katex', '${integrity(js)}'`));
assert.ok(extension.includes(`'${path}katex.min.css'`));
assert.doesNotMatch(read('less/forum.less').toString(), /https?:[^"']*katex\.min\.css/i);

const fonts = new Set(Array.from(css.toString().matchAll(/url\(([^)]+)\)/g), match => match[1]));
assert.equal(fonts.size, 60);
for (const font of fonts) {
  assert.match(font, /^fonts\/KaTeX_[\w-]+\.(woff2?|ttf)$/);
  assert.ok(read('assets/katex/' + font).length > 0, font);
}
console.log('KaTeX integrity, local URLs and all 60 font references verified');
