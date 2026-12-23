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
assert.doesNotMatch(extension, /document->css\[\].*katex\.min\.css/s);
const fields = read('src/ForumResourceFields.php').toString();
assert.match(fields, /disk\('flarum-assets'\)[\s\S]*url\('extensions\/the-turk-mathren\/katex\/katex\.min\.css'\)/);
const forum = read('js/src/forum/index.js').toString();
assert.match(forum, /mathren\.katex_css_url/);
assert.match(forum, /new MutationObserver/);
assert.match(forum, /data-mathren-katex-css/);
assert.match(forum, /\.mathren-block/);
assert.doesNotMatch(forum, /const\s+cssUrl\s*=\s*app\.forum\.attribute\(/, 'must not read app.forum.attribute eagerly during initializer before app.forum is hydrated');
assert.match(forum, /app\.forum\?\.attribute\(['"]mathren\.katex_css_url['"]\)/);
assert.doesNotMatch(read('less/forum.less').toString(), /https?:[^"']*katex\.min\.css/i);

const fonts = new Set(Array.from(css.toString().matchAll(/url\(([^)]+)\)/g), match => match[1]));
assert.equal(fonts.size, 60);
for (const font of fonts) {
  assert.match(font, /^fonts\/KaTeX_[\w-]+\.(woff2?|ttf)$/);
  assert.ok(read('assets/katex/' + font).length > 0, font);
}
console.log('KaTeX integrity, local URLs and all 60 font references verified');
