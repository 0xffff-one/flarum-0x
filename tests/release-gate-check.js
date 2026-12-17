// Execute the workflow shell against local fixtures. No network or release credentials.
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { spawnSync } = require('node:child_process');

const text = readFileSync(join(__dirname, '../.github/workflows/build-image.yml'), 'utf8');
const jobs = text.split('\njobs:\n')[1].split(/\n(?=  \w+:\n)/);
const [check, candidate, promote] = jobs;
assert.equal(jobs.length, 3);
assert.match(text, /^permissions:\n  contents: read\n\nenv:/m);
assert.match(text, /^  push:\n    branches: \[main\]$/m);
assert.doesNotMatch(check, /permissions:|packages:|secrets\.|docker login|--push/);
assert.doesNotMatch(text.slice(0, text.indexOf('  promote:')), /:latest|dispatches|secrets\./);
assert.match(candidate, /"\$IMAGE:\$GITHUB_SHA" -t "\$IMAGE:\$\{GITHUB_SHA::7\}"/);
assert.match(promote, /environment: release\n    permissions:\n      actions: read/);
assert.equal((text.match(/packages: write/g) || []).length, 2);

// Pin the actual Actions expressions, including missing-input and non-main guards.
assert.deepEqual(jobs.map(job => job.split('\n')[1]), [
  "    if: github.event_name == 'pull_request' || (github.event_name == 'workflow_dispatch' && !inputs.release && github.ref != 'refs/heads/main')",
  "    if: github.ref == 'refs/heads/main' && (github.event_name == 'push' || (github.event_name == 'workflow_dispatch' && !inputs.release))",
  "    if: github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main' && inputs.release == true && inputs.sha != '' && inputs.digest != ''",
]);

const scripts = [...promote.matchAll(/^        run: \|\n((?:          .*\n|\n)+)/gm)]
  .map(match => match[1].replace(/^          /gm, ''));
assert.equal(scripts.length, 2);
const sha = 'a'.repeat(40);
const digest = 'sha256:' + 'b'.repeat(64);
const env = {
  PATH: '/usr/bin:/bin', SHA: sha, DIGEST: digest, IMAGE: 'fixture',
  GH_TOKEN: 'fixture', PROD_USERNAME: 'test', PROD_TOKEN: 'test', PROD_REPO: 'test/repo',
  GITHUB_REF: 'refs/heads/main', GITHUB_RUN_ATTEMPT: '1', GITHUB_ACTOR: 'test',
  GITHUB_REPOSITORY: 'test/forum', GITHUB_RUN_ID: '1', RELATION: 'identical',
  APPROVAL: '[{"state":"approved","environments":[{"name":"release"}]}]',
  REVISION: sha, OBSERVED: digest, HTTP: '204',
};
const stubs = `
gh() {
  case "$2" in
    */runs/1/approvals) echo "$APPROVAL" ;;
    */compare/*) echo "$RELATION" ;;
    */heads/main) echo "$SHA" ;;
    *) exit 2 ;;
  esac
}
docker() {
  case "$*" in
    login*) cat >/dev/null ;;
    *"inspect "*" --format "*) echo '{"config":{"Labels":{"org.opencontainers.image.revision":"'"$REVISION"'"}}}' ;;
    *"inspect "*) echo "Digest: $OBSERVED" ;;
    *"create "*) echo promoted ;;
    *) exit 2 ;;
  esac
}
curl() { echo dispatched >&2; echo "$HTTP"; }
`;
function verify(changes, success, writes = false) {
  const result = spawnSync('bash', ['-eu', '-o', 'pipefail', '-c', stubs + scripts.join('\n')], {
    env: { ...env, ...changes }, encoding: 'utf8',
  });
  assert.equal(result.status === 0, success, JSON.stringify(changes) + result.stderr);
  assert.equal(result.stdout.includes('promoted'), writes);
  assert.equal(result.stderr.includes('dispatched'), writes);
}
verify({}, true, true);
verify({ RELATION: 'ahead' }, true, true);
for (const change of [
  { APPROVAL: '[]' }, { APPROVAL: env.APPROVAL.replace('release', 'other') },
  { APPROVAL: env.APPROVAL.replace('approved', 'rejected') }, { GITHUB_RUN_ATTEMPT: '2' },
  { GITHUB_REF: 'refs/heads/feature' }, { SHA: 'short' }, { DIGEST: 'invalid' },
  { OBSERVED: 'different' }, { REVISION: 'wrong' }, { RELATION: 'diverged' }, { PROD_TOKEN: '' },
]) verify(change, false);
verify({ HTTP: '500' }, false, true);
console.log('Release gate workflow and simulated promotion checks passed');
