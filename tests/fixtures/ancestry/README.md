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

Membership drift is a fact about upstream, so a scheduled authenticated job — not
this gate — is where "the proof has drifted from the branch" gets caught. Keeping
this directory current is that job's job.

## Re-recording

Run from a checkout of streams.dev with network access:

    php scripts/record-branch-ancestry.php            # rewrite the fixtures
    php scripts/record-branch-ancestry.php --claims   # just list what is claimed
    php scripts/record-branch-ancestry.php --check    # audit; exit 1 if drift

The script clones the real remotes, refuses to write a fixture whose tip does not
contain the claimed commit, and records the run id as `source_run_url` when
`GITHUB_RUN_ID` and `GITHUB_SERVER_URL` are set. Commit whatever it writes with the
change that needed it — the recorder is how these files change, and hand-writing one
produces a file the tests will reject.
