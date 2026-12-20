# Deploy image release gate

`.github/workflows/build-image.yml` separates image verification from production
promotion:

- Pull requests build the Docker image with no registry write permission.
- A push to `main`, or an ordinary manual run on that branch, publishes full SHA and
  seven character SHA candidate tags. It does not update `latest` or send a
  repository dispatch. A non-main manual build only checks the image.
  Tags can move on rebuild. Verify the digest, not just the tag.
- Promotion requires a manual run on `main` with `release` checked and both a
  full lowercase 40 character commit SHA and its `sha256:` image digest. The
  workflow checks that the SHA is an ancestor of current `main`, that the
  candidate tag resolves to the supplied digest, and that the image revision
  label matches the SHA. Only then does it move `latest` and dispatch the
  downstream production build.

The seven character SHA tag remains available for existing downstream and
Flarum 1.8 patch workflows. The full SHA tag is the release gate's verification
reference. Neither candidate tag is a production release signal.

Configure the `release` environment with required reviewers, prevent self-review,
restrict deployments to main and disable bypass before using promotion.
Without a recorded approval for this run, promotion stops before registry writes.
Keep production secrets scoped to this environment. Its
`PROD_USERNAME`, `PROD_TOKEN`, and `PROD_REPO` secrets are referenced only by
the promotion job. Pull request and candidate jobs receive no production
secrets. The workflow's only global token permission is `contents: read`; the
candidate and promotion jobs add `packages: write` only for their registry
operations. Promotion also needs `actions: read` to verify approval.
If dispatch fails after tagging, verify the deployed version separately. The tag
change and downstream request are not atomic.

## Offline checks

Run the local positive and negative event and permission checks with:

```sh
node tests/release-gate-check.js
```

When `actionlint` is installed, lint the workflow with:

```sh
actionlint .github/workflows/build-image.yml
```

These checks do not contact GitHub or a container registry and do not use
credentials. The actual promotion path is intentionally not exercised locally.
