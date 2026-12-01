#!/usr/bin/env php
<?php

/**
 * Record the git evidence that tests/Support/BranchAncestry checks offline.
 *
 * The docs claim a locked commit sits on a named branch, and cite upstream
 * commits as evidence for individual pages. Those claims used to be checked at
 * test time against whatever git metadata was lying around, or against GitHub's
 * API — which made the docs gate depend on how Composer was installed and on the
 * runner IP's remaining unauthenticated requests. `tests/Feature/BranchAncestryTest`
 * resolves the same claims twice a day instead, without either dependency, from
 * fixtures this script writes by asking the real remote once.
 *
 *     php scripts/record-branch-ancestry.php              record every claim the suite makes
 *     php scripts/record-branch-ancestry.php --check      re-derive every recorded proof
 *                                                         from the live remote; exit 1 on drift
 *     php scripts/record-branch-ancestry.php streams-core 2.0
 *
 * Nothing here synthesises a proof. The script reads the remote's objects,
 * re-verifies what it wrote, and refuses to commit evidence it cannot verify.
 *
 * Run it when composer.lock moves Core to a commit outside the recorded window,
 * or when a docs page starts citing a commit older than the window covers; the
 * test failure names which happened. Extend membership_claims() when a test
 * starts resolving a proof that has no recorded evidence yet.
 *
 * `--check` is not run by the PR gate and must never be: it needs the network, and
 * the gate's whole point is that it does not. `.github/workflows/docs-proof-drift.yml`
 * runs it on a schedule instead, so "the branch moved and the fixture quietly went
 * stale" is a red job rather than a fact nobody checks. See
 * tests/fixtures/ancestry/README.md for what each outcome means.
 */

require_once __DIR__.'/../tests/Support/BranchAncestry.php';
require_once __DIR__.'/../tests/Support/CommitProofs.php';

use Tests\Support\BranchAncestry;
use Tests\Support\CommitProofs;

/** A branch window this wide belongs in a bare clone, not in a test fixture. */
const MAX_WINDOW = 400;

const REMOTE = 'https://github.com/laravel-streams';

$root = dirname(__DIR__);
$argv = $_SERVER['argv'];
array_shift($argv);
$check = in_array('--check', $argv, true);
$positional = array_values(array_filter($argv, fn (string $arg): bool => ! str_starts_with($arg, '--')));

if (in_array('--claims', $argv, true)) {
    foreach (claims($root) as $claim) {
        printf("%s %s  %s\n", $claim['slug'], $claim['branch'], $claim['url']);
        printf("   because %s\n", $claim['why']);

        foreach ($claim['membership'] as $commit) {
            printf("   membership %s\n", $commit);
        }

        foreach ($claim['bytes'] as $commit => $files) {
            printf("   bytes      %s — %s\n", substr($commit, 0, 12), implode(', ', $files));
        }
    }

    return 0;
}

if ($check) {
    exit(check($root));
}

$claims = claims($root);

if ($positional !== []) {
    if (count($positional) !== 2) {
        fwrite(STDERR, "Usage: php scripts/record-branch-ancestry.php [repository branch]\n");

        return 1;
    }

    $claims = array_values(array_filter(
        $claims,
        fn (array $claim): bool => $claim['slug'] === $positional[0] && $claim['branch'] === $positional[1]
    ));

    if ($claims === []) {
        fwrite(STDERR, 'The suite makes no recorded claim for '.$positional[0].' branch '.$positional[1].".\n");

        return 1;
    }
}

foreach ($claims as $claim) {
    record($root, $claim);
}

return 0;

/**
 * What the suite asks a branch to prove, per repository and branch.
 *
 * Membership claims are listed rather than scanned out of `docs/registry.json`
 * on purpose: the 318 proof strings in that file are shape-checked by
 * `tests/Feature/DocsRegistryTest.php` and most are never dereferenced, and a
 * window recorded for a claim nobody checks is dead weight that still has to be
 * re-recorded. When a test starts resolving a proof, its claim belongs here.
 *
 * @return list<array{slug: string, branch: string, repository: string, url: string, membership: list<string>, why: array<string, string>, bytes: array<string, list<string>>}>
 */
/**
 * The claims, grouped by repository and branch so a branch is cloned once.
 *
 * The claims themselves live in `CommitProofs::claims()` next to the tests that
 * make them, so what gets recorded here and what gets checked there cannot drift.
 *
 * @return list<array{slug: string, branch: string, repository: string, url: string, membership: list<string>, why: string, bytes: array<string, list<string>>}>
 */
function claims(string $root): array
{
    $grouped = [];

    foreach (CommitProofs::claims($root) as $claim) {
        $key = $claim['repository'].'|'.$claim['branch'];
        $grouped[$key]['slug'] = $claim['repository'];
        $grouped[$key]['branch'] = $claim['branch'];
        $grouped[$key]['repository'] = 'laravel-streams/'.$claim['repository'];
        $grouped[$key]['url'] = REMOTE.'/'.$claim['repository'].'.git';
        $grouped[$key]['why'] = $claim['why'];
        $grouped[$key]['membership'] = array_merge($grouped[$key]['membership'] ?? [], $claim['commits']);

        foreach ($claim['commits'] as $commit) {
            foreach ($claim['files'] as $file) {
                $grouped[$key]['bytes'][$commit][] = $file;
            }
        }
    }

    $claims = [];

    foreach ($grouped as $claim) {
        $claims[] = [
            'slug' => $claim['slug'],
            'branch' => $claim['branch'],
            'repository' => $claim['repository'],
            'url' => $claim['url'],
            'why' => $claim['why'],
            'membership' => array_values(array_unique($claim['membership'])),
            'bytes' => array_map(
                fn (array $files): array => array_values(array_unique($files)),
                $claim['bytes'] ?? []
            ),
        ];
    }

    usort($claims, fn (array $a, array $b): int => [$a['slug'], $a['branch']] <=> [$b['slug'], $b['branch']]);

    return $claims;
}

function record(string $root, array $claim): void
{
    $slug = $claim['slug'];
    $branch = $claim['branch'];
    $path = $root.'/tests/fixtures/ancestry/'.$slug.'-'.$branch.'.json';

    printf("=> %s %s\n   because %s\n", $slug, $branch, $claim['why']);

    foreach ($claim['membership'] as $commit) {
        printf("   claim %s is on %s\n", $commit, $branch);
    }

    $workspace = workspace($root, 'ancestry');

    $repository = clone_branch($workspace, $claim);

    if ($repository === null) {
        remove($workspace);

        throw new RuntimeException('Could not clone '.$claim['url'].' branch '.$branch.'; recording a proof needs the network.');
    }

    try {
        $fixture = captured($repository, $claim);

        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0777, true)) {
            throw new RuntimeException('Could not create '.dirname($path).'.');
        }

        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        verify($path, $repository, $fixture);
    } finally {
        remove($workspace);
    }

    printf(
        "   wrote %s (%d commits, %d trees, %s KB)\n",
        $path,
        count($fixture['commits']),
        count($fixture['trees']),
        number_format(filesize($path) / 1024, 1)
    );
}

/**
 * The fixture for one branch: the tip, the commits between it and the oldest
 * claimed commit, and the trees needed to resolve each cited file.
 *
 * @return array<string, mixed>
 */
function captured(string $repository, array $claim): array
{
    $tip = git($repository, ['rev-parse', 'refs/heads/'.$claim['branch']]);

    $claimed = [];

    foreach ($claim['membership'] as $commit) {
        if (is_ancestor($repository, $commit, $tip)) {
            $claimed[$commit] = (int) git($repository, ['rev-list', '--count', $commit.'..'.$tip]);

            continue;
        }

        // Recording a proof for a claim that is not true would hand the tests a
        // fixture that agrees with the docs about nothing.
        throw new RuntimeException(
            $commit.' is not on '.$claim['url'].' branch '.$claim['branch'].' at its tip '.$tip.', '.
            'so the claim that it is cannot be recorded. Correct the claim in CommitProofs::claims() '.
            'or the docs row that makes it.'
        );
    }

    arsort($claimed);

    $window = [];

    if ($claimed !== []) {
        $oldest = (string) array_key_first($claimed);
        // The claim can be the tip itself, which is its own whole window.
        $window = array_merge(git_lines($repository, ['rev-list', $oldest.'..'.$tip], true), [$oldest]);

        if (count($window) > MAX_WINDOW) {
            throw new RuntimeException(
                $claim['slug'].' '.$claim['branch'].' would need '.count($window).
                ' commits to prove '.substr($oldest, 0, 12).' is on it. That is a clone, not a fixture: '.
                'prove it from a nearer anchor, or stop claiming membership for that commit.'
            );
        }
    }

    // Files are also cited at commits outside the window. Their bytes are still
    // worth recording — a commit object and its trees are small — but the
    // fixture cannot say such a commit is on the branch without the chain, so
    // it does not say it.
    $outside = array_diff(array_keys($claim['bytes']), $window);
    $commits = array_values(array_unique(array_merge($window, $outside, [$tip])));

    sort($commits);

    $trees = [];

    foreach ($commits as $commit) {
        $trees[] = git($repository, ['rev-parse', $commit.'^{tree}']);
    }

    foreach ($claim['bytes'] as $commit => $files) {
        if (! in_array($commit, $commits, true)) {
            continue;
        }

        foreach ($files as $file) {
            $path = '';

            foreach (array_slice(explode('/', trim($file, '/')), 0, -1) as $segment) {
                $path = $path === '' ? $segment : $path.'/'.$segment;
                $trees[] = git($repository, ['rev-parse', $commit.':'.$path]);
            }
        }
    }

    $membership = array_values(array_filter(array_keys($claimed), fn (string $commit): bool => in_array($commit, $commits, true)));

    return [
        'schema' => BranchAncestry::SCHEMA,
        'repository' => $claim['repository'],
        'branch' => $claim['branch'],
        'url' => $claim['url'],
        'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'source_run_url' => run_url(),
        'tip' => $tip,
        'proves_membership_of' => $membership,
        'proves_bytes_at' => array_filter(
            $claim['bytes'],
            fn (string $commit): bool => in_array($commit, $commits, true),
            ARRAY_FILTER_USE_KEY
        ),
        'commits' => objects($repository, $commits),
        'trees' => objects($repository, array_values(array_unique(array_filter($trees)))),
    ];
}

/**
 * The run that recorded this, when a run recorded it. Null means a person ran
 * the script, which is the honest answer and not a missing value to guess at.
 */
function run_url(): ?string
{
    $repository = getenv('GITHUB_REPOSITORY');
    $run = getenv('GITHUB_RUN_ID');

    if (! is_string($repository) || ! is_string($run) || $run === '') {
        return null;
    }

    return 'https://github.com/'.$repository.'/actions/runs/'.$run;
}

/**
 * @param  array<string, mixed>  $fixture
 */
function verify(string $path, string $repository, array $fixture): void
{
    $recorded = BranchAncestry::read($path);
    $recorded->verifyIntegrity();

    foreach ($fixture['proves_membership_of'] as $commit) {
        if (! $recorded->isAncestor($commit)) {
            throw new RuntimeException(basename($path).' does not reach '.substr($commit, 0, 12).', so it may not claim it.');
        }
    }

    // The trees must resolve a cited file to the blob git itself resolves it to,
    // or the byte check in the suite would be comparing nothing to nothing.
    foreach ($fixture['proves_bytes_at'] as $commit => $files) {
        foreach ($files as $file) {
            $blob = git($repository, ['rev-parse', $commit.':'.$file]);

            if ($recorded->blobAt((string) $commit, $file) !== $blob) {
                throw new RuntimeException(basename($path).' resolves '.$file.' at '.substr((string) $commit, 0, 12).' to the wrong blob.');
            }
        }
    }
}

/**
 * @param  list<string>  $ids
 * @return array<string, string> object id => base64 of the raw object
 */
function objects(string $repository, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $process = proc_open('git -C '.escapeshellarg($repository).' cat-file --batch', $descriptors, $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not run git cat-file --batch.');
    }

    fwrite($pipes[0], implode("\n", $ids)."\n");
    fclose($pipes[0]);

    $output = (string) stream_get_contents($pipes[1]);
    $error = trim((string) stream_get_contents($pipes[2]));

    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    if ($error !== '') {
        throw new RuntimeException(trim($error));
    }

    $objects = [];
    $offset = 0;

    foreach ($ids as $id) {
        $newline = strpos($output, "\n", $offset);

        if ($newline === false) {
            throw new RuntimeException('git cat-file returned nothing for '.$id.'.');
        }

        [$oid, $type, $size] = array_pad(explode(' ', substr($output, $offset, $newline - $offset)), 3, '0');
        $offset = $newline + 1;

        if ($oid !== $id || $type === 'missing') {
            throw new RuntimeException('git cat-file answered '.$oid.' '.$type.' where '.$id.' was asked for.');
        }

        $objects[$id] = base64_encode(substr($output, $offset, (int) $size));
        $offset += (int) $size + 1;
    }

    uksort($objects, 'strcmp');

    return $objects;
}

/**
 * Re-derive every recorded proof from the live remote and report where one stops
 * meaning what the fixture says it means.
 *
 * The offline gate can only ever ask a fixture whether it agrees with itself: the
 * objects re-hash to their own ids and the recorded parent walk still reaches the
 * claimed commit after upstream force-pushes the branch out from under both. This
 * asks the question the fixture stands in for — *is that commit on that branch
 * today* — of the real remote, which is the only place drift is visible. It is run
 * by `.github/workflows/docs-proof-drift.yml`, and by nothing that gates a pull
 * request: a PR gate that needed it would be back to depending on the network.
 *
 * Red means something this repository states has become false, or a fixture no
 * longer proves the claim the tests rest on. A branch that has merely moved forward
 * is reported and left green: fast-forwarding cannot undo an ancestry, and an alarm
 * that fires on ordinary traffic is an alarm that gets ignored.
 */
function check(string $root): int
{
    $problems = 0;

    foreach (audit_targets($root) as $target) {
        $problems += audit($root, $target);
    }

    if ($problems > 0) {
        printf(
            "\n%d problem(s). Re-record with: php scripts/record-branch-ancestry.php".
            " — if the recorder refuses, the claim is the part that is wrong.\n",
            $problems
        );

        return 1;
    }

    return 0;
}

/**
 * One target per repository branch, carrying both what the tests claim today and
 * what the recorded fixture asserts, so one command answers both questions.
 *
 * A fixture no test claims any more is still audited: it is a statement this
 * repository keeps making about a branch, and a false statement nothing reads is
 * worse than one that fails a build.
 *
 * @return array<string, array<string, mixed>> keyed by "<repository>/<branch>"
 */
function audit_targets(string $root): array
{
    $targets = [];

    foreach (claims($root) as $claim) {
        $key = $claim['slug'].'/'.$claim['branch'];

        $targets[$key] ??= [
            'slug' => $claim['slug'],
            'branch' => $claim['branch'],
            'repository' => $claim['repository'],
            'url' => $claim['url'],
            'fixture' => null,
            'claims' => [],
            'asserts' => [],
            'bytes' => [],
            'why' => [],
        ];

        $targets[$key]['claims'] = merge_ids($targets[$key]['claims'], $claim['membership']);
        $targets[$key]['bytes'] = merge_bytes($targets[$key]['bytes'], $claim['bytes']);
        $targets[$key]['why'][] = $claim['why'];
    }

    foreach (glob($root.'/tests/fixtures/ancestry/*.json') ?: [] as $path) {
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $key = basename((string) $fixture['repository']).'/'.$fixture['branch'];

        $targets[$key] ??= [
            'slug' => basename((string) $fixture['repository']),
            'branch' => (string) $fixture['branch'],
            'repository' => (string) $fixture['repository'],
            'url' => (string) $fixture['url'],
            'fixture' => null,
            'claims' => [],
            'asserts' => [],
            'bytes' => [],
            // Nothing gates on this branch any more, which is worth saying out loud
            // — but it does not make the fixture's own claim any less audited.
            'why' => ['no test claims '.$key.' any more'],
            'unclaimed' => true,
        ];

        $targets[$key]['fixture'] = $path;
        $targets[$key]['asserts'] = merge_ids($targets[$key]['asserts'], (array) ($fixture['proves_membership_of'] ?? []));
        $targets[$key]['bytes'] = merge_bytes($targets[$key]['bytes'], (array) ($fixture['proves_bytes_at'] ?? []));
    }

    return $targets;
}

/**
 * Ask the live remote the one question a fixture cannot answer about itself.
 *
 * @param  array<string, mixed>  $target
 * @return int how many proofs this branch failed
 */
function audit(string $root, array $target): int
{
    $name = $target['slug'].'-'.$target['branch'];
    $claims = $target['claims'];
    $asserts = $target['asserts'];
    $problems = 0;

    if (isset($target['unclaimed'])) {
        printf("NOTED     %-24s %s, so it is audited here and gated nowhere\n", $name, implode('; ', $target['why']));
    }

    if (! isset($target['fixture'])) {
        printf("UNRECORDED %-23s no recorded evidence for %s: %s\n", $name, $target['repository'], implode('; ', $target['why']));
        printf("           record it with: php scripts/record-branch-ancestry.php %s %s\n", $target['slug'], $target['branch']);

        return 1;
    }

    $path = $target['fixture'];

    try {
        $recorded = BranchAncestry::read($path);
        $recorded->verifyIntegrity();
    } catch (RuntimeException $exception) {
        printf("BROKEN    %-24s %s\n", $name, $exception->getMessage());

        return 1;
    }

    $workspace = workspace($root, 'audit');
    $repository = clone_branch($workspace, $target);

    if ($repository === null) {
        printf("UNVERIFIED %-22s could not read %s branch %s, so %s is confirmed neither way\n",
            $name, $target['url'], $target['branch'], $name);
        remove($workspace);

        return 1;
    }

    try {
        $tip = git($repository, ['rev-parse', 'refs/heads/'.$target['branch']]);
        $proven = [];

        foreach (merge_ids($claims, $asserts) as $commit) {
            $by_test = in_array($commit, $claims, true);
            $by_fixture = in_array($commit, $asserts, true);
            $who = match (true) {
                $by_test && $by_fixture => 'the tests and '.basename($path),
                $by_test => 'the tests',
                default => basename($path),
            };

            // Two different facts, and only the second is invisible to the offline
            // gate: the committed evidence reaching a commit, and the branch
            // containing it.
            if ($by_test && ! $recorded->isAncestor($commit)) {
                $problems++;
                printf("STALE     %-24s %s is claimed on %s by %s and the fixture cannot show it — %s\n",
                    $name, $commit, $target['branch'], $who, $recorded->describe());
                printf("           re-record: php scripts/record-branch-ancestry.php %s %s\n", $target['slug'], $target['branch']);

                continue;
            }

            if (is_ancestor($repository, $commit, $tip)) {
                $proven[] = substr($commit, 0, 12);

                continue;
            }

            $problems++;
            printf("DRIFT     %-24s %s is not on %s branch %s today; live tip is %s\n",
                $name, $commit, $target['repository'], $target['branch'], $tip);
            printf("           %s\n", object_at($repository, $commit)
                // Every object the fixture carries is real, so a commit that exists
                // but is no longer descended from is upstream having moved, not the
                // fixture having been edited.
                ? 'the remote still holds that object; the branch simply no longer descends from it — a rewind or a force-push, not garbage collection'
                : 'the branch does not carry that object at all');
            printf("           asserted by %s.%s\n", $who, $by_fixture
                ? ' Delete the fixture or restate the claim it makes; recording will not repeat a proof the remote denies.'
                : ' Correct the claim in CommitProofs::claims() or the docs row behind it, then re-record.');
        }

        foreach ($target['bytes'] as $commit => $files) {
            // A commit off the branch has no bytes this clone can vouch for, and its
            // membership has already been reported above.
            if (! is_ancestor($repository, (string) $commit, $tip)) {
                continue;
            }

            foreach ($files as $file) {
                $live = resolve($repository, (string) $commit, (string) $file);
                $recorded_blob = $recorded->blobAt((string) $commit, (string) $file);

                if ($recorded_blob === $live) {
                    continue;
                }

                $problems++;
                printf("BYTES     %-24s %s at %s: %s resolves it to %s, the live branch resolves it to %s\n",
                    $name, $file, substr((string) $commit, 0, 12), basename($path),
                    $recorded_blob ?? 'nothing', $live ?? 'nothing');
            }
        }

        if ($problems === 0) {
            printf("%-9s %-24s live tip %s proves %s%s\n",
                $tip === $recorded->tip() ? 'CURRENT' : 'MOVED',
                $name,
                substr($tip, 0, 12),
                implode(', ', $proven),
                $target['bytes'] === [] ? '' : ' — and the recorded bytes match the live trees');

            if ($tip !== $recorded->tip()) {
                // Say which kind of movement it was: a branch that advanced leaves
                // every recorded proof standing, while a branch that was rewound has
                // made prose like "the branch tip" false even where the ancestry
                // still happens to hold.
                $moved = object_at($repository, $recorded->tip())
                    ? ' ('.git($repository, ['rev-list', '--count', $recorded->tip().'..'.$tip]).' commits later)'
                    : ', which has fallen off the branch — upstream rewound it, so any prose calling the recorded tip "the branch tip" is now stale';

                printf("           recorded tip %s captured %s; live tip %s%s. The membership still holds.\n",
                    substr($recorded->tip(), 0, 12), $recorded->capturedAt(), substr($tip, 0, 12), $moved);
            }
        }

        return $problems;
    } finally {
        remove($workspace);
    }
}

/**
 * A throwaway directory per run and per branch, so two runs never share a clone.
 */
function workspace(string $root, string $kind): string
{
    $path = $root.'/storage/framework/tmp/'.$kind.'-'.bin2hex(random_bytes(4));

    if (! is_dir($path) && ! mkdir($path, 0777, true) && ! is_dir($path)) {
        throw new RuntimeException('Could not create '.$path.'.');
    }

    return $path;
}

/**
 * Clone one branch out of the real remote.
 *
 * Never out of a `vendor/streams/*` checkout: the `origin/2.0` inside a Composer
 * clone is whatever was current when Composer fetched it, and a stale one reports a
 * commit that is on the branch as though it were not (measured: `d774aabdc` there
 * says `5c61e9f5b…` is not on `2.0`, while the real upstream `2.0` tip *is*
 * `5c61e9f5b…`). A recorder or auditor that trusted that clone would record, or
 * confirm, `false`.
 *
 * A blobless clone is enough: trees are what a commit and a file path resolve
 * through, and no file contents are read here.
 *
 * `GITHUB_TOKEN` — which Actions only makes available if a job maps one into its
 * `env` — is used as the git password so the clone rides the job's own quota rather
 * than an anonymous per-IP ceiling. Anonymous is kept as a fallback, because it does
 * work for a public repository and the ceiling that reddened run 46517841148 was the
 * REST API's, which this path never touches; a revoked or narrowly scoped token must
 * not be the reason a proof goes unverified.
 *
 * @param  array<string, mixed>  $target
 * @return string|null path to the bare clone, or null when the remote could not be read
 */
function clone_branch(string $workspace, array $target): ?string
{
    $repository = $workspace.'/'.$target['slug'].'.git';
    $anonymous = (string) $target['url'];
    $token = getenv('GITHUB_TOKEN');
    $askpass = null;
    $attempts = [$anonymous];

    if (is_string($token) && $token !== '' && str_starts_with($anonymous, 'https://')) {
        $askpass = write_askpass($workspace);

        if ($askpass !== null) {
            // The token is read from the process environment by the helper below, so
            // it reaches no command line, no file, and no runner log.
            putenv('GIT_ASKPASS='.$askpass);
            putenv('GIT_TERMINAL_PROMPT=0');
            array_unshift($attempts, 'https://x-access-token@'.substr($anonymous, strlen('https://')));
        }
    }

    try {
        foreach ($attempts as $attempt => $url) {
            if ($attempt > 0) {
                printf("   the authenticated clone of %s did not work; retrying anonymously\n", $target['url']);
            }

            if (git_clone('git clone --quiet --bare --single-branch -b '.escapeshellarg($target['branch']).
                ' --filter=blob:none '.escapeshellarg($url).' '.escapeshellarg($repository).' 2>&1') === 0) {
                return $repository;
            }

            if (is_dir($repository)) {
                remove($repository);
            }
        }

        return null;
    } finally {
        if ($askpass !== null) {
            putenv('GIT_ASKPASS');
            putenv('GIT_TERMINAL_PROMPT');
            @unlink($askpass);
        }
    }
}

/**
 * The password helper git calls when nothing has cached the credential. It prints a
 * variable that is already in the environment; nothing here stores a secret.
 */
function write_askpass(string $workspace): ?string
{
    $path = $workspace.'/askpass.sh';

    $script = <<<'SH'
        #!/bin/sh
        printf '%s\n' "$GITHUB_TOKEN"
        SH;

    if (file_put_contents($path, $script."\n") === false) {
        return null;
    }

    chmod($path, 0700);

    return $path;
}

/**
 * Clone, quietly, and keep git's own words for the failure rather than for the
 * success: "remote branch X not found" is the answer, not an error to hide.
 */
function git_clone(string $command): int
{
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        return 1;
    }

    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    if ($status !== 0) {
        printf("   git said: %s\n", trim(str_replace("\n", ' ', $error.$output)));
    }

    return $status;
}

/**
 * Whether this clone carries an object at all — the difference between upstream
 * having moved the branch and upstream having lost the commit.
 */
function object_at(string $repository, string $id): bool
{
    exec('git -C '.escapeshellarg($repository).' cat-file -e '.escapeshellarg($id).' 2>/dev/null', $output, $status);

    return $status === 0;
}

/**
 * The blob a file has at a commit in this clone, or null when the clone cannot
 * resolve it. A tree for any commit reachable from the cloned branch is always
 * fetched; a commit off the branch is not this clone's to speak for.
 */
function resolve(string $repository, string $commit, string $file): ?string
{
    try {
        return git($repository, ['rev-parse', $commit.':'.$file]);
    } catch (RuntimeException $exception) {
        return null;
    }
}

/**
 * @param  list<string>  $ids
 * @param  list<string>  $more
 * @return list<string>
 */
function merge_ids(array $ids, array $more): array
{
    return array_values(array_unique(array_merge($ids, array_map('strval', $more))));
}

/**
 * @param  array<string, list<string>>  $bytes
 * @param  array<string, list<string>>  $more
 * @return array<string, list<string>>
 */
function merge_bytes(array $bytes, array $more): array
{
    foreach ($more as $commit => $files) {
        $bytes[(string) $commit] = merge_ids($bytes[(string) $commit] ?? [], (array) $files);
    }

    ksort($bytes);

    return $bytes;
}

function is_ancestor(string $repository, string $commit, string $tip): bool
{
    exec('git -C '.escapeshellarg($repository).' merge-base --is-ancestor '.
        escapeshellarg($commit).' '.escapeshellarg($tip).' 2>/dev/null', $output, $status);

    return $status === 0;
}

/**
 * @param  list<string>  $arguments
 */
function git_command(string $repository, array $arguments): string
{
    return 'git -C '.escapeshellarg($repository).' '.implode(' ', array_map('escapeshellarg', $arguments));
}

/**
 * @param  list<string>  $arguments
 */
function git(string $repository, array $arguments): string
{
    $command = git_command($repository, $arguments);
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not run '.$command.'.');
    }

    fclose($pipes[0]);

    $output = trim((string) stream_get_contents($pipes[1]));
    $error = trim((string) stream_get_contents($pipes[2]));

    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0 || $output === '') {
        throw new RuntimeException($command.' failed'.($error === '' ? '.' : ': '.$error));
    }

    return $output;
}

/**
 * @param  list<string>  $arguments
 * @return list<string>
 */
function git_lines(string $repository, array $arguments, bool $may_be_empty = false): array
{
    $output = $may_be_empty ? git_maybe($repository, $arguments) : git($repository, $arguments);

    return array_values(array_filter(explode("\n", $output), fn (string $line): bool => $line !== ''));
}

/**
 * For a question whose correct answer can be no rows at all.
 *
 * @param  list<string>  $arguments
 */
function git_maybe(string $repository, array $arguments): string
{
    $command = git_command($repository, $arguments);
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('Could not run '.$command.'.');
    }

    fclose($pipes[0]);

    $output = trim((string) stream_get_contents($pipes[1]));
    $error = trim((string) stream_get_contents($pipes[2]));

    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0) {
        throw new RuntimeException($command.' failed'.($error === '' ? '.' : ': '.$error));
    }

    return $output;
}

function remove(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $child = $path.'/'.$entry;

        if (is_dir($child) && ! is_link($child)) {
            remove($child);
        } else {
            chmod($child, 0700);
            unlink($child);
        }
    }

    rmdir($path);
}
