<?php

namespace App\Console\Commands;

use App\Support\DocsGovernance;
use App\Support\DocsSyncRefusal;
use App\Support\DocsSyncRunFailure;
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
 * A run is two passes. The advisory pass reads every package the operator asked
 * for and reports every one of them it would refuse, then stops if there is
 * anything to report: a run that would refuse on the second package is told
 * about before the first is touched. That is the whole reason it exists — the
 * sequential shape stopped at the first offender and printed nothing whatever
 * about the packages it never reached, so half of the default scope went
 * permanently unexamined. The apply pass then works through the packages one at a
 * time, re-running every gate next to the byte it protects, the plan included.
 * Bytes planned in the advisory pass never reach a write, because assertFresh()
 * fetches each checkout's origin and six upstreams is six facts a third party can
 * move while this command stands between the two passes.
 *
 * A run is still not one transaction, and no flag makes it one: a refusal on the
 * third package leaves the first two applied and committed. What a failed run did
 * apply is therefore not left to inference. Unless every package it was given
 * ended applied or unchanged, the last thing this command writes is a block that
 * names each package and what became of it — `applied committed <sha>`, `applied
 * written, not committed`, `unchanged`, `refused <one-line reason>`, or
 * `not evaluated`, which is the one disposition that claims nothing about the
 * package printed against it. Only a run that wrote nothing at all may say so
 * without naming the states that sentence covers.
 *
 * An event can also belong to the run rather than to any package — a commit that
 * landed, and a push of it that failed. The package keeps the disposition that is
 * true of it and the failure gets a line of its own, because a run can have
 * applied everything it was asked to and still have failed. That is what
 * `DocsSyncRunFailure` carries, and it is deliberately not a refusal.
 */
class SyncDocs extends Command
{
    /**
     * A docs test suite that hangs is treated as a failure, not as a pass, so
     * the ceiling has to be generous enough for the real suite.
     */
    protected const LINT_TIMEOUT = 600;

    // The only dispositions a package may end a run with. There is no sixth:
    // `not evaluated` exists so that a package this run never reached does not
    // have to borrow a word — `ok`, `clean`, `unchanged` — that would claim
    // something nobody checked.
    private const APPLIED = 'applied';

    private const UNCHANGED = 'unchanged';

    private const REFUSED = 'refused';

    private const NOT_EVALUATED = 'not evaluated';

    protected $signature = 'docs:sync
        {direction : push (this site onto the package) or pull (the package onto this site)}
        {package? : core, ui, api, sdk, testing, or client. Required for push. Omit for pull to sync all of them.}
        {--page= : Copy this one page and leave every other file alone}
        {--dry-run : Read every package asked for and print what this run would do, writing nothing. Exits 1 if any of them would refuse}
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

        /*
         * Pass one: read every package this run was asked for, and report every
         * package it would refuse, before any of them is written to. A push names
         * one package by construction, so there is no cross-package refusal for
         * it to discover; a dry run is this pass and nothing else, which is why
         * the copy list is printed from here when --dry-run is set.
         */
        if ($direction === 'pull' || $this->option('dry-run')) {
            $refusals = $this->advisoryPass($direction, $names, (bool) $this->option('dry-run'));

            foreach ($refusals as $refusal) {
                $this->error($refusal->getMessage());
            }

            if ($refusals !== []) {
                return $this->stopped($this->refusedBeforeWriting($names, $refusals));
            }

            if ($this->option('dry-run')) {
                return self::SUCCESS;
            }
        }

        $run = $this->applyPass($direction, $names);

        return $this->finish($run['packages'], $run['failure']);
    }

    /**
     * Pass one over every requested package, reporting each refusal instead of
     * stopping at the first one.
     *
     * What this pass learns is not reusable, and the signature makes that the
     * only thing it can hand back. A plan is a claim about the tree it was read
     * from; assertFresh() fetches each checkout's origin every time it runs, and
     * six packages means six upstreams anyone can move while this command stands
     * between the two passes. Holding a plan across that gap would trade a real
     * risk for one saved directory scan.
     *
     * @param  list<string>  $names
     * @return array<string, DocsSyncRefusal> package => its refusal, in asked-for order
     */
    protected function advisoryPass(string $direction, array $names, bool $verbose): array
    {
        $refusals = [];

        foreach ($names as $name) {
            try {
                $this->inspect($direction, $name, $verbose);
            } catch (Throwable $exception) {
                $refusals[$name] = DocsSyncRefusal::wrapped($name, $exception);
            }
        }

        return $refusals;
    }

    /**
     * Everything pass one can learn about one package without writing: its
     * checkout, the governance of each page a pull would bring in, and the
     * descriptive keys those pages carry.
     *
     * Freshness and cleanliness are deliberately absent. They are claims about a
     * moment, and the moment a write needs an answer for is the moment it happens
     * in, so the apply pass asks them again next to the byte. That is also why
     * dropping this pass for a single package weakens nothing: every gate here is
     * run again by the apply pass before that pass writes a file.
     */
    protected function inspect(string $direction, string $package, bool $verbose): void
    {
        $checkout = PackageDocs::checkout($package);

        [$from, $to] = $this->directions($direction, $checkout, $package);

        $page = $this->page();

        $plan = $this->plan($direction, $package, $from, $to, $page);

        if ($direction === 'pull') {
            $this->assertDescriptiveKeys($direction, $package, $this->incoming($from, $page), $verbose);
        }

        if ($verbose) {
            $this->report($direction, $package, $checkout, $plan);
        }
    }

    /**
     * Pass two: apply the packages one at a time, in the order they were asked
     * for, and stop at the first one that refuses. The packages after it are
     * reported as not evaluated, which is the only thing that is true about them.
     *
     * A package that applied and committed, and then failed the push of that
     * commit, is the one event in this loop that is not a refusal. It cannot be
     * filed as one: the pages are committed history in the destination, so the
     * ledger line is the true one and the failure travels separately as the run's
     * own, in `failure`. Folding it into a refusal is what printed `0 packages
     * applied` and `Nothing was written.` over a commit sitting in `git log`.
     *
     * @param  list<string>  $names
     * @return array{packages: array<string, array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}>, failure: ?string}
     */
    protected function applyPass(string $direction, array $names): array
    {
        $dispositions = [];
        $failure = null;
        $stopped = false;

        foreach ($names as $name) {
            if ($stopped) {
                $dispositions[$name] = $this->notEvaluated();

                continue;
            }

            try {
                $dispositions[$name] = $this->syncPackage($direction, $name);
            } catch (DocsSyncRunFailure $run) {
                $this->error($run->getMessage());

                $dispositions[$name] = $this->applied($run->sha, $run->pages);

                $failure = $run->reason;

                $stopped = true;
            } catch (Throwable $exception) {
                $refusal = DocsSyncRefusal::wrapped($name, $exception);

                $this->error($refusal->getMessage());

                $dispositions[$name] = $this->refusedBy($refusal);

                $stopped = true;
            }
        }

        return ['packages' => $dispositions, 'failure' => $failure];
    }

    /**
     * The ledger for a run that stopped in pass one. Whoever would have refused
     * is named; nobody else is claimed for.
     *
     * The packages pass one read and found nothing to report on are printed as
     * `not evaluated`, and that is a decision rather than an oversight. The word
     * evaluates in this ledger means *evaluated for application*, and after an
     * advisory stop no package was evaluated for application — including the ones
     * that were read. Say `read, nothing to report` instead and the block would be
     * claiming that pass one checks what apply() checks, which it does not:
     * cleanliness and freshness are claims about the moment of writing, and pass
     * one never certifies a package clean, it only declines to name it. So the
     * understatement is the true one, and it is pinned at the fixture where five
     * real checkouts are read clean and still print `not evaluated`
     * (DocsSyncTest::test_a_dry_run_that_would_refuse_reports_the_refusal_and_writes_nothing).
     *
     * @param  list<string>  $names
     * @param  array<string, DocsSyncRefusal>  $refusals
     * @return array<string, array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}>
     */
    protected function refusedBeforeWriting(array $names, array $refusals): array
    {
        $dispositions = [];

        foreach ($names as $name) {
            $dispositions[$name] = isset($refusals[$name])
                ? $this->refusedBy($refusals[$name])
                : $this->notEvaluated();
        }

        return $dispositions;
    }

    /**
     * The four dispositions a package can end with, so that the words in the
     * report are written in exactly one place each.
     *
     * @return array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}
     */
    protected function refusedBy(DocsSyncRefusal $refusal): array
    {
        return [
            'state' => self::REFUSED,
            'reason' => $refusal->reason,
            'sha' => null,
            'pages' => 0,
            'residue' => $refusal->residue,
        ];
    }

    /**
     * @return array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}
     */
    protected function notEvaluated(): array
    {
        return ['state' => self::NOT_EVALUATED, 'reason' => null, 'sha' => null, 'pages' => 0, 'residue' => 0];
    }

    /**
     * @return array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}
     */
    protected function unchanged(): array
    {
        return ['state' => self::UNCHANGED, 'reason' => null, 'sha' => null, 'pages' => 0, 'residue' => 0];
    }

    /**
     * @return array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}
     */
    protected function applied(?string $sha, int $pages): array
    {
        return ['state' => self::APPLIED, 'reason' => null, 'sha' => $sha, 'pages' => $pages, 'residue' => 0];
    }

    /**
     * A run that carried every package to applied or unchanged, and hit nothing
     * above them, succeeded. Anything else prints the block and fails, so an exit
     * status of 1 and the account of what did not happen always arrive together.
     *
     * `failure` is the one reason that is not visible in the dispositions: a
     * package can be fully accounted for — applied, and committed — and the run
     * still be the one that failed, because what failed was the push after the
     * commit. It arrives as the printed line rather than as a disposition, and it
     * fails the run on its own. That is what keeps an exit status of 1 from ever
     * passing silently: it is either a package named in the block below it, or
     * this, whose words were printed where they happened.
     *
     * The boundary is the requested scope: the argument guards above handle()
     * returns from fail before any package has been asked for, so they have no
     * dispositions to name. Once packages have been asked for, neither the exit
     * status nor the block can appear without the other.
     *
     * @param  array<string, array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}>  $dispositions
     */
    protected function finish(array $dispositions, ?string $failure = null): int
    {
        foreach ($dispositions as $disposition) {
            if ($disposition['state'] === self::REFUSED || $disposition['state'] === self::NOT_EVALUATED) {
                return $this->stopped($dispositions);
            }
        }

        return $failure === null ? self::SUCCESS : $this->stopped($dispositions);
    }

    /**
     * Print the run's account and leave. This is the last thing the command
     * writes, because it is the only sentence in a failed run that is about the
     * run rather than about the one package that refused. A failure the run itself
     * suffered — the push that did not land — is printed where it happened, before
     * this, so the account of every package still ends the run.
     *
     * @param  array<string, array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}>  $dispositions
     */
    protected function stopped(array $dispositions): int
    {
        $this->error($this->dispositionBlock($dispositions));

        return self::FAILURE;
    }

    /**
     * What this run did, package by package.
     *
     * Every number here is read out of the dispositions, which are the loop's own
     * record of what it did. None of it is looked up again from git or the
     * filesystem on the way out, because a look taken now measures whatever has
     * happened since this run, not this run.
     *
     * @param  array<string, array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}>  $dispositions
     */
    protected function dispositionBlock(array $dispositions): string
    {
        $applied = 0;
        $refused = 0;
        $notEvaluated = 0;
        $residue = 0;
        $width = 0;

        foreach ($dispositions as $package => $disposition) {
            $width = max($width, strlen((string) $package));

            if ($disposition['state'] === self::APPLIED) {
                $applied++;
            } elseif ($disposition['state'] === self::REFUSED) {
                $refused++;
            } elseif ($disposition['state'] === self::NOT_EVALUATED) {
                $notEvaluated++;
            }

            $residue += $disposition['residue'];
        }

        $lines = [
            'docs:sync stopped. '.$applied.' '.($applied === 1 ? 'package' : 'packages').' applied, '
                .$refused.' refused, '.$notEvaluated.' not evaluated.',
        ];

        foreach ($dispositions as $package => $disposition) {
            $lines[] = '  '.str_pad((string) $package, $width).'  '.$this->disposition($disposition);
        }

        return implode(PHP_EOL, array_merge(
            $lines,
            $this->reassurance($applied, $dispositions, $residue),
        ));
    }

    /**
     * One package's disposition as one line. There is no default arm: a
     * disposition outside the four this command hands out is a bug, and printing
     * `not evaluated` for it would be a report that lied.
     *
     * @param  array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}  $disposition
     */
    protected function disposition(array $disposition): string
    {
        return match ($disposition['state']) {
            self::APPLIED => 'applied  '
                .($disposition['sha'] !== null ? 'committed '.$disposition['sha'] : 'written, not committed')
                .'  ('.$disposition['pages'].' '.($disposition['pages'] === 1 ? 'page' : 'pages').')',
            self::UNCHANGED => 'unchanged',
            self::REFUSED => 'refused  '.$disposition['reason'],
            self::NOT_EVALUATED => 'not evaluated',
        };
    }

    /**
     * The sentence that closes the block, derived from what the run did rather
     * than chosen per scenario, so that there is one message and not a family of
     * them.
     *
     * Only a run that wrote nothing and left nothing behind may say `Nothing was
     * written.` unqualified — and a run that wrote pages it could not put back
     * may not say it at all, however few packages it applied.
     *
     * @param  array<string, array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}>  $dispositions
     * @return list<string>
     */
    protected function reassurance(int $applied, array $dispositions, int $residue): array
    {
        if ($applied === 0) {
            $paragraph = $residue === 0
                ? 'Nothing was written.'
                : 'Nothing was committed. The refusal above names files this run wrote that it could not put '
                    .'back, so the tree it left is not the tree it found.';
        } else {
            $committed = true;

            foreach ($dispositions as $disposition) {
                if ($disposition['state'] === self::APPLIED && $disposition['sha'] === null) {
                    $committed = false;
                }
            }

            $paragraph = ($committed
                ? 'applied pages are already committed in their destination repository; this run will not undo '
                    .'them. '
                : 'applied pages are written in their destination repository as the lines above record them, and '
                    .'this run will not undo them. ')
                .'Nothing was written for the packages listed as refused or not evaluated.';
        }

        return array_map(
            static fn (string $line): string => '  '.$line,
            explode(PHP_EOL, wordwrap($paragraph, 76, PHP_EOL, true)),
        );
    }

    /**
     * Where this run reads from and where it writes to.
     *
     * @return array{0: string, 1: string}
     */
    protected function directions(string $direction, string $checkout, string $package): array
    {
        $site = PackageDocs::siteDirectory($package);

        return $direction === 'push'
            ? [$site, $checkout.'/docs']
            : [$checkout.'/docs', $site];
    }

    protected function page(): ?string
    {
        $page = $this->option('page') ?: null;

        return $page !== null && $page !== '' ? (string) $page : null;
    }

    /**
     * The pages a pull would bring in, before the plan narrows them down.
     *
     * @return array<string, string>
     */
    protected function incoming(string $from, ?string $page): array
    {
        $incoming = $this->markdown($from);

        return $page === null || ! isset($incoming[$page]) ? $incoming : [$page => $incoming[$page]];
    }

    /**
     * What a plan would do, printed by whichever pass is doing the reporting.
     *
     * @param  array{copy: list<string>, keep: list<string>}  $plan
     */
    protected function report(string $direction, string $package, string $checkout, array $plan): void
    {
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
    }

    /**
     * Apply one package, and return what that did.
     *
     * The gates run in the order that keeps each one honest about the moment it
     * speaks for: assertFresh() fetches this checkout's origin, assertClean()
     * looks at the destination, and the plan is built after both, from the trees
     * they just described. Nothing is carried over from the advisory pass: a plan
     * is a claim about the tree it was read from, and by now that tree is
     * whoever-wants-to-move-it, so the bytes it described must never reach a write.
     *
     * @return array{state: string, reason: ?string, sha: ?string, pages: int, residue: int}
     */
    protected function syncPackage(string $direction, string $package): array
    {
        $checkout = PackageDocs::checkout($package);

        [$from, $to] = $this->directions($direction, $checkout, $package);

        $this->assertFresh($checkout);

        PackageDocs::assertClean($to);

        $page = $this->page();

        $plan = $this->plan($direction, $package, $from, $to, $page);

        // Descriptive keys are checked after plan() and before anything is
        // written. plan() is where outbound() refuses a page whose governance this
        // site cannot answer, and that is the more specific complaint of the two:
        // a page missing both gets told about the field only this site can set.
        // plan() only reads, so nothing has moved either way at this point. The
        // advisory pass ran this gate too, and running it again here is the point:
        // this is the pass that writes, so this is the pass that has to be right.
        if ($direction === 'pull') {
            $this->assertDescriptiveKeys($direction, $package, $this->incoming($from, $page));
        }

        $this->report($direction, $package, $checkout, $plan);

        // The count and the write below read the same array, so the number in the
        // report is the number of files this call copied, and not a figure taken
        // afterwards from a plan that no longer describes anything.
        $pages = count($plan['copy']);

        if (! is_dir($to) && ! mkdir($to, 0755, true) && ! is_dir($to)) {
            throw new RuntimeException("Could not create {$to}.");
        }

        // What the destination held before this run, so a check that fails after
        // the write can be put back exactly, pages this run created included.
        $previous = [];

        foreach ($plan['copy'] as $id) {
            $target = $to.'/'.$id.'.md';
            $previous[$id] = is_file($target) ? (string) file_get_contents($target) : null;
        }

        // A failed write is the one refusal this command cannot describe from the
        // plan, because the pages before it in the loop are already on disk. So it
        // is handled the way lint() handles a failed check: put the tree back
        // first, then report the state of the tree. `Nothing was written.` is a
        // claim about the destination, not about the intention, and only a run that
        // finished the rollback has earned it. There is no `=== false` test here
        // because Laravel turns the warning into an ErrorException before a return
        // value exists, which is the same reason restore() reads each file back
        // rather than trusting one.
        $writing = null;

        try {
            foreach ($plan['copy'] as $id) {
                $writing = $id;

                $markdown = $this->outbound($direction, $package, $from.'/'.$id.'.md', $to.'/'.$id.'.md');

                file_put_contents($to.'/'.$id.'.md', $markdown);
            }
        } catch (Throwable $failure) {
            $residue = $this->restore($to, $previous);

            if ($failure instanceof DocsSyncRefusal && $residue === []) {
                // The package's own refusal, and nothing to add to it: every page
                // this call had written is back as this run found it.
                throw $failure;
            }

            $page = ($writing ?? 'a page').'.md';

            throw $this->refusedAfterWriting(
                $direction,
                $package,
                $failure instanceof DocsSyncRefusal
                    ? rtrim($failure->reason, '. ').' ('.$page.' was already written)'
                    : $page.' could not be written',
                $failure,
                $residue,
            );
        }

        // Runs against what is now on disk, and before any commit: a docs check
        // that disagrees puts the tree back, so there is nothing to commit and no
        // half-synced package left dirty for whoever runs the command next.
        $this->lint($direction, $package, $to, $previous);

        $sha = null;

        if ($this->option('commit')) {
            // A commit can fail after the pages are written and staged: a hook that
            // refuses, an identity that is not configured, a repository in the
            // middle of something else. Those pages are this run's work sitting in
            // somebody else's tree, which is the state this command may not describe
            // as "nothing was written", so they go back before the refusal is
            // raised. What `git add` staged goes back with them: assertClean()
            // established the destination was clean when this package started, so
            // anything staged in it belongs to this run.
            $top = PackageDocs::gitTop($to);
            $head = PackageDocs::shortCommit($top);

            try {
                $sha = $this->commit($direction, $checkout, $package);
            } catch (Throwable $failure) {
                $landed = PackageDocs::shortCommit($top);

                if ($landed !== $head) {
                    // HEAD moved, so the commit this run asked for is history in
                    // the destination and what failed is the push of it. Neither of
                    // the two paths that were open here is sayable: putting the
                    // files back would leave a tree disagreeing with a commit this
                    // run did make, and a plain refusal would print `0 packages
                    // applied` and `Nothing was written.` above that commit. So the
                    // package is accounted for as what it was — applied, committed —
                    // and the failure the run suffered is carried out separately, to
                    // be stopped on and reported at the end. The richer word
                    // `committed, not pushed` is still t_4db9826d's to mint.
                    throw DocsSyncRunFailure::committedNotPushed(
                        $direction,
                        $package,
                        $landed,
                        $pages,
                        $top,
                        $failure,
                    );
                }

                $unstaged = new Process(
                    ['git', 'reset', '--quiet', '--', PackageDocs::relative($top, $to)],
                    $top,
                );
                $unstaged->run();

                $residue = $this->restore($to, $previous);

                if (! $unstaged->isSuccessful()) {
                    $residue[] = $top.' (this run staged pages it could not unstage: '
                        .trim($unstaged->getErrorOutput()).')';
                }

                throw $this->refusedAfterWriting(
                    $direction,
                    $package,
                    'the commit this run asked for failed',
                    $failure,
                    $residue,
                );
            }
        }

        return $pages === 0
            ? $this->unchanged()
            : $this->applied($sha, $pages);
    }

    /**
     * Refuse for a failure that arrived after this run had already written a page,
     * with the message carrying the state of the tree rather than the intention.
     *
     * `$what` is the one-line complaint (`policies.md could not be written`), and
     * the residue counted here is the one the run's closing sentence is read out
     * of: past this point nothing may conclude that the destination is as this run
     * found it without the rollback having proved it.
     *
     * @param  list<string>  $residue
     */
    protected function refusedAfterWriting(string $direction, string $package, string $what, Throwable $failure, array $residue): DocsSyncRefusal
    {
        return DocsSyncRefusal::raised(
            $package,
            $residue === []
                ? $what.'; every file this run touched is back as it was found.'
                : $what.', and this run could not put '.count($residue).' of the files it wrote back.',
            array_merge(
                $residue === []
                    ? [
                        "{$direction} {$package} refuses: {$what}, and every file this run touched",
                        '  is back as it was found. Nothing was committed. What the command said:',
                    ]
                    : array_merge([
                        "{$direction} {$package} refuses: {$what}, and this run could not put every",
                        '  file back. Nothing was committed for '.$package.', but these pages still',
                        '  hold what this run wrote:',
                    ], array_map(fn (string $path) => '  - '.$path, $residue), [
                        '  Discard or fix them, then sync again. What the command said:',
                    ]),
                [$failure->getMessage()],
            ),
            count($residue),
        );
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
     * It runs in both passes and again while writing, so a page it would refuse
     * is refused before any page of this package has been written — and, because
     * the advisory pass runs it over every package first, before any page has
     * been written in a run this command intends to refuse. What it still cannot
     * say is anything about the rest of the run: a repository-state refusal in
     * the apply pass can arrive after an earlier package was committed, and only
     * handle() knows that. Each message therefore names the package nothing was
     * written for, and never more than that; the block this command ends with is
     * what says what happened to the others.
     */
    protected function outbound(string $direction, string $package, string $source, string $destination): string
    {
        $markdown = $this->read($source);

        if ($direction === 'push') {
            return DocsGovernance::strip($markdown);
        }

        $id = basename($destination, '.md');

        if (! is_file($destination)) {
            throw DocsSyncRefusal::raised($package, "{$id}.md has no page here to restore governance from.", [
                "pull {$package} refuses: {$id}.md has no page here to restore governance from.",
                "  The package has {$source} and this site has no {$destination}.",
                '  docs:sync will not invent a status: someone who has checked the feature sets status,',
                '  tracking_task and editorial_status on the site page by hand.',
                '  Add the page, its docs/nav.json entry and its docs/registry.json row in one commit,',
                '  then sync again. Nothing was written for '.$package.'.',
            ]);
        }

        $site = $this->read($destination);
        $record = DocsGovernance::record($site);

        if ($record !== [] && DocsGovernance::lines($markdown) === null) {
            throw DocsSyncRefusal::raised(
                $package,
                "{$id}.md arrives with no YAML frontmatter, so the governance of the page here has nowhere to go.",
                [
                    "pull {$package} refuses: {$id}.md arrives with no YAML frontmatter, so the governance of the",
                    "  page here has nowhere to go: {$destination}.",
                    '  Give that page a frontmatter block where it is written, then sync again.',
                    '  Nothing was written for '.$package.'.',
                ],
            );
        }

        $unanswered = array_values(array_diff(DocsGovernance::keys($markdown), DocsGovernance::keys($site)));

        if ($unanswered !== []) {
            $carries = implode(', ', $unanswered);

            throw DocsSyncRefusal::raised(
                $package,
                "{$id}.md carries {$carries} and the page here has no value to restore it from.",
                [
                    "pull {$package} refuses: {$id}.md carries {$carries} "
                        .'and the page here has no value to restore it from.',
                    "  {$destination} has no such line to put back.",
                    '  Set '.implode(' and ', $unanswered).' on the site page yourself. docs:sync copies prose,',
                    '  it does not certify it. Nothing was written for '.$package.'.',
                ],
            );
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
     * Both passes run this gate. `$announce` says whether this is the pass whose
     * output the operator reads as what will happen — the apply pass, or a dry
     * run's advisory one — so the --force note is printed once per run and not
     * once per pass that happened to look at the same page.
     *
     * @param  array<string, string>  $pages
     */
    protected function assertDescriptiveKeys(
        string $direction,
        string $package,
        array $pages,
        bool $announce = true,
    ): void {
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
            if ($announce) {
                $report[] = '  --force: copying them as they are. This is the only thing --force does.';
                $this->line(implode(PHP_EOL, $report));
            }

            return;
        }

        $report[] = '  Write the keys into the page where the page is written, then sync again.';
        $report[] = '  Nothing was written for '.$package.'. --force copies these pages anyway and buys nothing else:';
        $report[] = '  not freshness, not a delete, not a passing check.';

        throw DocsSyncRefusal::raised(
            $package,
            count($offenders).' page(s) it would write do not carry the descriptive frontmatter the package writes.',
            $report,
        );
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
            throw DocsSyncRefusal::raised(
                $package,
                'the docs checks failed, and this run could not put '.count($residue)
                    .' of the files it wrote back.',
                array_merge(
                    [
                        "pull {$package} refuses: the docs checks failed, and this run could not put every",
                        "  file back. Nothing was committed for {$package}, but these pages are still",
                        '  modified by it, so do not trust the tree until they are sorted out:',
                    ],
                    array_map(fn (string $path) => '  - '.$path, $residue),
                    ['  Discard or fix them, then sync again. The checks said:', $report],
                ),
                count($residue),
            );
        }

        throw DocsSyncRefusal::raised(
            $package,
            'the docs checks failed against the tree it just wrote, so every file has been put back and '
                ."nothing was committed for {$package}.",
            [
                "pull {$package} refuses: the docs checks failed against the tree it just wrote, so every",
                "  file has been put back and nothing was committed for {$package}:",
                $report,
            ],
        );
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
     * Put back the files this run changed, including the pages it created, and
     * report the ones that did not go back.
     *
     * The rollback is the only place this command acts after a write, so it is the
     * one refusal whose reassurance has to be earned rather than assumed: a page
     * that stayed modified is not covered by "nothing was written", and handle()'s
     * ledger cannot name it either, because a package is recorded only once
     * syncPackage() returns. A failed write here also never reaches the `=== false`
     * check — Laravel turns the warning into an ErrorException first — so each path
     * is caught and verified by reading the file back instead.
     *
     * A page already holding what it held before this run is not residue, and it
     * has to be checked rather than assumed: when a write fails on the page it
     * could not open, the pages before it were written and the page itself was
     * not. Counting that page would blame this run for a file it never touched,
     * and the count it feeds is the one that decides whether the run may say
     * `Nothing was written.`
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

                if (is_file($path) && (string) @file_get_contents($path) === $contents) {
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
     * Commit the synced markdown, and return the short hash of the commit this
     * run made — or null when it made none. The ledger prints `committed <sha>`
     * for a package whose files are already in a repository's history and
     * `written, not committed` for a package whose files are not, and only the
     * first of those may print a hash: a run that committed nothing has no sha to
     * name, so the two states cannot be confused by an empty field.
     */
    protected function commit(string $direction, string $checkout, string $package): ?string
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

            return null;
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

        return PackageDocs::shortCommit($top);
    }
}
