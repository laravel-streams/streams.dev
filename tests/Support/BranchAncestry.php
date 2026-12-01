<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A committed, offline proof about a commit on a named branch.
 *
 * The docs make claims of two shapes. "The app is locked to a commit on Core's
 * `2.0` branch" is a claim about *membership*: a commit is on a branch. "This
 * page's status rests on `composer.json` as it stood at commit X" is a claim
 * about *bytes*: a file had particular contents at a commit. Both used to be
 * checked by asking a git clone that happened to be nearby, or GitHub's API, at
 * test time — so the docs gate depended on how Composer was installed (a
 * `--prefer-dist` install has no `.git`), on how recently that clone had been
 * fetched, and on the unauthenticated GitHub rate limit for the runner's IP.
 *
 * The evidence is recorded in the repository instead. A fixture under
 * `tests/fixtures/ancestry/` carries the raw git objects, and git's own hash
 * function is the check: each stored object is re-hashed with `git hash-object`
 * and must reproduce the id it is filed under. Commit objects cannot be written
 * by hand for the same reason a commit cannot be backdated — editing one byte
 * changes its hash and the evidence stops verifying, which is what makes a
 * recorded parent chain worth as much as the `git merge-base` it replaces.
 *
 * Membership is recorded as the branch tip plus the commits between it and the
 * oldest commit whose membership is claimed. Bytes are recorded as the commit
 * and the tree holding the cited file, which is all a blob hash can be derived
 * from. A fixture says plainly which commits it claims membership for
 * (`proves_membership_of`) and which it only holds bytes for
 * (`proves_bytes_at`), so a reader is never left guessing how far the evidence
 * reaches.
 *
 * Record and re-record with `php scripts/record-branch-ancestry.php`, which
 * fails rather than write a proof it cannot verify. A fixture says which tip and
 * date it was captured at; it does not claim the branch has not moved since, and
 * `--check` on that script answers that against the live remote.
 */
final class BranchAncestry
{
    public const SCHEMA = 'streams-dev/branch-ancestry@1';

    /** @var array<string, string> commit id => raw commit object */
    private array $commits = [];

    /** @var array<string, string> tree id => raw tree object */
    private array $trees = [];

    /** @var array<string, list<string>> commit id => parent commit ids */
    private array $parents = [];

    /** @var array<string, string> commit id => root tree id */
    private array $rootTrees = [];

    /** @var list<string> commits whose membership on the branch this proves */
    private array $membership = [];

    /** @var array<string, list<string>> commit id => files this holds bytes for */
    private array $bytes = [];

    private string $tip = '';

    private string $capturedAt = '';

    private ?string $sourceRunUrl = null;

    private string $directory = '';

    private function __construct(public readonly string $path) {}

    public static function fixturePath(string $repository, string $branch): string
    {
        return dirname(__DIR__).'/fixtures/ancestry/'.basename($repository).'-'.$branch.'.json';
    }

    /**
     * @throws RuntimeException when no fixture is recorded for that pair
     */
    public static function load(string $repository, string $branch): self
    {
        $path = self::fixturePath($repository, $branch);

        if (! is_file($path)) {
            throw new RuntimeException(
                'No recorded branch evidence for '.$repository.' '.$branch.' at '.$path.
                '. Record it with: php scripts/record-branch-ancestry.php'
            );
        }

        return self::read($path);
    }

    /**
     * @throws RuntimeException when the file does not describe what its name says
     */
    public static function read(string $path): self
    {
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        foreach (['schema', 'repository', 'branch', 'url', 'captured_at', 'tip', 'commits', 'trees'] as $key) {
            if (! isset($fixture[$key])) {
                throw new RuntimeException($path.' has no "'.$key.'" value.');
            }
        }

        if ($fixture['schema'] !== self::SCHEMA) {
            throw new RuntimeException($path.' is schema '.$fixture['schema'].', expected '.self::SCHEMA.'.');
        }

        // The filename is part of the claim: evidence for one branch cannot be
        // filed under another and still be read as evidence for that one.
        $filed = basename($path, '.json');
        $recorded = basename($fixture['repository']).'-'.$fixture['branch'];

        if ($filed !== $recorded) {
            throw new RuntimeException($path.' is filed as '.$filed.' but records '.$recorded.'.');
        }

        $ancestry = new self($path);
        $ancestry->capturedAt = $fixture['captured_at'];
        $ancestry->sourceRunUrl = $fixture['source_run_url'] ?? null;
        $ancestry->tip = $fixture['tip'];
        $ancestry->membership = $fixture['proves_membership_of'] ?? [];
        $ancestry->directory = sys_get_temp_dir().'/streams-ancestry-'.bin2hex(random_bytes(6));

        foreach (['commits' => 'commit', 'trees' => 'tree'] as $key => $type) {
            foreach ($fixture[$key] as $id => $encoded) {
                if (preg_match('/^[0-9a-f]{40}$/', (string) $id) !== 1) {
                    throw new RuntimeException($path.' files a '.$type.' under "'.((string) $id).'", which is not an object id.');
                }

                $raw = is_string($encoded) ? base64_decode($encoded, true) : false;

                if ($raw === false) {
                    throw new RuntimeException($path.' stores the '.$type.' '.$id.' as something other than base64.');
                }

                if ($key === 'commits') {
                    $ancestry->commits[$id] = $raw;
                    $ancestry->readCommit($path, $id, $raw);
                } else {
                    $ancestry->trees[$id] = $raw;
                }
            }
        }

        if (! isset($ancestry->commits[$ancestry->tip])) {
            throw new RuntimeException($path.' names tip '.$ancestry->tip.' but does not store that commit object.');
        }

        foreach (($fixture['proves_bytes_at'] ?? []) as $commit => $files) {
            $ancestry->bytes[(string) $commit] = $files;
        }

        return $ancestry;
    }

    public function branch(): string
    {
        return basename($this->path, '.json');
    }

    public function tip(): string
    {
        return $this->tip;
    }

    public function capturedAt(): string
    {
        return $this->capturedAt;
    }

    public function sourceRunUrl(): ?string
    {
        return $this->sourceRunUrl;
    }

    /**
     * @return list<string>
     */
    public function provesMembershipOf(): array
    {
        return $this->membership;
    }

    /**
     * @return array<string, list<string>>
     */
    public function provesBytesAt(): array
    {
        return $this->bytes;
    }

    public function describe(): string
    {
        return basename($this->path).' — tip '.substr($this->tip, 0, 12).' captured '.$this->capturedAt.
            ', '.$this->reachable().' of '.count($this->commits).' recorded commits reachable from the tip'.
            ($this->sourceRunUrl === null ? '' : ', recorded by '.$this->sourceRunUrl);
    }

    /**
     * How far the recorded parent walk actually goes. A fixture can hold commits it
     * does not connect to the tip, and a failing assertion should say so rather than
     * imply the window is wider than it is.
     */
    public function reachable(): int
    {
        $seen = [];
        $walk = [$this->tip];

        while ($walk !== []) {
            $id = array_shift($walk);

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            foreach ($this->parents[$id] ?? [] as $parent) {
                if (isset($this->commits[$parent])) {
                    $walk[] = $parent;
                }
            }
        }

        return count($seen);
    }

    /**
     * Re-hash every recorded object. Git's hash function is the seal: an object
     * that does not reproduce its own id was written after it was recorded.
     *
     * @throws RuntimeException naming the first object that does not add up
     */
    public function verifyIntegrity(): void
    {
        foreach (['commit' => $this->commits, 'tree' => $this->trees] as $type => $objects) {
            $ids = array_keys($objects);

            try {
                $hashes = self::hashFiles($this->stash($type, array_values($objects)), $type);
            } catch (RuntimeException $e) {
                // Git parses what it is asked to hash, so a recorded object it will
                // not even store is the same failure as one that hashes elsewhere:
                // the bytes are not the object the fixture files them as.
                throw new RuntimeException(
                    basename($this->path).' files a '.$type.' object git will not store: '.$e->getMessage().
                    ' Re-record with: php scripts/record-branch-ancestry.php'
                );
            }

            foreach ($ids as $index => $id) {
                if (($hashes[$index] ?? null) !== $id) {
                    throw new RuntimeException(
                        basename($this->path).' files the '.$type.' '.$id.' over bytes that hash to '.
                        ($hashes[$index] ?? 'nothing').'. That object was changed after it was recorded; re-record it with: '.
                        'php scripts/record-branch-ancestry.php'
                    );
                }
            }
        }

        foreach ($this->rootTrees as $commit => $tree) {
            if (! isset($this->trees[$tree])) {
                throw new RuntimeException(
                    basename($this->path).' stores commit '.substr($commit, 0, 12).' but not its root tree '.$tree.', '.
                    'so nothing here says what that commit contained.'
                );
            }
        }

        foreach ($this->membership as $commit) {
            if (! isset($this->commits[$commit])) {
                throw new RuntimeException(basename($this->path).' claims membership for '.$commit.' without storing it.');
            }
        }
    }

    /**
     * Is $commit the recorded tip, or reachable from it through recorded parents?
     */
    public function isAncestor(string $commit): bool
    {
        if (! isset($this->commits[$commit])) {
            return false;
        }

        $seen = [];
        $walk = [$this->tip];

        while ($walk !== []) {
            $id = array_shift($walk);

            if ($id === $commit) {
                return true;
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            foreach ($this->parents[$id] ?? [] as $parent) {
                if (isset($this->commits[$parent])) {
                    $walk[] = $parent;
                }
            }
        }

        return false;
    }

    /**
     * The blob id a file has inside a recorded commit, resolved through the
     * recorded trees. Null when this fixture holds neither that commit nor the
     * tree the file sits in.
     */
    public function blobAt(string $commit, string $file): ?string
    {
        $tree = $this->rootTrees[$commit] ?? null;
        $raw = $tree === null ? null : ($this->trees[$tree] ?? null);

        if ($raw === null) {
            return null;
        }

        $segments = explode('/', trim($file, '/'));
        $name = array_pop($segments);

        foreach ($segments as $directory) {
            $next = $this->entries($raw)[$directory]['sha'] ?? null;
            $raw = $next === null ? null : ($this->trees[$next] ?? null);

            if ($raw === null) {
                return null;
            }
        }

        return $this->entries($raw)[$name]['sha'] ?? null;
    }

    /**
     * Git's own id for the bytes in a file, with no working-tree filters applied.
     *
     * @throws RuntimeException when git is not available
     */
    public static function hashFile(string $path, string $type = 'blob'): string
    {
        if (! is_file($path)) {
            throw new RuntimeException('No file at '.$path.' to hash.');
        }

        $hashes = self::hashFiles([$path], $type);

        if (! isset($hashes[0])) {
            throw new RuntimeException('git hash-object returned nothing for '.$path.'.');
        }

        return $hashes[0];
    }

    public function __destruct()
    {
        if ($this->directory !== '' && is_dir($this->directory)) {
            foreach (glob($this->directory.'/*') ?: [] as $file) {
                unlink($file);
            }

            @rmdir($this->directory);
        }
    }

    /**
     * Git's tree format, read as it is written: each entry is `mode name` up to a
     * NUL, then the object id as twenty raw bytes, then the next entry follows.
     *
     * @return array<string, array{mode: string, sha: string}>
     */
    private function entries(string $tree): array
    {
        $entries = [];
        $offset = 0;

        while ($offset < strlen($tree)) {
            $nul = strpos($tree, "\0", $offset);

            if ($nul === false) {
                break;
            }

            $meta = substr($tree, $offset, $nul - $offset);
            $space = strpos($meta, ' ');
            $id = substr($tree, $nul + 1, 20);
            $offset = $nul + 21;

            if ($space === false || strlen($id) < 20) {
                break;
            }

            $entries[substr($meta, $space + 1)] = [
                'mode' => substr($meta, 0, $space),
                'sha' => bin2hex($id),
            ];
        }

        return $entries;
    }

    private function readCommit(string $path, string $id, string $raw): void
    {
        $tree = null;
        $parents = [];

        foreach (explode("\n", $raw) as $line) {
            if ($line === '') {
                break;
            }

            if (str_starts_with($line, 'tree ')) {
                $tree = substr($line, 5);
            } elseif (str_starts_with($line, 'parent ')) {
                $parents[] = substr($line, 7);
            }
        }

        if ($tree === null || preg_match('/^[0-9a-f]{40}$/', $tree) !== 1) {
            throw new RuntimeException($path.' files '.$id.' as a commit object and it has no tree line.');
        }

        $this->rootTrees[$id] = $tree;
        $this->parents[$id] = $parents;
    }

    /**
     * Recorded objects go to disk before git will hash them.
     *
     * @param  list<string>  $objects
     * @return list<string>
     */
    private function stash(string $type, array $objects): array
    {
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0700, true)) {
            throw new RuntimeException('Could not create '.$this->directory.' to re-hash recorded objects.');
        }

        $paths = [];

        foreach ($objects as $index => $raw) {
            $file = $this->directory.'/'.$type.'-'.$index;
            file_put_contents($file, $raw);
            $paths[] = $file;
        }

        return $paths;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string> object ids, in the same order
     */
    private static function hashFiles(array $paths, string $type): array
    {
        if ($paths === []) {
            return [];
        }

        $output = self::pipe('git hash-object -t '.$type.' --no-filters --stdin-paths', implode("\n", $paths)."\n");

        return array_values(array_filter(explode("\n", $output), fn (string $line): bool => $line !== ''));
    }

    private static function pipe(string $command, string $input): string
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Could not run '.$command.'. Is git installed?');
        }

        fwrite($pipes[0], $input);
        fclose($pipes[0]);

        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if (trim($error) !== '') {
            throw new RuntimeException(trim($error));
        }

        return rtrim($out, "\n");
    }
}
