<?php

namespace App\Console\Commands;

use App\Support\DocsGovernance;
use App\Support\PackageDocs;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Copy package reference markdown between this site and the package repository.
 *
 * Ownership of a page is split by whoever can say what would make a field
 * false (STYLE.md, "Documentation ownership"): the package writes the prose and
 * the seven descriptive keys, this site writes status, tracking_task and
 * editorial_status. Both directions therefore carry the page, and only those
 * three lines are added or removed. Nothing else is ever rewritten, because
 * prose has to survive the round trip.
 *
 * The command does not delete in either direction. A page missing from one side
 * means nobody wrote it there, which is not evidence that anyone meant to
 * remove it, and both directions have destroyed wired-up pages that way.
 */
class SyncDocs extends Command
{
    protected $signature = 'docs:sync
        {direction : push (this site onto the package) or pull (the package onto this site)}
        {package? : core, ui, api, sdk, testing, or client. Omit to sync all of them.}
        {--page= : Copy this one page and leave every other file alone}
        {--dry-run : Print the copy list without writing}
        {--commit : Commit the markdown in the destination repository}
        {--push : Push that commit. Requires --commit.}';

    protected $description = 'Copy package reference markdown between docs/packages and the package repository.';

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
        $names = $package ? [(string) $package] : PackageDocs::names();

        if ($this->option('page') && count($names) !== 1) {
            $this->error('--page requires a single package.');

            return self::FAILURE;
        }

        foreach ($names as $name) {
            try {
                $this->syncPackage($direction, $name);
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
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

        $page = $this->option('page') ?: null;
        $plan = $this->plan($direction, $package, $from, $to, $page !== null && $page !== '' ? (string) $page : null);

        $this->line(strtoupper($direction).' '.$package.' ('.$checkout.')');

        foreach ($plan['copy'] as $id) {
            $this->line('  copy '.$id.'.md');
        }

        foreach ($plan['keep'] as $id) {
            $this->line('  keep '.$id.'.md (the source has no such page; docs:sync does not delete)');
        }

        if ($plan['copy'] === [] && $plan['keep'] === []) {
            $this->line('  unchanged');
        }

        if ($this->option('dry-run')) {
            return;
        }

        if (! is_dir($to) && ! mkdir($to, 0755, true) && ! is_dir($to)) {
            throw new RuntimeException("Could not create {$to}.");
        }

        foreach ($plan['copy'] as $id) {
            $markdown = $this->outbound($direction, $package, $from.'/'.$id.'.md', $to.'/'.$id.'.md');

            if (file_put_contents($to.'/'.$id.'.md', $markdown) === false) {
                throw new RuntimeException("Could not write {$to}/{$id}.md.");
            }
        }

        if ($this->option('commit')) {
            $this->commit($direction, $checkout, $package);
        }
    }

    /**
     * The bytes this sync writes for one page.
     *
     * Prose and the descriptive keys travel byte for byte both ways. Only the
     * three governance lines move: a push drops them, a pull re-inserts the
     * site's own line for each. Where there is no site value to put back the
     * sync refuses instead of choosing one, because those fields record what
     * this site has verified and a derived value is an unverified claim wearing
     * an audited field's name.
     *
     * This runs while planning as well as while writing, so a page it would
     * refuse lands the refusal before anything has been written anywhere.
     */
    protected function outbound(string $direction, string $package, string $source, string $destination): string
    {
        $markdown = $this->read($source);

        if ($direction === 'push') {
            return DocsGovernance::strip($markdown);
        }

        $id = basename($destination, '.md');

        if (! is_file($destination)) {
            throw new RuntimeException(implode(PHP_EOL, [
                "pull {$package} refuses: {$id}.md has no page here to restore governance from.",
                "  The package has {$source} and this site has no {$destination}.",
                '  docs:sync will not invent a status: someone who has checked the feature sets status,',
                '  tracking_task and editorial_status on the site page by hand.',
                '  Add the page, its docs/nav.json entry and its docs/registry.json row in one commit,',
                '  then sync again. Nothing was written.',
            ]));
        }

        $site = $this->read($destination);
        $record = DocsGovernance::record($site);

        if ($record !== [] && DocsGovernance::lines($markdown) === null) {
            throw new RuntimeException(implode(PHP_EOL, [
                "pull {$package} refuses: {$id}.md arrives with no YAML frontmatter, so the governance of the",
                "  page here has nowhere to go: {$destination}.",
                '  Give that page a frontmatter block where it is written, then sync again.',
                '  Nothing was written.',
            ]));
        }

        $unanswered = array_values(array_diff(DocsGovernance::keys($markdown), DocsGovernance::keys($site)));

        if ($unanswered !== []) {
            throw new RuntimeException(implode(PHP_EOL, [
                "pull {$package} refuses: {$id}.md carries ".implode(', ', $unanswered).
                    ' and the page here has no value to restore it from.',
                "  {$destination} has no such line to put back.",
                '  Set '.implode(' and ', $unanswered).' on the site page yourself. docs:sync copies prose,',
                '  it does not certify it. Nothing was written.',
            ]));
        }

        return DocsGovernance::restore($markdown, $record);
    }

    protected function read(string $file): string
    {
        $markdown = file_get_contents($file);

        if ($markdown === false) {
            throw new RuntimeException("Could not read {$file}.");
        }

        return $markdown;
    }

    /**
     * Pages to copy, and pages the destination has that the source does not.
     *
     * The second set is reported and left alone. Nothing here deletes, in either
     * direction and with any combination of options: a site-only page such as
     * docs/packages/core/authorization.md and a package-only page are both work
     * someone did, and removing either is a separately committed human decision.
     *
     * @return array{copy: list<string>, keep: list<string>}
     */
    protected function plan(string $direction, string $package, string $from, string $to, ?string $page): array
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

            // outbound() first, on purpose: it is what refuses a page with no
            // destination to restore governance from, and the plan has to fail
            // before a single file has been written.
            $outbound = $this->outbound($direction, $package, $path, $target);

            if (! is_file($target) || $this->read($target) !== $outbound) {
                $copy[] = $id;
            }
        }

        $keep = $page !== null ? [] : array_keys(array_diff_key($destination, $source));

        return ['copy' => $copy, 'keep' => $keep];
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
