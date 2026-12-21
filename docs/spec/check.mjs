// Single-source spec & patch manifest validator.
// Category prefixes are declared once in site-customizations.md H2 headings: `## <n>. <name> (<PREFIX>)`.
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { basename, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const spec = dirname(fileURLToPath(import.meta.url));
const root = resolve(spec, '../..');
const base = resolve(spec, 'site-customizations.md');
const packageRoot = resolve(root, 'packages');
const directories = dir => readdirSync(dir, {withFileTypes: true})
  .filter(entry => entry.isDirectory())
  .map(entry => resolve(dir, entry.name));
const forks = directories(packageRoot).flatMap(directories);
for (const fork of forks) {
  const provenance = resolve(fork, 'UPSTREAM.md');
  assert(statSync(provenance, {throwIfNoEntry: false})?.isFile()
    && readFileSync(provenance, 'utf8').trim(), `Missing or empty UPSTREAM.md in ${basename(fork)}`);
}

const delta = process.argv[2] ? resolve(process.argv[2]) : null;

function read(path) {
  const text = readFileSync(path, 'utf8').replaceAll('\r\n', '\n');
  const plain = text.replace(/`[^`\n]*`/g, '');
  for (const [, url] of plain.matchAll(/\]\(([^)]+)\)/g)) {
    const [file] = url.split('#');
    if (!file || /^\w+:/.test(file)) continue;
    const target = resolve(dirname(path), file);
    assert(statSync(target, { throwIfNoEntry: false })?.isFile(), `broken link in ${basename(path)}: ${url}`);
  }
  return text;
}

for (const file of ['AGENTS.md', 'README.md', 'patches/README.md']) read(resolve(root, file));

function ids(body) {
  return new Set(body.match(/\b[A-Z]+-\d{2}\b/g));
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

// 1. Parse canonical category prefixes, current IDs, and Verification Scenarios from site-customizations.md.
const current = read(base);
const canonicalPrefixes = new Set();
const existing = new Set();
let baseScenarios = null;
const currentParts = current.split(/^## (.+)$/m);
for (let i = 1; i < currentParts.length; i += 2) {
  const heading = currentParts[i].trim();
  const body = currentParts[i + 1];
  if (heading === 'Verification Scenarios') {
    baseScenarios = body;
    continue;
  }
  const m = heading.match(/^\d+\.\s+.+\(([A-Z]+)\)$/);
  if (!m) {
    assert.equal(entries(body).size, 0, `IDs declared outside a canonical category section: ## ${heading}`);
    continue;
  }
  const prefix = m[1];
  assert(!canonicalPrefixes.has(prefix), `duplicate canonical prefix: ${prefix}`);
  canonicalPrefixes.add(prefix);
  const sectionIds = entries(body);
  assert(sectionIds.size > 0, `empty category section: ## ${heading}`);
  for (const id of sectionIds) {
    assert(!existing.has(id), `duplicate declaration: ${id}`);
    assert(id.startsWith(`${prefix}-`), `ID ${id} does not match section prefix ${prefix} in ## ${heading}`);
    existing.add(id);
  }
}
assert(canonicalPrefixes.size > 0, 'no canonical category prefixes found in site-customizations.md');
for (const id of ids(current)) assert(existing.has(id), `unknown current ID: ${id}`);
assert(baseScenarios !== null, 'missing Verification Scenarios section in site-customizations.md');
const baseTested = ids(baseScenarios);
for (const id of existing) assert(baseTested.has(id), `missing baseline scenario for ${id}`);

const known = new Set(existing);
let deltaSummary = 'baseline only';

// 2. Optionally validate an explicit delta proposal file passed as argv[2].
if (delta) {
  const text = read(delta);
  const statusMatch = text.match(/^- Status: (\S+)/m);
  assert(statusMatch, 'missing Status header in delta');
  const status = statusMatch[1];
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

  const [added, modified, removed, scenarios] = sections.values();
  for (const id of entries(added)) {
    const prefix = id.split('-')[0];
    assert(canonicalPrefixes.has(prefix), `ADDED ID ${id} uses undeclared prefix ${prefix}`);
    if (status !== 'Accepted') {
      assert(!existing.has(id), `duplicate declaration: ${id}`);
    }
    known.add(id);
  }
  const changed = entries([added, modified, removed].join('\n'));
  assert(changed.size, 'empty delta');
  const tested = ids(scenarios);
  for (const id of ids(text)) assert(known.has(id), `unknown ID: ${id}`);
  for (const id of changed) assert(tested.has(id), `missing scenario: ${id}`);
  deltaSummary = `delta ${basename(delta)} (${status}, ${changed.size} covered IDs)`;
}

// 3. Validate patches/manifest.json against disk patches and canonical Spec IDs.
const patchesDir = resolve(root, 'patches');
const manifestPath = resolve(patchesDir, 'manifest.json');
assert(statSync(manifestPath, { throwIfNoEntry: false })?.isFile(), 'missing patches/manifest.json');
const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
assert(Array.isArray(manifest.patches), 'patches/manifest.json: patches must be an array');

const diskPatches = readdirSync(patchesDir).filter(f => f.endsWith('.patch')).sort();
const listedPatches = manifest.patches.map(p => p.file).sort();
assert.deepEqual(listedPatches, diskPatches, 'patches/manifest.json must match patches/*.patch on disk');

const allowedDispositions = new Set(['candidate', 'verified', 'retained']);
const counts = { candidate: 0, verified: 0, retained: 0 };
let pendingMigrations = 0;
for (const entry of manifest.patches) {
  for (const field of ['package', 'version', 'why_not_extender', 'exit_condition', 'verification']) {
    assert(typeof entry[field] === 'string' && entry[field].trim().length > 0, `${entry.file}: missing ${field}`);
  }
  assert(allowedDispositions.has(entry.disposition), `${entry.file}: invalid disposition ${entry.disposition}`);
  counts[entry.disposition]++;
  if (entry.disposition === 'retained') {
    assert(
      typeof entry.reopen_condition === 'string' && entry.reopen_condition.trim().length > 0,
      `${entry.file}: retained patch requires reopen_condition`
    );
  }
  assert(Array.isArray(entry.spec_ids) && entry.spec_ids.length > 0, `${entry.file}: missing spec_ids`);
  for (const id of entry.spec_ids) {
    assert(known.has(id), `${entry.file}: unknown spec ID ${id}`);
  }
  const diffText = readFileSync(resolve(patchesDir, entry.file), 'utf8');
  const touchesVendorMigration = /^\+\+\+ b\/migrations\//m.test(diffText);
  assert.equal(
    Boolean(entry.adds_vendor_migration),
    touchesVendorMigration,
    `${entry.file}: adds_vendor_migration must match diff`
  );
  if (touchesVendorMigration) pendingMigrations++;
}
assert.equal(pendingMigrations, 0, "Move vendor migrations to the site runner");

console.log(
  `OK: ${forks.length} fork records, prefixes [${[...canonicalPrefixes].join(', ')}], links, ${existing.size} current IDs (${baseTested.size} verified), ` +
  `${deltaSummary}, ${manifest.patches.length} patches ` +
  `(candidate=${counts.candidate}, verified=${counts.verified}, retained=${counts.retained}; ` +
  `${pendingMigrations} pending vendor-migration remediation)`
);
