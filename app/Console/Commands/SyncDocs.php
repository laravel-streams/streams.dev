<?php

namespace App\Console\Commands;

use App\Support\DocsGovernance;
use App\Support\PackageDocs;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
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
 *
 * Everything that could make a sync wrong is checked before the byte it would
 * write, and each check fails closed:
 *
 * 1. push names one package. A bare push used to write into all six repositories.
 * 2. freshness. The package checkout must be exactly its upstream, or the sync
 *    reads history nobody has pushed (or writes onto history that has moved).
 * 3. cleanliness. assertClean() on the destination, as it has always been.
 * 4. descriptive frontmatter. Every page a pull would write carries the seven
 *    keys the package owns, and offenders are named together rather than one per
 *    run. The three governance keys are this site's and are never demanded of a
 *    package corpus.
 * 5. after a pull writes, before it commits: the docs checks run against what is
 *    now on disk. A failure, a timeout, or a check that never reports at all
 *    puts every file back and refuses. Silence is not a pass.
 *
 * --force overrides only the fourth check. It does not buy freshness, it does
 * not buy the post-write check, and nothing here buys a delete.
 *
 * Packages are applied one after another, not as one transaction. When a later
 * package refuses, the earlier ones stay applied and stay committed, so the
 * error for that run names what it already applied and confines its reassurance
 * to the package that refused. Nothing in this file may promise that a failed
 * run wrote nothing, because on the default invocation that is not true: every
 * refusal says which package nothing was written *for*.
 */
class SyncDocs extends Command
{
    /**
     * A docs test suite that hangs is treated as a failure, not as a pass, so
     * the ceiling has to be generous enough for the real suite.
     */
    protected const LINT_TIMEOUT = 600;

    protected $signature = 'docs:sync
        {direction : push (this site onto the package) or pull (the package onto this site)}
        {package? : core, ui, api, sdk, testing, or client. Required for push. Omit for pull to sync all of them.}
        {--page= : Copy this one page and leave every other file alone}
        {--dry-run : Print the copy list without writing}
        {--commit : Commit the markdown in the destination repository}
        {--push : Push that commit. Requires --commit.}
        {--force : Copy a page even when its descriptive frontmatter is incomplete. Affects nothing else}
        {--lint : Run the docs checks after a pull even when tests drive this command}
        {--skip-lint : Do not run the docs checks after a pull}
        {--lint-command= : The check to run after a pull. Default: php artisan test --filter Docs(Content|Registry)Test}
        {--lint-timeout= : Seconds that check may take. Default: '.self::LINT_TIMEOUT.'}';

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

        if ($direction === 'push' && ! $package) {
            $this->error(implode(PHP_EOL, [
                'push needs the package it is pushing to: php artisan docs:sync push <package>.',
                '  A push writes into a package repository that other people read and',
                '  release from, so it never runs across all six as a side effect of a',
                '  bare command. Nothing was written.',
            ]));

            return self::FAILURE;
        }

        $names = $package ? [(string) $package] : PackageDocs::names();

        if ($this->option('page') && count($names) !== 1) {
            $this->error('--page requires a single package.');

            return self::FAILURE;
        }

        /**
         * Packages this run has already applied, in the order it applied them,
         * as name => what actually happened to it. A failure has to be reported
         * against this ledger: the loop does not roll anything back, and an
         * earlier package may be sitting in a commit by the time a later one
         * refuses.
         *
         * @var array<string, string>
         */
        $applied = [];

        foreach ($names as $name) {
            try {
                $effect = $this->syncPackage($direction, $name);
            } catch (Throwable $exception) {
                $this->error($this->failure($applied, $exception->getMessage()));

                return self::FAILURE;
            }

            if ($effect['written']) {
                $applied[$name] = $effect['committed'] ? 'written and committed' : 'written';
            }
        }

        return self::SUCCESS;
    }

    /**
     * The message for a package this run failed on.
     *
     * A refusal says what it did not do, and that is only ever true about the
     * package it names — each refusal carries that scope in its own last line.
     * Which packages this run *did* apply is knowledge the loop has and
     * outbound() does not, so it is appended here, as the last line the operator
     * reads. An empty ledger is the only case where the run genuinely wrote
     * nothing at all, and that is the case where no extra line is added.
     *
     * @param  array<string, string>  $applied  package => what this run did to it
     */
    protected function failure(array $applied, string $message): string
    {
        if ($applied === []) {
            return $message;
        }

        $ledger = [];

        foreach ($applied as $name => $effect) {
            $ledger[] = $name.' ('.$effect.')';
        }

        return $message.PHP_EOL
            .'  Applied earlier in this run: '.implode(', ', $ledger).'. Those changes stand.';
    }

    /**
     * Sync one package, and report what that call actually changed.
     *
     * The caller keeps a ledger of these so a refusal on a later package can say
     * what the run already applied. A dry run writes nothing and so can never
     * appear in that ledger.
     *
     * @return array{written: bool, committed: bool}
     */
    protected function syncPackage(string $direction, string $package): array
    {
        $checkout = PackageDocs::checkout($package);
        $site = PackageDocs::siteDirectory($package);
        $repositoryDocs = $checkout.'/docs';

        [$from, $to] = $direction === 'push'
            ? [$site, $repositoryDocs]
            : [$repositoryDocs, $site];

        $this->assertFresh($checkout);

        PackageDocs::assertClean($to);

        $page = $this->option('page') ?: null;
        $page = $page !== null && $page !== '' ? (string) $page : null;

        $plan = $this->plan($direction, $package, $from, $to, $page);

        // Descriptive keys are checked after plan() and before anything is
        // written. plan() is where outbound() refuses a page whose governance this
        // site cannot answer, and that is the more specific complaint of the two:
        // a page missing both gets told about the field only this site can set.
        // plan() only reads, so nothing has moved either way at this point.
        if ($direction === 'pull') {
            $incoming = $this->markdown($from);

            if ($page !== null) {
                $incoming = isset($incoming[$page]) ? [$page => $incoming[$page]] : $incoming;
            }

            $this->assertDescriptiveKeys($direction, $package, $incoming);
        }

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
            return ['written' => false, 'committed' => false];
        }

        if (! is_dir($to) && ! mkdir($to, 0755, true) && ! is_dir($to)) {
            throw new RuntimeException("Could not create {$to}.");
        }

        $written = 0;

        // What the destination held before this run, so a check that fails after
        // the write can be put back exactly, pages this run created included.
        $previous = [];

        foreach ($plan['copy'] as $id) {
            $target = $to.'/'.$id.'.md';
            $previous[$id] = is_file($target) ? (string) file_get_contents($target) : null;
        }

        foreach ($plan['copy'] as $id) {
            $markdown = $this->outbound($direction, $package, $from.'/'.$id.'.md', $to.'/'.$id.'.md');

            if (file_put_contents($to.'/'.$id.'.md', $markdown) === false) {
                throw new RuntimeException("Could not write {$to}/{$id}.md.");
            }

            $written++;
        }

        // Runs against what is now on disk, and before any commit: a docs check
        // that disagrees puts the tree back, so there is nothing to commit and no
        // half-synced package left dirty for whoever runs the command next.
        $this->lint($direction, $package, $to, $previous);

        $committed = $this->option('commit')
            ? $this->commit($direction, $checkout, $package)
            : false;

        return ['written' => $written > 0, 'committed' => $committed];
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
     * refuse is refused before that package has written anything. It does not
     * follow that the run wrote nothing: the packages before this one are
     * already applied, and only handle() knows that. Each message therefore says
     * which package nothing was written for, and never more than that.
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
                '  then sync again. Nothing was written for '.$package.'.',
            ]));
        }

        $site = $this->read($destination);
        $record = DocsGovernance::record($site);

        if ($record !== [] && DocsGovernance::lines($markdown) === null) {
            throw new RuntimeException(implode(PHP_EOL, [
                "pull {$package} refuses: {$id}.md arrives with no YAML frontmatter, so the governance of the",
                "  page here has nowhere to go: {$destination}.",
                '  Give that page a frontmatter block where it is written, then sync again.',
                '  Nothing was written for '.$package.'.',
            ]));
        }

        $unanswered = array_values(array_diff(DocsGovernance::keys($markdown), DocsGovernance::keys($site)));

        if ($unanswered !== []) {
            throw new RuntimeException(implode(PHP_EOL, [
                "pull {$package} refuses: {$id}.md carries ".implode(', ', $unanswered).
                    ' and the page here has no value to restore it from.',
                "  {$destination} has no such line to put back.",
                '  Set '.implode(' and ', $unanswered).' on the site page yourself. docs:sync copies prose,',
                '  it does not certify it. Nothing was written for '.$package.'.',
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
     * Refuse to read from, or write to, a package checkout that is not exactly
     * what its upstream holds.
     *
     * A pull copies the working tree, not origin, so a checkout sitting behind
     * its branch copies older prose over newer site pages and reports no deletes
     * at all — the sync looks like a no-op while it regresses content. A push
     * onto that same checkout writes into history that has already moved.
     *
     * --force does not reach this gate. The one case it does not check is a
     * checkout with no origin remote at all, where there is nothing to compare
     * against; that says so out loud rather than passing silently.
     */
    protected function assertFresh(string $checkout): void
    {
        if (! PackageDocs::hasOrigin($checkout)) {
            $this->line('  warning: '.$checkout.' has no origin remote, so docs:sync could not check that it is current.');

            return;
        }

        PackageDocs::assertFresh($checkout);
    }

    /**
     * Every page a pull would write must carry the descriptive frontmatter the
     * package owns: the seven keys whose truth-maker is that package's code
     * (STYLE.md, "Documentation ownership"). Nothing else validates that corpus
     * — the site's own is held to ten keys by DocsContentTest — so a package page
     * used to arrive with whatever its author happened to type, and the site
     * found out one broken page per commit.
     *
     * The three governance keys are deliberately not checked here and are not
     * this corpus's to satisfy: outbound() puts the site's own values back, so
     * whatever a package page says about status is not evidence about anything.
     *
     * A page with no frontmatter block at all is left to outbound(), which has a
     * more specific thing to say about it, and to the post-write check below if
     * the copy turns out to break a site rule anyway.
     *
     * @param  array<string, string>  $pages
     */
    protected function assertDescriptiveKeys(string $direction, string $package, array $pages): void
    {
        $offenders = [];

        foreach ($pages as $id => $path) {
            $frontmatter = $this->frontmatter($path);

            if ($frontmatter === null) {
                continue;
            }

            $missing = array_values(array_diff(PackageDocs::DESCRIPTIVE_KEYS, array_keys($frontmatter)));

            if ($missing !== []) {
                $offenders[] = $id.'.md is missing '.implode(', ', $missing);
            }
        }

        if ($offenders === []) {
            return;
        }

        $report = [
            $direction.' '.$package.' refuses: '.count($offenders).' page(s) it would write do not carry',
            '  the descriptive frontmatter the package writes ('.implode(', ', PackageDocs::DESCRIPTIVE_KEYS).'):',
        ];

        foreach ($offenders as $offender) {
            $report[] = '  - '.$offender;
        }

        if ($this->option('force')) {
            $report[] = '  --force: copying them as they are. This is the only thing --force does.';
            $this->line(implode(PHP_EOL, $report));

            return;
        }

        $report[] = '  Write the keys into the page where the page is written, then sync again.';
        $report[] = '  Nothing was written for '.$package.'. --force copies these pages anyway and buys nothing else:';
        $report[] = '  not freshness, not a delete, not a passing check.';

        throw new RuntimeException(implode(PHP_EOL, $report));
    }

    /**
     * Frontmatter as a mapping, or null when the page has none or it does not parse.
     *
     * DocsGovernance works on raw lines on purpose, so that untouched bytes stay
     * untouched. This needs the keys themselves, which is a different question.
     *
     * @return ?array<string, mixed>
     */
    protected function frontmatter(string $file): ?array
    {
        $markdown = $this->read($file);

        if (! preg_match('/^---\n(.*?)\n---(\n|$)/s', $markdown, $match)) {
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
     * Re-run the site's own docs checks against the tree a pull has just written,
     * and put that tree back if they disagree. A copy can be byte-perfect and
     * still be wrong for this site; until now that surfaced as a red suite after
     * the commit had already been made.
     *
     * A check that never reports — timed out, killed, unable to start — counts as
     * a failure. Silence is not evidence that the tree is fine.
     *
     * @param  array<string, ?string>  $previous
     */
    protected function lint(string $direction, string $package, string $to, array $previous): void
    {
        if ($direction !== 'pull' || ! $this->lintRequested()) {
            return;
        }

        $configured = $this->option('lint-command');
        $configured = $configured === null || $configured === '' ? null : (string) $configured;

        $displayed = $configured ?? "php artisan test --filter 'Docs(Content|Registry)Test'";

        $command = $configured !== null
            ? Process::fromShellCommandline($configured, base_path())
            : new Process([PHP_BINARY, base_path('artisan'), 'test', '--filter', 'Docs(Content|Registry)Test'], base_path());

        $timeout = $this->option('lint-timeout');
        $timeout = $timeout === null || $timeout === '' ? self::LINT_TIMEOUT : (float) $timeout;
        $command->setTimeout($timeout);

        $this->line('  checking ('.$displayed.')');

        try {
            $command->run();
            $passed = $command->isSuccessful();
            $report = trim($command->getOutput())."\n".trim($command->getErrorOutput());
        } catch (Throwable $failure) {
            $passed = false;
            $report = 'The check did not report: '.$failure->getMessage();
        }

        if ($passed) {
            $this->line('  check passed');

            return;
        }

        $residue = $this->restore($to, $previous);

        if ($residue !== []) {
            throw new RuntimeException(implode(PHP_EOL, array_merge(
                [
                    "pull {$package} refuses: the docs checks failed, and this run could not put every",
                    "  file back. Nothing was committed for {$package}, but these pages are still",
                    '  modified by it, so do not trust the tree until they are sorted out:',
                ],
                array_map(fn (string $path) => '  - '.$path, $residue),
                ['  Discard or fix them, then sync again. The checks said:', $report],
            )));
        }

        throw new RuntimeException(implode(PHP_EOL, [
            "pull {$package} refuses: the docs checks failed against the tree it just wrote, so every",
            "  file has been put back and nothing was committed for {$package}:",
            $report,
        ]));
    }

    /**
     * Whether the post-write check runs for this invocation.
     *
     * A test suite driving docs:sync is not the operator running it, and the
     * check would start a second suite inside the first, so it stays off while
     * tests run unless --lint asks for it. In a real run it is on unless
     * --skip-lint says otherwise, and that says so on the way out.
     */
    protected function lintRequested(): bool
    {
        if ($this->option('skip-lint')) {
            $this->line('  warning: --skip-lint, the pages this pull wrote were not checked.');

            return false;
        }

        if ($this->option('lint')) {
            return true;
        }

        return ! $this->laravel->runningUnitTests();
    }

    /**
     * Put back exactly the files this run touched, including the pages it created,
     * and report the ones that did not go back.
     *
     * The rollback is the only place this command acts after a write, so it is the
     * one refusal whose reassurance has to be earned rather than assumed: a page
     * that stayed modified is not covered by "nothing was written", and handle()'s
     * ledger cannot name it either, because a package is recorded only once
     * syncPackage() returns. A failed write here also never reaches the `=== false`
     * check — Laravel turns the warning into an ErrorException first — so each path
     * is caught and verified by reading the file back instead.
     *
     * @param  array<string, ?string>  $previous
     * @return list<string> pages still holding what this run wrote
     */
    protected function restore(string $to, array $previous): array
    {
        $residue = [];

        foreach ($previous as $id => $contents) {
            $path = $to.'/'.$id.'.md';

            try {
                if ($contents === null) {
                    if (is_file($path) && ! @unlink($path)) {
                        $residue[] = $path.' (created by this run, still there)';
                    }

                    continue;
                }

                file_put_contents($path, $contents);
            } catch (Throwable $exception) {
                $residue[] = $path.' ('.trim($exception->getMessage()).')';

                continue;
            }

            if ((string) @file_get_contents($path) !== $contents) {
                $residue[] = $path.' (still holds what this run wrote)';
            }
        }

        return $residue;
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
            // destination to restore governance from, and this package's plan
            // has to fail before a single one of its files has been written.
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

    /**
     * Commit the synced markdown, and report whether a commit was made: the
     * ledger in handle() distinguishes a package whose files were written from
     * one whose files were also committed, because only the second is already
     * in a repository's history when a later package refuses.
     */
    protected function commit(string $direction, string $checkout, string $package): bool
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

            return false;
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

        return true;
    }
}
