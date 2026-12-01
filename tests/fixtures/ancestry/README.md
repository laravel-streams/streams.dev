# Recorded branch evidence

Two of this repository's documentation claims are about **branches in other
repositories**, which cannot be re-derived offline:

| fixture | claim it supports |
| --- | --- |
| `streams-core-2.0.json` | the commit `composer.lock` pins for `streams/core` is on branch `2.0` |
| `streams-api-1.0.json` | the commit `docs/registry.json` cites for the changelog page is on branch `1.0` |

Each file holds the real, zlib-compressed git objects — the commits on a parent
walk back from the branch tip, and the trees those commits point at — base64-encoded,
plus `{repository, branch, url, tip, captured_at, source_run_url}` and the list of
commits the file claims membership for.

The objects are not a description of git. `Tests\Support\BranchAncestry` feeds each
one back through `git hash-object` and requires it to reproduce the id it is filed
under, so these bytes are the upstream history or the tests fail. `Tests\Feature\BranchAncestryTest`
asserts that, and asserts it in the negative direction too — an edited object, a
missing fixture, and a lock that has moved off the branch all turn the gate red.

## Why this is recorded rather than fetched or faked

Asked live, these two assertions depended on unauthenticated GitHub, whose ceiling
is 60 requests per hour per IP: the gate failed on shared runner IPs with `403`,
and passed on re-run. `Http::fake()` was rejected deliberately — a response we
author, keyed by the same SHA the registry already cites, can never go red for a
fabricated-but-plausible proof. `registry.json` is the only truth-maker for a
page's `status`, so the gate has to keep the ability to catch a bogus proof. That
leaves recorded git: real objects, checked by git's own hash function.

Membership drift is a fact about upstream, so nothing in this directory can check
it: a fixture re-hashes to its own ids whether or not the branch still contains it,
which is exactly how a proof rots without anything going red. That question is
answered against the live remotes by
[`.github/workflows/docs-proof-drift.yml`](../../../.github/workflows/docs-proof-drift.yml),
which runs `php scripts/record-branch-ancestry.php --check` on a schedule and on
demand. Re-recording is that workflow's job, not a step anyone has to remember.

## What drift looks like

`--check` clones the branch from the remote named in the fixture — never from a
`vendor/streams/*` clone, whose `origin/2.0` is whatever Composer last fetched — and
asks it the question the fixture stands in for. Each line names the fixture:

| line | meaning | is the job red |
| --- | --- | --- |
| `CURRENT` | the live tip is the recorded tip, and it still contains every claimed commit | no |
| `MOVED` | the branch has advanced since `captured_at`; the claimed commits are still on it | no |
| `DRIFT` | a commit something claims is no longer on the branch — upstream rewound or replaced it | **yes** |
| `STALE` | the tests now claim a commit the recorded window cannot reach | **yes** |
| `BYTES` | the fixture resolves a cited file to a different blob than the live tree does | **yes** |
| `BROKEN` | a stored object no longer hashes to its own id, or a claim has no object behind it | **yes** |
| `UNRECORDED` | the suite needs evidence for a branch that has no fixture | **yes** |
| `UNVERIFIED` | the remote could not be read, so nothing was confirmed either way | **yes** |

`MOVED` is deliberately not an alarm: branches advance, a fast-forward cannot undo
an ancestry, and an alarm that fires on ordinary traffic is an alarm someone turns
off. It still prints the distance, because a window that has fallen far behind stops
covering new commits and will need widening soon.

## Re-recording

The scheduled workflow re-records on its own when `--check` finds drift, and pushes
the result with the failing assertion in the commit body so the change is
self-explaining. It opens no pull request and never merges: `GITHUB_TOKEN` cannot
trigger workflows for a commit it writes, so a re-recorded fixture is green from the
next scheduled run onwards, and the run that noticed stays red for a human to read.

To do it by hand — from a checkout of streams.dev with network access:

    php scripts/record-branch-ancestry.php            # rewrite the fixtures
    php scripts/record-branch-ancestry.php --claims   # just list what is claimed
    php scripts/record-branch-ancestry.php --check    # audit; exit 1 if drift

The script clones the real remotes, refuses to write a fixture whose tip does not
contain the claimed commit, and records the run id as `source_run_url` when
`GITHUB_RUN_ID` and `GITHUB_SERVER_URL` are set, so evidence can be traced to the run
that captured it. Commit whatever it writes with the change that needed it — the
recorder is how these files change, and hand-writing one produces a file the tests
will reject.
