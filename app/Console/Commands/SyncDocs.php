<?php

namespace App\Console\Commands;

use App\Support\PackageDocs;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Copy package reference markdown between this site and the package repository.
 *
 * Both directions have destroyed work here, so the command refuses by default.
 * A pull deletes site pages the package never had, and a checkout sitting behind
 * its branch copies stale prose over newer site pages while offering zero
 * deletes. Every gate below runs before the first write, in this order, and each
 * one fails closed:
 *
 * 1. cleanliness the destination has no uncommitted work (PackageDocs::assertClean)
 * 2. freshness   the checkout is exactly its own upstream (PackageDocs::assertFresh)
 * 3. deletions   nothing is deleted without --prune, and never a page that
 *                docs/nav.json or docs/registry.json still points at
 * 4. schema      every incoming page carries the shared frontmatter keys
 *
 * A pull then re-runs the docs tests against the tree it wrote and restores the
 * previous files if they fail, before anything is committed. A push names one
 * package. --force overrides the schema gate only; it never overrides freshness,
 * a deletion, or the tests that run after a write.
 */
class SyncDocs extends Command
{
    /**
     * How long the post-write docs lint may take before the pull is refused.
     */
    protected const LINT_TIMEOUT = 600;

    protected $signature = 'docs:sync
        {direction : push (this site onto the package) or pull (the package onto this site)}
        {package? : core, ui, api, sdk, testing, or client. Required for push; omit to pull all of them.}
        {--page= : Copy this one page and leave every other file alone}
        {--dry-run : Print the plan without writing}
        {--prune : Delete destination pages the source no longer has}
        {--force : Copy pages whose frontmatter fails the shared schema. Overrides nothing else}
        {--skip-lint : Skip the docs tests that run after a pull writes}
        {--lint-command= : Command that lints the docs after a pull, instead of the two docs test classes}
        {--lint-timeout= : Seconds the post-write docs lint may take before the pull is refused (default 600)}
        {--commit : Commit the markdown in the destination repository}
        {--push : Push that commit. Requires --commit.}';

    protected $description = 'Copy package reference markdown between docs/packages and the package repository, refusing anything that would delete or clobber content.';

    public function handle(): int
    {
        $direction = (string) $this->argument('direction');

        if (! in_array($direction, ['push', 'pull'], true)) {
            $this->error('Direction must be push or pull.');

            return self::FAILURE;
        }

        if ($this->option('push') && ! $this->option('commit')) {
            $this->error('--push requires --commit.');

            return self::FAILURE;
        }

        $package = $this->argument('package');

        if ($direction === 'push' && ($package === null || $package === '')) {
            $this->error('push needs a package name: docs:sync push <package>. Refusing to push every package at once.');

            return self::FAILURE;
        }

        $names = $package ? [(string) $package] : PackageDocs::names();

        if ($this->option('page') && count($names) !== 1) {
            $this->error('--page requires a single package.');

            return self::FAILURE;
        }

        $refused = 0;

        foreach ($names as $name) {
            try {
                $this->syncPackage($direction, $name);
            } catch (Throwable $exception) {
                $this->error($name.': '.$exception->getMessage());
                $refused++;

                // A dry run only reads, so it can show every package. A real run
                // stops before it has written to the next repository as well.
                if (! $this->option('dry-run')) {
                    return self::FAILURE;
                }
            }
        }

        return $refused === 0 ? self::SUCCESS : self::FAILURE;
    }

    protected function syncPackage(string $direction, string $package): void
    {
        $checkout = PackageDocs::checkout($package);
        $site = PackageDocs::siteDirectory($package);
        $repositoryDocs = $checkout.'/docs';

        [$from, $to] = $direction === 'push'
            ? [$site, $repositoryDocs]
            : [$repositoryDocs, $site];

        PackageDocs::assertClean($to);
        PackageDocs::assertFresh($checkout);

        $page = $this->option('page') ?: null;
        $plan = $this->plan(
            $from,
            $to,
            $page !== null && $page !== '' ? (string) $page : null,
            (bool) $this->option('prune')
        );

        $this->assertNothingPointsAtTheDeletions($package, $plan['delete']);
        $this->assertIncomingFrontmatter($from, $plan['copy']);

        $this->line(strtoupper($direction).' '.$package.' ('.$checkout.')');

        foreach ($plan['copy'] as $id) {
            $this->line('  copy '.$id.'.md');
        }

        foreach ($plan['delete'] as $id) {
            $this->line('  delete '.$id.'.md');
        }

        foreach ($plan['keep'] as $id) {
            $this->line('  keep '.$id.'.md (the source has no such page; pass --prune to delete it)');
        }

        if ($plan['copy'] === [] && $plan['delete'] === [] && $plan['keep'] === []) {
            $this->line('  unchanged');
        }

        if ($this->option('dry-run')) {
            return;
        }

        $previous = $this->write($from, $to, $plan);

        if ($direction === 'pull' && ! $this->option('skip-lint') && ($plan['copy'] !== [] || $plan['delete'] !== [])) {
            $this->lint($to, $previous);
        }

        if ($this->option('commit')) {
            $this->commit($direction, $checkout, $package);
        }
    }

    /**
     * Apply the plan and remember what it replaced, so a later gate can undo it.
     *
     * @param  array{copy: list<string>, delete: list<string>, keep: list<string>}  $plan
     * @return array<string, ?string> page id => the file it replaced, null when it was new
     */
    protected function write(string $from, string $to, array $plan): array
    {
        if (! is_dir($to) && ! mkdir($to, 0755, true) && ! is_dir($to)) {
            throw new RuntimeException("Could not create {$to}.");
        }

        $previous = [];

        foreach (array_merge($plan['copy'], $plan['delete']) as $id) {
            $previous[$id] = is_file($to.'/'.$id.'.md') ? file_get_contents($to.'/'.$id.'.md') : null;
        }

        foreach ($plan['copy'] as $id) {
            if (! copy($from.'/'.$id.'.md', $to.'/'.$id.'.md')) {
                $this->restore($to, $previous);

                throw new RuntimeException("Could not copy {$id}.md into {$to}.");
            }
        }

        foreach ($plan['delete'] as $id) {
            if (! unlink($to.'/'.$id.'.md')) {
                $this->restore($to, $previous);

                throw new RuntimeException("Could not delete {$to}/{$id}.md.");
            }
        }

        return $previous;
    }

    /**
     * @return array{copy: list<string>, delete: list<string>, keep: list<string>}
     */
    protected function plan(string $from, string $to, ?string $page, bool $prune): array
    {
        $source = $this->markdown($from);
        $destination = $this->markdown($to);

        if ($page !== null) {
            if (! isset($source[$page])) {
                throw new RuntimeException("Page [{$page}] is not in {$from}.");
            }

            $source = [$page => $source[$page]];
            $destination = isset($destination[$page]) ? [$page => $destination[$page]] : [];
        }

        $copy = [];

        foreach ($source as $id => $path) {
            $target = $to.'/'.$id.'.md';

            if (! is_file($target) || file_get_contents($target) !== file_get_contents($path)) {
                $copy[] = $id;
            }
        }

        $delete = [];
        $keep = [];

        foreach (array_keys(array_diff_key($destination, $source)) as $id) {
            if ($page !== null) {
                continue;
            }

            // Silence here is how pages went missing. A destination page the
            // source never had is either a site-only page or a package-only one,
            // and either way removing it is a decision, not a side effect.
            $prune ? $delete[] = $id : $keep[] = $id;
        }

        return ['copy' => $copy, 'delete' => $delete, 'keep' => $keep];
    }

    /**
     * A page the site still links to cannot be deleted by a sync. nav.json and
     * registry.json are edited by hand, in the same change, by whoever decides
     * the page should go.
     *
     * @param  list<string>  $delete
     */
    protected function assertNothingPointsAtTheDeletions(string $package, array $delete): void
    {
        if ($delete === []) {
            return;
        }

        $nav = $this->navPages();
        $registered = $this->registeredPages();
        $blocked = [];

        foreach ($delete as $id) {
            $pointers = [];

            if (in_array($id, $nav[$package] ?? [], true)) {
                $pointers[] = PackageDocs::navPath();
            }

            foreach ($registered as $page) {
                if (str_ends_with($page, '/'.$package.'/'.$id.'.md')) {
                    $pointers[] = PackageDocs::registryPath();

                    break;
                }
            }

            if ($pointers !== []) {
                $blocked[] = $id.'.md, still listed in '.implode(' and ', $pointers);
            }
        }

        if ($blocked !== []) {
            throw new RuntimeException(
                'Refusing to delete '.implode('; ', $blocked).'. '.
                'Edit those files in the same change, or drop --prune.'
            );
        }
    }

    /**
     * Page ids the nav map lists, per package.
     *
     * @return array<string, list<string>>
     */
    protected function navPages(): array
    {
        $path = PackageDocs::navPath();

        if (! is_file($path)) {
            return [];
        }

        $listed = [];

        foreach ($this->decoded($path, 'what it links to') as $package => $definition) {
            foreach ($definition['groups'] ?? [] as $group) {
                foreach ($group['pages'] ?? [] as $id) {
                    $listed[(string) $package][] = (string) $id;
                }
            }
        }

        return $listed;
    }

    /**
     * Page paths the registry has audited.
     *
     * @return list<string>
     */
    protected function registeredPages(): array
    {
        $path = PackageDocs::registryPath();

        if (! is_file($path)) {
            return [];
        }

        $pages = [];

        foreach ($this->decoded($path, 'what it audits') as $row) {
            if (isset($row['page'])) {
                $pages[] = (string) $row['page'];
            }
        }

        return $pages;
    }

    /**
     * @return mixed
     */
    protected function decoded(string $path, string $because)
    {
        try {
            return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                "{$path} is not valid JSON ({$exception->getMessage()}), so docs:sync cannot tell {$because}."
            );
        }
    }

    /**
     * Every page about to be copied has to carry the frontmatter the site is
     * built on. Checking before the copy is what keeps the failure out of the
     * commit and out of the test run that would otherwise notice it later.
     *
     * @param  list<string>  $copy
     */
    protected function assertIncomingFrontmatter(string $from, array $copy): void
    {
        $offenders = [];

        foreach ($copy as $id) {
            $frontmatter = $this->frontmatter($from.'/'.$id.'.md');

            if ($frontmatter === null) {
                $offenders[] = $id.'.md has no YAML frontmatter';

                continue;
            }

            $missing = array_values(array_diff(PackageDocs::SHARED_KEYS, array_keys($frontmatter)));

            if ($missing !== []) {
                $offenders[] = $id.'.md is missing '.implode(', ', $missing);
            }
        }

        if ($offenders === []) {
            return;
        }

        $report = implode("\n  ", $offenders);

        if (! $this->option('force')) {
            throw new RuntimeException(
                count($offenders).' page(s) in '.$from.' fail the shared frontmatter schema (STYLE.md):'."\n  ".
                $report."\n".
                'Fix them where they are written, or pass --force to copy them anyway.'
            );
        }

        $this->warn('  --force: copying '.count($offenders).' page(s) that fail the schema:'."\n  ".$report);
    }

    /**
     * Frontmatter as a mapping, or null when the file has none to read.
     *
     * @return ?array<string, mixed>
     */
    protected function frontmatter(string $file): ?array
    {
        $text = (string) file_get_contents($file);

        if (! preg_match('/^---\n(.*?)\n---\n/s', $text, $match)) {
            return null;
        }

        try {
            $parsed = Yaml::parse($match[1]);
        } catch (Throwable) {
            return null;
        }

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * Re-run the site's own docs lint against the tree that was just written, and
     * put the tree back if it disagrees. A copy can be byte-perfect and still be
     * wrong for this site: a page from a package corpus can carry a status this
     * site does not accept, and that used to surface as a red test after a commit.
     *
     * @param  array<string, ?string>  $previous
     */
    protected function lint(string $to, array $previous): void
    {
        $configured = $this->option('lint-command');
        $configured = $configured === null || $configured === '' ? null : (string) $configured;

        $displayed = $configured ?? "php artisan test --filter 'Docs(Content|Registry)Test'";

        $command = $configured !== null
            ? Process::fromShellCommandline($configured, base_path())
            : new Process([PHP_BINARY, base_path('artisan'), 'test', '--filter', 'Docs(Content|Registry)Test'], base_path());

        $timeout = $this->option('lint-timeout');
        $timeout = $timeout === null || $timeout === '' ? self::LINT_TIMEOUT : (float) $timeout;
        $command->setTimeout($timeout);

        $this->line('  linting ('.$displayed.')');

        try {
            $command->run();
            $passed = $command->isSuccessful();
            $report = trim($command->getOutput())."\n".trim($command->getErrorOutput());
        } catch (Throwable $failure) {
            // A lint that timed out or could not start says nothing about the tree,
            // which is not the same as saying it is fine.
            $passed = false;
            $report = 'The lint command did not report: '.$failure->getMessage();
        }

        if ($passed) {
            $this->line('  lint passed');

            return;
        }

        $this->restore($to, $previous);

        throw new RuntimeException(
            "The docs tests failed on the tree the pull wrote, so the previous files have been restored and nothing was committed.\n".
            $report
        );
    }

    /**
     * Put back exactly the files this run touched.
     *
     * @param  array<string, ?string>  $previous
     */
    protected function restore(string $to, array $previous): void
    {
        foreach ($previous as $id => $contents) {
            $path = $to.'/'.$id.'.md';

            if ($contents === null) {
                if (is_file($path)) {
                    unlink($path);
                }

                continue;
            }

            file_put_contents($path, $contents);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function markdown(string $directory): array
    {
        $files = [];

        foreach (glob(rtrim($directory, '/').'/*.md') ?: [] as $file) {
            $files[basename($file, '.md')] = $file;
        }

        ksort($files);

        return $files;
    }

    protected function commit(string $direction, string $checkout, string $package): void
    {
        $directory = $direction === 'push'
            ? $checkout.'/docs'
            : PackageDocs::siteDirectory($package);

        $top = PackageDocs::gitTop($directory);
        $relative = PackageDocs::relative($top, $directory);

        $add = new Process(['git', 'add', '--', $relative], $top);
        $add->mustRun();

        $staged = new Process(['git', 'diff', '--cached', '--quiet', '--', $relative], $top);
        $staged->run();

        if ($staged->getExitCode() === 0) {
            $this->line('  nothing to commit');

            return;
        }

        $message = $direction === 'push'
            ? "Sync {$package} docs from streams.dev."
            : "Sync {$package} docs from the package repository.";

        $commit = new Process(['git', 'commit', '-m', $message], $top);
        $commit->mustRun();
        $this->line('  committed');

        if ($this->option('push')) {
            $push = new Process(['git', 'push'], $top);
            $push->mustRun();
            $this->line('  pushed');
        }
    }
}
