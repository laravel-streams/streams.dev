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
 *     php scripts/record-branch-ancestry.php --check      audit the recorded proofs against the live remote
 *     php scripts/record-branch-ancestry.php streams-core 2.0
 *
 * Nothing here synthesises a proof. The script reads the remote's objects,
 * re-verifies what it wrote, and refuses to commit evidence it cannot verify.
 *
 * Run it when composer.lock moves Core to a commit outside the recorded window,
 * or when a docs page starts citing a commit older than the window covers; the
 * test failure names which happened. Extend membership_claims() when a test
 * starts resolving a proof that has no recorded evidence yet.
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

    $workspace = $root.'/storage/framework/tmp/ancestry-'.bin2hex(random_bytes(4));
    $repository = $workspace.'/'.$slug.'.git';

    if (! is_dir(dirname($workspace)) && ! mkdir(dirname($workspace), 0777, true)) {
        throw new RuntimeException('Could not create '.dirname($workspace).'.');
    }

    // A blobless clone is enough: trees are what a commit and a file path are
    // resolved through, and no file contents are read here.
    passthru('git clone --quiet --bare --single-branch -b '.escapeshellarg($branch).' --filter=blob:none '.
        escapeshellarg($claim['url']).' '.escapeshellarg($repository).' 2>&1', $status);

    if ($status !== 0) {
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
 * Audit the recorded proofs against the live remote: are they still true, and
 * has any branch moved since they were captured?
 */
function check(string $root): int
{
    $problems = 0;

    foreach (glob($root.'/tests/fixtures/ancestry/*.json') ?: [] as $path) {
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        try {
            $recorded = BranchAncestry::read($path);
            $recorded->verifyIntegrity();
        } catch (RuntimeException $exception) {
            $problems++;
            printf("BROKEN %s\n  %s\n", basename($path), $exception->getMessage());

            continue;
        }

        foreach ($recorded->provesMembershipOf() as $commit) {
            if (! $recorded->isAncestor($commit)) {
                $problems++;
                printf("BROKEN %s does not reach %s\n", basename($path), substr($commit, 0, 12));
            }
        }

        $remote = explode("\t", trim((string) shell_exec('git ls-remote '.escapeshellarg($fixture['url']).' refs/heads/'.$fixture['branch'].' 2>/dev/null')))[0] ?? '';

        printf(
            "%s %-28s tip %s captured %s%s\n",
            $remote === '' ? 'ABSENT' : ($remote === $fixture['tip'] ? 'current' : 'moved '),
            basename($path),
            substr($fixture['tip'], 0, 12),
            $fixture['captured_at'],
            $remote !== '' && $remote !== $fixture['tip'] ? ' — now '.substr($remote, 0, 12).', re-record to cover newer commits' : ''
        );

        if ($remote === '') {
            $problems++;
        }
    }

    if ($problems > 0) {
        printf("\n%d problem(s). Re-record with: php scripts/record-branch-ancestry.php\n", $problems);

        return 1;
    }

    return 0;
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
