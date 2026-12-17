// The integration delta covers the whole site; other deltas cover changed IDs.
import { readFileSync, statSync } from 'node:fs';
import { basename, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const spec = dirname(fileURLToPath(import.meta.url));
const base = resolve(spec, 'site-customizations.md');
const delta = process.argv[2] || resolve(spec, 'changes/flarum-2-site.md');

function read(path) {
  const text = readFileSync(path, 'utf8').replaceAll('\r\n', '\n');
  const plain = text.replace(/`[^`\n]*`/g, '');
  for (const [, url] of plain.matchAll(/\]\(([^)]+)\)/g)) {
    const [file] = url.split('#');
    if (!file || /^\w+:/.test(file)) continue;
    const target = resolve(dirname(path), file);
    assert(statSync(target, { throwIfNoEntry: false })?.isFile(), `broken link: ${url}`);
  }
  return text;
}

for (const file of ['AGENTS.md', 'README.md']) read(resolve(spec, '../..', file));
const text = read(delta);
assert.match(text, /^- Status: \S/m);
assert.match(text, /^- Date: \d{4}-\d{2}-\d{2}$/m);
const target = text.match(/^- Target Spec: \[.+?\]\(([^)]+)\)/m);
assert(target && resolve(dirname(delta), target[1]) === base, 'wrong Target Spec');

const sections = new Map();
const required = ['ADDED', 'MODIFIED', 'REMOVED', 'Verification Scenarios'];
const parts = text.split(/^## (.+)$/m);
for (let i = 1; i < parts.length; i += 2) {
  assert(!sections.has(parts[i]), `duplicate section: ${parts[i]}`);
  if (required.includes(parts[i])) sections.set(parts[i], parts[i + 1]);
}
assert.deepEqual([...sections.keys()], required);

function ids(body) {
  return new Set(body.match(/\b[A-Z]+-\d+\b/g));
}

function entries(body) {
  const labels = [...body.matchAll(/^- \*\*([^*]+)\*\*/gm)].map(m => m[1]);
  const declared = new Set();
  for (const label of labels) {
    assert.match(label, /^[A-Z]+-\d{2}( \/ [A-Z]+-\d{2})*$/);
    for (const id of label.split(' / ')) {
      assert(!declared.has(id), `duplicate declaration: ${id}`);
      declared.add(id);
    }
  }
  return declared;
}

const current = read(base);
const existing = entries(current);
const [added, modified, removed, scenarios] = sections.values();
const known = new Set(existing);
for (const id of entries(added)) {
  assert(!existing.has(id), `duplicate declaration: ${id}`);
  known.add(id);
}
const changed = entries([added, modified, removed].join('\n'));
assert(changed.size, 'empty delta');
const tested = ids(scenarios);
for (const id of ids(current)) assert(existing.has(id), `unknown current ID: ${id}`);
for (const id of ids(text)) assert(known.has(id), `unknown ID: ${id}`);
if (basename(delta) === 'flarum-2-site.md') {
  for (const id of existing) assert(changed.has(id), `missing delta: ${id}`);
}
for (const id of changed) assert(tested.has(id), `missing scenario: ${id}`);
console.log(`OK: structure, links, ${existing.size} current IDs, ${changed.size} covered IDs`);
