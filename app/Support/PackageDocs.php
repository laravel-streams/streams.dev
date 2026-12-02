<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Where a package's reference docs are copied to and from.
 * Installed and not-installed packages use the same site folder.
 * The branch is the package's official line. This site may install a
 * release-candidate checkout for itself; docs are not written there, so the
 * _rc candidate is always last: checkout() returns the first candidate that is
 * on the documented branch, and the RC tree must never win that race.
 */
class PackageDocs
{
    /**
     * The descriptive frontmatter a page carries in both directions: the seven
     * keys whose truth-maker is the package's own code.
     *
     * status, tracking_task and editorial_status are deliberately absent. The
     * site owns those three (STYLE.md, "Documentation ownership") because only
     * the site's registry.json audit can say what makes them false, so a page
     * arriving from a package is not evidence about them and a sync may not
     * check them on the way in. tests/Feature/DocsContentTest.php enforces the
     * full ten-key set on the site corpus after the site has restored its own
     * three; these seven are what docs:sync can honestly require.
     *
     * @var list<string>
     */
    public const DESCRIPTIVE_KEYS = ['title', 'nav_title', 'description', 'section', 'package', 'order', 'tags'];

    /**
     * @var array<string, array{branch: string, candidates: list<string>}>
     */
    public const PACKAGES = [
        'core' => [
            'branch' => '2.0',
            'candidates' => ['../_packages/streams-core', '../streams-core', '../_rc/streams-core'],
        ],
        'ui' => [
            'branch' => '1.0',
            'candidates' => ['../_packages/streams-ui', '../streams-ui', '../_rc/streams-ui'],
        ],
        'api' => [
            'branch' => '1.0',
            'candidates' => ['../_packages/streams-api', '../streams-api', '../_rc/streams-api'],
        ],
        'sdk' => [
            'branch' => '1.0',
            'candidates' => ['../_packages/streams-sdk', '../streams-sdk', '../_rc/streams-sdk'],
        ],
        'testing' => [
            'branch' => '1.0',
            'candidates' => ['../_packages/streams-testing', '../streams-testing', '../_rc/streams-testing'],
        ],
        'client' => [
            'branch' => 'master',
            'candidates' => ['../_packages/api-client', '../api-client'],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(static::PACKAGES);
    }

    public static function siteDirectory(string $package): string
    {
        static::assertKnown($package);

        return static::siteRoot().'/'.$package;
    }

    /**
     * The folder that holds one folder per package. STREAMS_DOCS_ROOT moves it,
     * which is how the tests run against a scratch tree.
     */
    public static function siteRoot(): string
    {
        $root = getenv('STREAMS_DOCS_ROOT');
        $root = ($root !== false && $root !== '') ? $root : base_path('docs/packages');

        return rtrim($root, '/');
    }

    /**
     * Checkout on the branch this site documents.
     * STREAMS_{NAME}_PATH, when set, is the only place that is considered.
     */
    public static function checkout(string $package): string
    {
        static::assertKnown($package);

        $expected = static::PACKAGES[$package]['branch'];
        $env = getenv('STREAMS_'.strtoupper($package).'_PATH');
        $candidates = ($env !== false && $env !== '')
            ? [$env]
            : static::PACKAGES[$package]['candidates'];

        $missing = [];
        $wrong = [];

        foreach ($candidates as $candidate) {
            $absolute = static::absolute($candidate);

            if (! static::isCheckout($absolute)) {
                $missing[] = $absolute;

                continue;
            }

            if (static::insideVendor($absolute)) {
                throw new RuntimeException("Refusing to write package docs inside vendor: {$absolute}");
            }

            $branch = static::branch($absolute);

            if ($branch !== $expected) {
                $wrong[] = "{$absolute} is on {$branch}";

                continue;
            }

            return $absolute;
        }

        $message = "No {$package} checkout is on {$expected}.";

        if ($wrong !== []) {
            $message .= ' '.implode('; ', $wrong).'.';
        } elseif ($missing !== []) {
            $message .= ' Looked in '.implode(', ', $missing).'.';
        }

        throw new RuntimeException($message);
    }

    /**
     * Refuse to overwrite a docs directory that already has uncommitted work.
     */
    public static function assertClean(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $top = static::gitTop($directory);
        $relative = static::relative($top, $directory);
        $process = new Process(['git', 'status', '--porcelain', '--', $relative], $top);
        $process->mustRun();

        $status = trim($process->getOutput());

        if ($status !== '') {
            throw new RuntimeException("{$directory} has uncommitted changes. Commit or stash them before syncing.");
        }
    }

    /**
     * Refuse to read from, or write to, a checkout that is not exactly what its
     * upstream holds.
     *
     * A pull copies the working tree, not origin, so a checkout sitting behind
     * its branch silently copies older prose over newer site pages and offers no
     * deletes at all — the sync looks like a no-op while it regresses content.
     * A push onto a stale checkout has the same problem in reverse. Neither is
     * recoverable by looking at the diff afterwards, so this fails closed: the
     * fetch has to work, an upstream has to exist, and the two commits must be
     * the same commit.
     */
    public static function assertFresh(string $checkout): void
    {
        $branch = static::branch($checkout);

        if ($branch === 'HEAD') {
            throw new RuntimeException("{$checkout} is a detached HEAD. Check out the documented branch before syncing.");
        }

        $fetch = new Process(['git', 'fetch', '--quiet', 'origin'], $checkout);
        $fetch->run();

        if (! $fetch->isSuccessful()) {
            throw new RuntimeException(
                "Could not fetch origin in {$checkout}: ".trim($fetch->getErrorOutput()).
                ' Refusing to sync against history that could not be checked.'
            );
        }

        $resolve = static::git($checkout, ['rev-parse', '--abbrev-ref', '--symbolic-full-name', $branch.'@{upstream}']);
        $upstream = trim($resolve['output']);

        if ($resolve['code'] !== 0 || $upstream === '') {
            throw new RuntimeException(
                "{$checkout} has no upstream for {$branch}, so docs:sync cannot tell whether it is current. ".
                "Push the branch, or point it at one with git branch --set-upstream-to=origin/{$branch}."
            );
        }

        $head = static::commit($checkout, 'HEAD');
        $remote = static::commit($checkout, $upstream);

        if ($head !== $remote) {
            $counts = static::git($checkout, ['rev-list', '--left-right', '--count', 'HEAD...'.$upstream]);
            $counts = preg_split('/\s+/', trim($counts['output'])) ?: ['0', '0'];
            [$ahead, $behind] = array_pad(array_map('intval', $counts), 2, 0);

            throw new RuntimeException(
                "{$checkout} is at {$head} but {$upstream} is at {$remote} ({$ahead} ahead, {$behind} behind). ".
                'docs:sync only reads or writes a checkout that is exactly its upstream; bring it in line with git pull --ff-only first.'
            );
        }
    }

    /**
     * Abbreviated commit a revision resolves to — the form a run report quotes
     * back, because an operator reading "committed 2b1d1d7" recognises it in
     * `git log` without copying anything.
     */
    public static function shortCommit(string $checkout, string $revision = 'HEAD'): string
    {
        return trim(static::git($checkout, ['rev-parse', '--short', $revision])['output']);
    }

    public static function hasOrigin(string $checkout): bool
    {
        return static::git($checkout, ['remote', 'get-url', 'origin'])['code'] === 0;
    }

    /**
     * @return array{0: int, 1: int} ahead and behind counts against $upstream
     */
    public static function divergence(string $checkout, string $upstream): array
    {
        $counts = static::git($checkout, ['rev-list', '--left-right', '--count', 'HEAD...'.$upstream]);
        $counts = preg_split('/\s+/', trim($counts['output'])) ?: ['0', '0'];

        return array_pad(array_map('intval', $counts), 2, 0);
    }

    public static function branch(string $checkout): string
    {
        return trim(static::git($checkout, ['rev-parse', '--abbrev-ref', 'HEAD'])['output']);
    }

    /**
     * Full commit hash a revision resolves to.
     */
    public static function commit(string $checkout, string $revision): string
    {
        return trim(static::git($checkout, ['rev-parse', $revision])['output']);
    }

    /**
     * Run git in $checkout. Never throws: callers decide what a failure means.
     *
     * @param  list<string>  $arguments
     * @return array{code: int, output: string}
     */
    protected static function git(string $checkout, array $arguments): array
    {
        $process = new Process(array_merge(['git', '-C', $checkout], $arguments));
        $process->run();

        return ['code' => $process->getExitCode() ?? 1, 'output' => $process->getOutput().$process->getErrorOutput()];
    }

    public static function gitTop(string $directory): string
    {
        $start = is_dir($directory) ? $directory : dirname($directory);
        $process = new Process(['git', 'rev-parse', '--show-toplevel'], $start);
        $process->mustRun();

        $top = trim($process->getOutput());

        return realpath($top) ?: $top;
    }

    public static function relative(string $top, string $path): string
    {
        $top = rtrim(realpath($top) ?: $top, '/');
        $resolved = realpath($path);
        $path = rtrim($resolved !== false ? $resolved : $path, '/');

        if ($path === $top) {
            return '.';
        }

        if (! str_starts_with($path, $top.'/')) {
            throw new RuntimeException("{$path} is not inside {$top}.");
        }

        return substr($path, strlen($top) + 1);
    }

    protected static function assertKnown(string $package): void
    {
        if (! isset(static::PACKAGES[$package])) {
            throw new RuntimeException('Unknown package ['.$package.']. Expected one of: '.implode(', ', static::names()).'.');
        }
    }

    protected static function absolute(string $path): string
    {
        if (! str_starts_with($path, '/')) {
            $path = base_path($path);
        }

        $real = realpath($path);

        return $real !== false ? $real : $path;
    }

    protected static function isCheckout(string $path): bool
    {
        return is_dir($path.'/.git') || is_file($path.'/.git');
    }

    protected static function insideVendor(string $path): bool
    {
        $vendor = realpath(base_path('vendor'));
        $real = realpath($path);

        if ($vendor === false || $real === false) {
            return false;
        }

        return $real === $vendor || str_starts_with($real, $vendor.DIRECTORY_SEPARATOR);
    }
}
