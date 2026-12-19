import { test } from 'node:test';
import assert from 'node:assert/strict';
import replace from '../src/forum/utils/katex/delimiterReplacer.js';

const pair = (left, right, display = false) => ({ left, right, display });
const inline = pair('$', '$');
const block = pair('$$', '$$', true);
const bb = pair('[imath:0]', '[/imath:0]');
const display = pair('[math:0]', '[/math:0]', true);
const forward = (text) =>
  replace(text, {
    splitAtDelimiters: [block, inline, pair('\\(', '\\)')],
    primaryInlineDelimiter: bb,
    primaryBlockDelimiter: display,
  });
const reverse = (text) =>
  replace(text, {
    splitAtDelimiters: [bb, display, pair('[imath]', '[/imath]'), pair('[math]', '[/math]', true)],
    primaryInlineDelimiter: inline,
    primaryBlockDelimiter: block,
  });

test('inline, block, alternative and historical delimiters', () => {
  const source = '$E = mc^2$ and \\(x^2\\)\n\n$$y^2$$';
  const saved = '[imath:0]E = mc^2[/imath:0] and [imath:0]x^2[/imath:0]\n\n[math:0]y^2[/math:0]';
  assert.equal(forward(source), saved);
  assert.equal(forward(saved), saved);
  const aliases = '$E = mc^2$ and $x^2$\n\n$$y^2$$';
  assert.equal(reverse(saved), aliases);
  assert.equal(reverse(aliases), aliases);
  assert.equal(reverse(saved.replaceAll(':0', '')), aliases);
  assert.equal(forward('[math]x^2[/math]'), '[math]x^2[/math]');
});

for (const [name, code] of [
  ['currency and formulas', 'Price `$5` and `$x^2$`\n\n```\n$5 and $E = mc^2$\n$$x^2$$\n```'],
  ['multiple ticks', '``a ` $5 $x$ ` [imath]x[/imath]``'],
  ['multiline code span', '`a\n$x$ and \\(z\\)`'],
  ['long fence with short internal runs', '  ````lang\r\n```\r\n$5 and $x$\r\n[math:0]y[/math:0]\r\n `````\t'],
  ['tilde fence', '~~~js\n```\n$$x$$\n[math]x[/math]\n~~~'],
  ['unclosed fence', '```\n$$x$$\n[imath]x[/imath]'],
  ['different fence character', '~~~\n```\n$x$\n~~~'],
  ['non-closing fence with suffix', '```\n``` ignored\n$x$\n```'],
  ['no cross-span pairing', '$5 `abc` $10'],
  ['no cross-fence pairing', '$5\n~~~\n$x$\n~~~\n$10'],
  ['no reverse pairing', '[imath]a`x`b[/imath]'],
]) {
  test(name, () => {
    assert.equal(forward(code), code);
    assert.equal(reverse(code), code);
  });
}

test('unmatched or escaped tick is literal, following aliases still work', () => {
  assert.equal(forward('`left $x$'), '`left [imath:0]x[/imath:0]');
  assert.equal(forward('\\`$x$`'), '\\`[imath:0]x[/imath:0]`');
  assert.equal(forward('``left `$5` $x$'), '``left `$5` [imath:0]x[/imath:0]');
});

test('only prose changes on repeated saves', () => {
  const original = '$a$ `$5` $$b$$\n~~~\n[math]y[/math]\n~~~\n$c$';
  const stored = '[imath:0]a[/imath:0] `$5` [math:0]b[/math:0]\n~~~\n[math]y[/math]\n~~~\n[imath:0]c[/imath:0]';
  assert.equal(forward(original), stored);
  assert.equal(reverse(stored), original);
  assert.equal(forward(reverse(stored)), stored);
});
