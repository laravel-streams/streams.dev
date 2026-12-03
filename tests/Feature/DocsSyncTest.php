<?php

namespace Tests\Feature;

use App\Console\Commands\SyncDocs;
use App\Support\DocsGovernance;
use App\Support\PackageDocs;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * docs:sync moves prose in both directions and governance in neither.
 *
 * Both directions have destroyed work here. A pull deleted the site-only pages
 * this site wired up (core/authorization.md, sdk/onboard.md, sdk/tap.md); a
 * push deleted pages only the package had written; and both carried
 * status/tracking_task across the line that says who may set them, so a
 * package's `status: ready` reached a published page that means something else.
 *
 * The tests below are that line, plus the refusal that stands where a page has
 * no site value to restore, plus what a refusal may claim about the run that
 * raised it: packages are applied one after another, so a run that refuses on
 * the second has already applied the first. Every case runs against temp
 * fixtures: this suite never writes a real package repository.
 */
class DocsSyncTest extends TestCase
{
    /** @var list<string> */
    protected array $fixtures = [];

    /**
     * What each redirected variable held when the process came in, captured
     * before a test or the fixture can change it. `false` means it was unset, and
     * "unset" is itself something to put back.
     *
     * @var array<string, string|false>
     */
    protected array $ambient = [];

    /**
     * A page as this site writes it. The governance keys sit wherever the
     * author typed them, because a sync that re-sorts them is a sync that
     * rewrites a page it does not own.
     */
    protected const SITE_POLICY = <<<'MD'
        ---
        title: Policies
        status: partial
        nav_title: Policies
        description: What streams.dev has verified about policies.
        tracking_task: 255
        section: packages
        package: core
        order: 4
        tags:
            - policies
        editorial_status: reviewed
        ---

        Site policy prose.
        MD;

    /**
     * The same page in the package repository: prose it wrote, the seven
     * descriptive keys, and a readiness marker of its own that means nothing
     * here and is not aliased into anything that does.
     */
    protected const PACKAGE_POLICY = <<<'MD'
        ---
        title: Policies
        nav_title: Policies
        description: What policies do.
        section: packages
        package: core
        order: 4
        tags:
            - policies
        status: ready
        ---

        Package policy prose.
        MD;

    /** What push leaves in the package repository: this site's page, governance removed. */
    protected const POLICY_IN_PACKAGE_AFTER_PUSH = <<<'MD'
        ---
        title: Policies
        nav_title: Policies
        description: What streams.dev has verified about policies.
        section: packages
        package: core
        order: 4
        tags:
            - policies
        ---

        Site policy prose.
        MD;

    /** What pull leaves here: the package's prose, this site's governance back where it was. */
    protected const POLICY_ON_SITE_AFTER_PULL = <<<'MD'
        ---
        title: Policies
        status: partial
        nav_title: Policies
        description: What policies do.
        tracking_task: 255
        section: packages
        package: core
        order: 4
        tags:
            - policies
        editorial_status: reviewed
        ---

        Package policy prose.
        MD;

    /**
     * Every environment variable this class's fixture takes over: the site's docs
     * root, and one package checkout path per documented package.
     *
     * @return list<string>
     */
    protected function redirected(): array
    {
        $variables = ['STREAMS_DOCS_ROOT'];

        foreach (PackageDocs::names() as $name) {
            $variables[] = 'STREAMS_'.strtoupper($name).'_PATH';
        }

        return $variables;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Captured here, not inside fixture(), because a test that manufactures a
        // hostile environment sets it immediately before calling fixture(). A
        // snapshot taken after that would record the hostile value as the thing to
        // restore, and tearDown would hand the leak back to the next class.
        foreach ($this->redirected() as $variable) {
            $this->ambient[$variable] = getenv($variable);
        }
    }

    protected function tearDown(): void
    {
        // Put back exactly what was found, the way DocsSyncGuardsTest does: an
        // unset stays unset, a value comes back whole, and both putenv and $_ENV
        // are written because env() reads through either. The shape this replaces
        // was `putenv($variable)` with no `=`, which UNSETS — so as a restore it
        // deleted whatever the developer had exported, and every later class in
        // the same process then read an environment that looked clean because this
        // one had destroyed the evidence (t_953ca14d).
        foreach ($this->ambient as $variable => $value) {
            if ($value === false) {
                putenv($variable);
                unset($_ENV[$variable]);

                continue;
            }

            putenv($variable.'='.$value);
            $_ENV[$variable] = $value;
        }

        foreach ($this->fixtures as $path) {
            $this->removeTree($path);
        }

        parent::tearDown();
    }

    public function test_push_strips_the_governance_fields_the_site_owns(): void
    {
        $root = $this->fixture('2.0');
        $site = md5_file($root.'/site/core/policies.md');

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core'])->assertOk();

        // Byte for byte, minus exactly three lines. Not a reflow, not a
        // re-order, not the governance keys translated into something else.
        $this->assertSame(
            self::POLICY_IN_PACKAGE_AFTER_PUSH."\n",
            file_get_contents($root.'/repo/docs/policies.md')
        );
        $this->assertSame([], DocsGovernance::keys(file_get_contents($root.'/repo/docs/policies.md')));

        // The page this site wrote stays the page this site wrote.
        $this->assertSame($site, md5_file($root.'/site/core/policies.md'));
    }

    public function test_pull_restores_the_governance_fields_the_site_owns(): void
    {
        $root = $this->fixture('2.0');
        $this->removeFromPackage($root, 'helpers');

        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core'])->assertOk();

        // Package prose and description; status second in the block and
        // tracking_task mid-block, exactly as this site had written them; and
        // the package's own readiness marker shed rather than aliased.
        $site = file_get_contents($root.'/site/core/policies.md');

        $this->assertSame(self::POLICY_ON_SITE_AFTER_PULL."\n", $site);
        $this->assertStringNotContainsString('ready', $site);
    }

    public function test_push_keeps_pages_the_site_does_not_have(): void
    {
        $root = $this->fixture('2.0');

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core', '--dry-run' => true])
            ->expectsOutputToContain('copy policies.md')
            // One phrase per printed line: Laravel's output matcher satisfies a
            // single expectation per line, so a line is either named here or its
            // wording is checked in the CLI run, never twice here.
            ->expectsOutputToContain('keep helpers.md')
            // The plan must not offer a deletion at all. Matched on the action
            // column (`  copy `, `  keep `) so the sentence naming the promise in
            // prose cannot satisfy it by accident.
            ->doesntExpectOutputToContain('  delete ')
            ->assertOk();

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core'])->assertOk();

        // helpers.md is a page only the package wrote. Its absence from this
        // site is not a decision to remove it.
        $this->assertFileExists($root.'/repo/docs/helpers.md');
        $this->assertSame("stale\n", file_get_contents($root.'/repo/docs/helpers.md'));
    }

    public function test_pull_keeps_site_only_pages(): void
    {
        $root = $this->fixture('2.0');
        $this->removeFromPackage($root, 'helpers');

        $extra = file_get_contents($root.'/site/core/extra.md');
        $narrow = file_get_contents($root.'/site/core/narrow.md');

        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core', '--dry-run' => true])
            ->expectsOutputToContain('keep extra.md')
            ->expectsOutputToContain('keep narrow.md')
            ->doesntExpectOutputToContain('  delete ')
            ->assertOk();

        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core'])->assertOk();

        $this->assertSame($extra, file_get_contents($root.'/site/core/extra.md'));
        $this->assertSame($narrow, file_get_contents($root.'/site/core/narrow.md'));
    }

    public function test_pull_refuses_a_page_this_site_has_never_had(): void
    {
        $root = $this->fixture('2.0');
        $policies = file_get_contents($root.'/site/core/policies.md');

        // helpers.md carries no frontmatter and no governance at all, and is
        // still refused: the rule is about the missing destination, not about
        // what arrived, because a new page needs governance a tool cannot know.
        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core'])
            ->expectsOutputToContain('helpers.md has no page here to restore governance from')
            // Nothing was applied before this refusal — a single package,
            // refused while planning — so the run must not invent a history.
            ->doesntExpectOutputToContain('Applied earlier in this run')
            ->assertFailed();

        // A refusal is a refusal before it is a partial write. policies.md was
        // a pending copy in the same plan, so this shows the gate ran while
        // planning and not between writes.
        $this->assertFileDoesNotExist($root.'/site/core/helpers.md');
        $this->assertSame($policies, file_get_contents($root.'/site/core/policies.md'));
    }

    public function test_pull_refuses_a_governance_field_this_site_has_no_value_for(): void
    {
        $root = $this->fixture('2.0');
        $this->removeFromPackage($root, 'helpers');

        // narrow.md carries a status here and nothing else. A package that
        // arrives holding a tracking_task is not entitled to supply one.
        file_put_contents(
            $root.'/repo/docs/narrow.md',
            "---\ntitle: Narrow\nstatus: partial\ntracking_task: 999\n---\n\nPackage narrow prose.\n"
        );
        $this->commit($root.'/repo');

        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core'])
            ->expectsOutputToContain('narrow.md carries tracking_task and the page here has no value to restore it from')
            ->assertFailed();

        $narrow = file_get_contents($root.'/site/core/narrow.md');

        $this->assertStringNotContainsString('999', $narrow);
        $this->assertSame("---\ntitle: Narrow\nstatus: partial\n---\n\nSite narrow prose.\n", $narrow);
    }

    public function test_pull_refuses_a_page_with_no_frontmatter_to_restore_into(): void
    {
        $root = $this->fixture('2.0');
        $this->removeFromPackage($root, 'helpers');

        file_put_contents($root.'/repo/docs/policies.md', "Package policy prose, no frontmatter.\n");
        $this->commit($root.'/repo');

        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core'])
            ->expectsOutputToContain('arrives with no YAML frontmatter')
            ->assertFailed();

        $this->assertSame(self::SITE_POLICY."\n", file_get_contents($root.'/site/core/policies.md'));
    }

    /**
     * Every package path this fixture does not carry points at a directory that
     * does not exist, so a full run names five packages as plainly absent and
     * says where it looked. That redirect is the only thing standing between this
     * suite and a developer's real checkout, so a STREAMS_<NAME>_PATH inherited
     * from the ambient shell has to lose to it. It used to win: fixture() set
     * each path only when the variable was unset, so an exported
     * STREAMS_UI_PATH survived and the run read the developer's ui checkout of
     * that package — which this suite may read neither, let alone write to
     * (safety hold t_fd9b0558).
     *
     * The hostile values name a directory inside the temp dir that is not there,
     * never a real checkout: what is under test is which path the run reports,
     * and that does not depend on the target existing.
     *
     * All six are set, because one line of the block proves one variable. The
     * `core` line is the control — it reports a governance refusal read from the
     * checkout this fixture genuinely carries, so it shows the redirect does not
     * reach past itself. That a carried checkout wins is ordering, not a lookup:
     * the other direction is pinned by the case below, where ui is a carried
     * checkout and has to be the one that refuses on orphan.md.
     */
    public function test_a_package_path_inherited_from_the_environment_cannot_bypass_the_absent_redirect(): void
    {
        $hostile = [];

        foreach (PackageDocs::names() as $name) {
            $hostile['STREAMS_'.strtoupper($name).'_PATH'] =
                sys_get_temp_dir().'/streams-docs-inherited-'.bin2hex(random_bytes(4)).'/'.$name;
        }

        $prior = [];

        foreach ($hostile as $variable => $value) {
            $prior[$variable] = getenv($variable);
            putenv($variable.'='.$value);
        }

        try {
            $root = $this->fixture('2.0');
            $output = $this->sync(['direction' => 'pull'], $root, $exit);

            // The mechanism first: fixture() overwrote every inherited path, and
            // the only one that comes back as something else is the checkout the
            // fixture genuinely carries.
            $carried = ['STREAMS_CORE_PATH' => $root.'/repo'];

            foreach (PackageDocs::names() as $name) {
                $carried['STREAMS_'.strtoupper($name).'_PATH'] ??= $root.'/absent/'.$name;
            }

            foreach ($carried as $variable => $value) {
                $this->assertSame(
                    $value,
                    getenv($variable),
                    $variable.' reached the run as an inherited value.'
                );
            }

            // The effect, in the block the suite already asserts line for line:
            // ui is absent at the fixture's path, not at the inherited one.
            $this->assertSame(SyncDocs::FAILURE, $exit);

            $this->assertSame([
                'docs:sync stopped. 0 packages applied, 6 refused, 0 not evaluated.',
                '  core     refused  helpers.md has no page here to restore governance from.',
                '  ui       refused  No ui checkout is on 1.0. Looked in <root>/absent/ui.',
                '  api      refused  No api checkout is on 1.0. Looked in <root>/absent/api.',
                '  sdk      refused  No sdk checkout is on 1.0. Looked in <root>/absent/sdk.',
                '  testing  refused  No testing checkout is on 1.0. Looked in <root>/absent/testing.',
                '  client   refused  No client checkout is on master. Looked in <root>/absent/client.',
                '  Nothing was written.',
            ], array_slice(explode("\n", trim($output)), -8));

            // And no inherited path surfaces anywhere in the run — in this block,
            // or in the prose the refusing packages write above it.
            foreach ($hostile as $variable => $value) {
                $this->assertStringNotContainsString($value, $output, $variable.' was read instead of the fixture.');
            }

            // Nothing was written: to anywhere, and least of all to a checkout.
            $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
        } finally {
            // Put back exactly what was found, so this test leaves the environment
            // as it found it whether it passed or failed. tearDown() now restores
            // these seven from the snapshot it took in setUp(), so this block is no
            // longer the only thing standing between a hostile value and the next
            // class (t_953ca14d). It stays because this is the code that dirtied
            // them: a case that manufactures an environment hands it back on its own
            // way out rather than trusting the class hook below it.
            foreach ($prior as $variable => $value) {
                if ($value === false) {
                    putenv($variable);
                    unset($_ENV[$variable]);

                    continue;
                }

                putenv($variable.'='.$value);
                $_ENV[$variable] = $value;
            }
        }
    }

    /**
     * The documented default invocation — `docs:sync pull`, no package argument
     * — reads every package before it writes any of them. That ordering is what
     * these cases pin down, because the two halves of it fail differently.
     *
     * A run that refuses in the advisory pass writes nothing at all, including
     * for the packages that would have been fine: the point of reading first is
     * that a refusal at `ui` used to print zero lines about `api`, `sdk`,
     * `testing` and `client`, so half the documented scope went unexamined and
     * the operator found one offender per run.
     *
     * A run that refuses in the apply pass has already applied a package, and on
     * `--commit` already committed it. It cannot promise that the run wrote
     * nothing, and it cannot promise that it committed nothing either. What it
     * owes instead is the block: one truthful line per package, printed last.
     * Making the whole run transactional is a different design (t_b2aa3f1c §4)
     * and is not what these cases assert; they assert the message matches the
     * repository.
     *
     * They read a real output buffer rather than expectsOutputToContain, because
     * Laravel's output mock lets one expectation satisfy one write, and a refusal
     * is a single multi-line write.
     */
    public function test_the_advisory_pass_names_every_offending_package_before_it_writes_any(): void
    {
        $root = $this->fixture('2.0', withUi: true);
        $this->removeFromPackage($root, 'helpers');
        $policy = file_get_contents($root.'/site/core/policies.md');
        $ui = file_get_contents($root.'/site/ui/index.md');

        // Two packages, two different refusals, one run. core has a page carrying
        // a key only this site may set; ui has a page this site has never had.
        file_put_contents(
            $root.'/repo/docs/narrow.md',
            "---\ntitle: Narrow\ntracking_task: 999\n---\n\nPackage narrow prose.\n"
        );
        $this->commit($root.'/repo');

        $output = $this->sync(['direction' => 'pull'], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit);

        // The last thing the run writes is the account of all six, byte for byte,
        // in the order they were asked for. The four with no checkout are named
        // here as plainly as the two with content problems: that is the gap the
        // advisory pass exists to close.
        $this->assertSame([
            'docs:sync stopped. 0 packages applied, 6 refused, 0 not evaluated.',
            '  core     refused  narrow.md carries tracking_task and the page here has no value to restore it from.',
            '  ui       refused  orphan.md has no page here to restore governance from.',
            '  api      refused  No api checkout is on 1.0. Looked in <root>/absent/api.',
            '  sdk      refused  No sdk checkout is on 1.0. Looked in <root>/absent/sdk.',
            '  testing  refused  No testing checkout is on 1.0. Looked in <root>/absent/testing.',
            '  client   refused  No client checkout is on master. Looked in <root>/absent/client.',
            '  Nothing was written.',
        ], array_slice(explode("\n", trim($output)), -8));

        // Both reports reached the operator, not only the first one.
        $this->assertStringContainsString('Set tracking_task on the site page yourself.', $output);
        $this->assertStringContainsString('docs:sync will not invent a status', $output);

        // Nothing was written, so the unqualified sentence above is true — and it
        // is true of the tree as well as of the block.
        $this->assertSame($policy, file_get_contents($root.'/site/core/policies.md'));
        $this->assertSame($ui, file_get_contents($root.'/site/ui/index.md'));
        $this->assertFileDoesNotExist($root.'/site/ui/orphan.md');
        $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
    }

    public function test_a_package_refused_in_the_apply_pass_is_reported_alongside_the_one_already_committed(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(true);

        $output = $this->sync(['direction' => 'pull', '--commit' => true], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit);

        $sha = $this->shortHead($root.'/site');

        // The commit the block names is the commit that exists.
        $this->assertStringContainsString('core     applied  committed '.$sha, $output);

        $this->assertSame([
            'docs:sync stopped. 1 package applied, 1 refused, 4 not evaluated.',
            '  core     applied  committed <sha>  (2 pages)',
            '  ui       refused  <root>/site/ui has uncommitted changes. Commit or stash them before syncing.',
            '  api      not evaluated',
            '  sdk      not evaluated',
            '  testing  not evaluated',
            '  client   not evaluated',
            '  applied pages are already committed in their destination repository; this',
            '  run will not undo them. Nothing was written for the packages listed as',
            '  refused or not evaluated.',
        ], array_slice(explode("\n", trim(str_replace('committed '.$sha, 'committed <sha>', $output))), -10));

        // The unqualified sentence is not in a run that wrote and committed pages.
        $this->assertStringNotContainsString('Nothing was written.', $output);

        // The commit the block claims is in the site repository's history, and the
        // package that refused contributed nothing to it.
        $this->assertSame(
            "Sync core docs from the package repository.\nsync fixture",
            $this->gitLog($root.'/site')
        );
        $this->assertStringNotContainsString('Sync ui docs', $this->gitLog($root.'/ui'));
        $this->assertSame(self::POLICY_ON_SITE_AFTER_PULL."\n", file_get_contents($root.'/site/core/policies.md'));
        $this->assertFileDoesNotExist($root.'/site/ui/orphan.md');
    }

    /**
     * Without `--commit` the same run still applied core, and the block may not
     * imply a commit it did not make: the disposition says `written, not
     * committed` and prints no hash where one would have gone.
     */
    public function test_a_package_applied_without_a_commit_disclaims_the_commit_it_did_not_make(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(true);

        $output = $this->sync(['direction' => 'pull'], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit);

        $this->assertSame([
            'docs:sync stopped. 1 package applied, 1 refused, 4 not evaluated.',
            '  core     applied  written, not committed  (2 pages)',
            '  ui       refused  <root>/site/ui has uncommitted changes. Commit or stash them before syncing.',
            '  api      not evaluated',
            '  sdk      not evaluated',
            '  testing  not evaluated',
            '  client   not evaluated',
            '  applied pages are written in their destination repository as the lines above',
            '  record them, and this run will not undo them. Nothing was written for the',
            '  packages listed as refused or not evaluated.',
        ], array_slice(explode("\n", trim($output)), -10));

        $this->assertStringNotContainsString('Nothing was written.', $output);

        // Written, and not committed: the file changed, the history did not.
        $this->assertSame(self::POLICY_ON_SITE_AFTER_PULL."\n", file_get_contents($root.'/site/core/policies.md'));
        $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
    }

    /**
     * `--dry-run` is the advisory pass and nothing else, so a dry run that would
     * refuse has to report itself the way the real run would, and must still have
     * written nothing. The defect this pins is the reassuring dry run: a run that
     * prints a refusal and exits 0, or prints it without the run-level account,
     * leaves an operator reading a false statement about what happened.
     */
    public function test_a_dry_run_that_would_refuse_reports_the_refusal_and_writes_nothing(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        // A page the package wrote that this site has never had, carrying all
        // seven descriptive keys so the refusal is the governance one rather than
        // the frontmatter gate.
        file_put_contents($root.'/repo/docs/newcomer.md', <<<'MD'
            ---
            title: Newcomer
            nav_title: Newcomer
            description: A page this site has never had.
            section: getting-started
            package: core
            order: 9
            tags:
                - core
            ---

            Package prose for a page with no site counterpart.
            MD);
        $this->commit($root.'/repo');

        $output = $this->sync(['direction' => 'pull', '--dry-run' => true], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit);
        $this->assertStringContainsString('newcomer.md', $output);

        $this->assertSame([
            'docs:sync stopped. 0 packages applied, 1 refused, 5 not evaluated.',
            '  core     refused  <reason>',
            '  ui       not evaluated',
            '  api      not evaluated',
            '  sdk      not evaluated',
            '  testing  not evaluated',
            '  client   not evaluated',
            '  Nothing was written.',
        ], array_slice(explode("\n", trim(str_replace(
            'newcomer.md has no page here to restore governance from.',
            '<reason>',
            $output,
        ))), -8));

        // Applied nothing, in every sense the block can mean it: no page copied,
        // no history written, in either repository.
        $this->assertFileDoesNotExist($root.'/site/core/newcomer.md');
        $this->assertSame(self::SITE_POLICY."\n", file_get_contents($root.'/site/core/policies.md'));
        $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
    }

    /**
     * `--dry-run` now reads every package asked for and exits 1 when one of them
     * would refuse, which is a wider contract than the help text it arrived with
     * ("Print the copy list without writing") ever promised. The text an operator
     * reads before running a command is part of what the command promises, so it is
     * pinned against the behaviour instead of being remembered by whoever changed
     * the behaviour last.
     */
    public function test_the_help_text_for_dry_run_promises_what_the_flag_does(): void
    {
        $help = Artisan::all()['docs:sync']->getDefinition()->getOption('dry-run')->getDescription();

        // Read, not merely listed; writes nothing; and the exit status a script
        // can branch on, which the old sentence was silent about.
        $this->assertStringContainsString('writing nothing', $help);
        $this->assertStringContainsString('Exits 1', $help);
        $this->assertStringNotContainsString('Print the copy list', $help);
        $this->assertStringNotContainsString("\n", $help);
    }

    /**
     * A write that fails halfway is the one refusal this command cannot describe
     * from its plan, because the page before the failure is already on disk. The
     * fixture makes the second of core's two pages unwritable, so `introduction.md`
     * is copied and `policies.md` is not — the shape that used to leave a modified
     * page in the destination while the last line the operator read denied that any
     * page had been written.
     *
     * What the run owes instead, and all of it asserted below: the page it did copy
     * is back as the site committed it, the ledger says which page failed in one
     * quotable line with no path and no raw PHP error string in it, and the exit is
     * a failure. `Nothing was written.` is permitted here only because the rollback
     * finished; the porcelain check is the proof that it did.
     */
    public function test_a_write_that_fails_halfway_puts_the_tree_back_and_says_so(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        chmod($root.'/site/core/policies.md', 0444);

        $output = $this->sync(['direction' => 'pull'], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit, $output);

        $this->assertSame([
            'docs:sync stopped. 0 packages applied, 1 refused, 5 not evaluated.',
            '  core     refused  policies.md could not be written; every file this run touched is back as it was found.',
            '  ui       not evaluated',
            '  api      not evaluated',
            '  sdk      not evaluated',
            '  testing  not evaluated',
            '  client   not evaluated',
            '  Nothing was written.',
        ], array_slice(explode("\n", trim($output)), -8));

        // The refusal still tells whoever reads it which page and why, below the
        // line: the raw error belongs in the report, where its length costs
        // nothing, and not in the ledger, where it would be quoted.
        $this->assertStringContainsString(
            'pull core refuses: policies.md could not be written, and every',
            $output,
        );
        $this->assertStringContainsString('Failed to open stream', $output);

        // Nothing of this run remains: the page it copied is byte-identical to the
        // committed site page, the page it could not write was never touched, and
        // no commit was made in either repository.
        $this->assertSame('', $this->porcelain($root.'/site'), $output);
        $this->assertSame(self::SITE_POLICY."\n", file_get_contents($root.'/site/core/policies.md'));
        $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
    }

    /**
     * The same rule's other side: a rollback that cannot finish has not earned the
     * unqualified sentence, however few packages it applied, and the files it could
     * not put back are named.
     *
     * `restore()` is overridden to stand in for a destination that turned against
     * the run between the write and the rollback — another process holding the
     * page, the volume going read-only, ownership changing. Nothing in this suite
     * can produce that state on its own, because it needs the tree to move inside
     * the gap, so the override produces its outcome and only its outcome: the page
     * this run modified stays modified, and every other page is left as it was.
     */
    public function test_a_page_this_run_could_not_put_back_is_named_and_the_run_denies_nothing(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        chmod($root.'/site/core/policies.md', 0444);

        $command = new class extends SyncDocs
        {
            /**
             * @param  array<string, ?string>  $previous
             * @return list<string>
             */
            protected function restore(string $to, array $previous): array
            {
                return [$to.'/introduction.md (still holds what this run wrote)'];
            }
        };

        $command->setLaravel($this->app);

        $buffer = new BufferedOutput;

        $exit = $command->run(new ArrayInput(['direction' => 'pull', 'package' => 'core']), $buffer);
        $written = str_replace($root, '<root>', $buffer->fetch());

        $this->assertSame(SyncDocs::FAILURE, $exit, $written);

        // The sentence this run has not earned, in any form, at the end or
        // anywhere else in what it printed.
        $this->assertStringNotContainsString('Nothing was written.', $written);

        $this->assertSame([
            'docs:sync stopped. 0 packages applied, 1 refused, 0 not evaluated.',
            '  core  refused  policies.md could not be written, and this run could not put 1 of the files it wrote back.',
            '  Nothing was committed. The refusal above names files this run wrote that it',
            '  could not put back, so the tree it left is not the tree it found.',
        ], array_slice(explode("\n", trim($written)), -4));

        // Named in the report as well as counted in the ledger, by path.
        $this->assertStringContainsString(
            '  - <root>/site/core/introduction.md (still holds what this run wrote)',
            $written,
        );

        // And the tree is in fact the worse for the run: the page is sitting there
        // modified, which is exactly what the block just said.
        $this->assertSame('M core/introduction.md', $this->porcelain($root.'/site'), $written);
        $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
    }

    /**
     * The same rule one statement later, and this one needs no stand-in: `git
     * commit` is where a run fails after it has written *and staged* its pages. A
     * pre-commit hook that refuses is the cheapest way to make git honestly say no,
     * and it used to leave pages staged in the destination with `Nothing was
     * written.` as the last line the operator read.
     *
     * The rollback has two halves and both are asserted: the index goes back —
     * `git add` ran, and assertClean() established that nothing else was staged —
     * and the pages go back with it. That the repository ends indistinguishable
     * from how it started is what earns the sentence at the end of the block.
     */
    public function test_a_refused_commit_puts_the_pages_and_the_index_back(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        $hook = $root.'/site/.git/hooks/pre-commit';

        file_put_contents($hook, "#!/bin/sh\necho 'this repository is closed for commits' >&2\nexit 1\n");
        chmod($hook, 0755);

        $output = $this->sync(['direction' => 'pull', '--commit' => true], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit, $output);

        $this->assertSame([
            'docs:sync stopped. 0 packages applied, 1 refused, 5 not evaluated.',
            '  core     refused  the commit this run asked for failed; every file this run touched is back as it was found.',
            '  ui       not evaluated',
            '  api      not evaluated',
            '  sdk      not evaluated',
            '  testing  not evaluated',
            '  client   not evaluated',
            '  Nothing was written.',
        ], array_slice(explode("\n", trim($output)), -8));

        // The refusal is about the commit, and it still carries what git said.
        $this->assertStringContainsString(
            'pull core refuses: the commit this run asked for failed, and every file this run touched',
            $output,
        );
        $this->assertStringContainsString("'commit'", $output);
        $this->assertStringContainsString('this repository is closed for commits', $output);

        // Nothing of this run survives: no staged content, no modified page, no
        // commit. That is a stronger claim than the message makes on its own, so
        // it is checked against the repository rather than asserted in prose.
        $this->assertSame('', $this->porcelain($root.'/site'), $output);
        $this->assertSame(self::SITE_POLICY."\n", file_get_contents($root.'/site/core/policies.md'));
        $this->assertSame('sync fixture', $this->gitLog($root.'/site'));
    }

    /**
     * The same rule one statement later still, and this time the failure is above
     * the package: `git push` fails after `git commit` succeeded, so the commit is
     * already in the destination's history. That package was applied — `refused`
     * is the wrong word for it, and a run that reports `0 packages applied` while
     * one of its commits is in `git log` is the same false sentence this file has
     * been closing against, arriving through a different door.
     *
     * No contrivance is needed to fail a push. The fixture's site repository has
     * no `origin` remote — which is also how the safety hold keeps this suite away
     * from a real one — so `git push` fails 128 on a commit that landed.
     *
     * What a push failure may not do is become a package refusal, and what it may
     * not buy is an exit status of success: a run whose every package applied can
     * still have failed, and the reason is its own line rather than a word borrowed
     * from the disposition vocabulary.
     */
    public function test_a_push_that_fails_after_the_commit_landed_reports_the_commit_and_fails_the_run(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        $output = $this->sync(['direction' => 'pull', '--commit' => true, '--push' => true], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit, $output);

        $sha = $this->shortHead($root.'/site');
        $printed = explode("\n", trim(str_replace($sha, '<sha>', $output)));

        $this->assertSame([
            'docs:sync stopped. 1 package applied, 0 refused, 5 not evaluated.',
            '  core     applied  committed <sha>  (2 pages)',
            '  ui       not evaluated',
            '  api      not evaluated',
            '  sdk      not evaluated',
            '  testing  not evaluated',
            '  client   not evaluated',
            '  applied pages are already committed in their destination repository; this',
            '  run will not undo them. Nothing was written for the packages listed as',
            '  refused or not evaluated.',
        ], array_slice($printed, -10), $output);

        // The unqualified sentence is not in a run that wrote and committed pages.
        $this->assertStringNotContainsString('Nothing was written.', $output);

        // The run's own failure is its own line: printed above the block, so the
        // block is still the last thing written, and naming both the commit that
        // landed and what git said about the push.
        $failure = array_search('pull core committed <sha> and the push of it failed.', $printed, true);
        $block = array_search(
            'docs:sync stopped. 1 package applied, 0 refused, 5 not evaluated.',
            $printed,
            true,
        );

        $this->assertIsInt($failure, $output);
        $this->assertIsInt($block);
        $this->assertLessThan($block, $failure);
        // The path git reported is the realpath, which carries the `/private`
        // prefix the fixture's own path does not, so the assertion runs from the
        // placeholder outward rather than from the start of the path.
        $this->assertStringContainsString('<root>/site and this run does not undo a commit it made.', $output);
        $this->assertStringContainsString("The command \"'git' 'push'\" failed", $output);

        // The commit the ledger claims is in the history it names, is this run's
        // own, and left no uncommitted work behind it.
        $this->assertSame(
            "Sync core docs from the package repository.\nsync fixture",
            $this->gitLog($root.'/site'),
        );
        $this->assertSame('', $this->porcelain($root.'/site'), $output);
        $this->assertSame(self::POLICY_ON_SITE_AFTER_PULL."\n", file_get_contents($root.'/site/core/policies.md'));
    }

    /**
     * The same failure with one package in scope, where no `not evaluated` line is
     * left behind to carry the exit status: every disposition this run recorded is
     * `applied`, and the run still failed. Exit status may not be read out of the
     * dispositions alone once there is a failure above them, or a single-package
     * `--push` that never reached its remote would exit 0.
     */
    public function test_a_run_whose_only_package_applied_still_fails_when_its_push_failed(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        $output = $this->sync([
            'direction' => 'pull',
            'package' => 'core',
            '--commit' => true,
            '--push' => true,
        ], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit, $output);

        $sha = $this->shortHead($root.'/site');
        $printed = trim(str_replace($sha, '<sha>', $output));

        $this->assertSame([
            'docs:sync stopped. 1 package applied, 0 refused, 0 not evaluated.',
            '  core  applied  committed <sha>  (2 pages)',
            '  applied pages are already committed in their destination repository; this',
            '  run will not undo them. Nothing was written for the packages listed as',
            '  refused or not evaluated.',
        ], array_slice(explode("\n", $printed), -5), $output);

        $this->assertStringNotContainsString('Nothing was written.', $output);
        $this->assertStringContainsString('pull core committed <sha> and the push of it failed.', $printed);
        $this->assertSame(
            "Sync core docs from the package repository.\nsync fixture",
            $this->gitLog($root.'/site'),
        );
    }

    /**
     * The other direction of that catch, which no case above drives: a `--push`
     * that lands. Everything in this file that touches `--push` fails one, and
     * it fails because the fixture's destination has no `origin` at all. That
     * absence is load-bearing twice over — it is what makes the failure
     * reachable without a network, and it is also why the success path had no
     * test: there was nowhere to push to.
     *
     * The two directions are told apart by one comparison inside a catch, so a
     * push that lands never reaches the code that decides — what this case guards
     * is everything ahead of that comparison, where the failure is raised. A
     * change that put every push through the run failure, by raising it before
     * HEAD was compared, leaves the three failing cases above green: a push that
     * was always going to fail still fails the same way. The operator's ordinary
     * case, the one where `docs:sync --commit --push` is how docs get published,
     * is the one that would break unnoticed, so it is the one that gets pinned
     * here — and `pushed` is checked against the remote rather than read as a
     * line, or a push that reported success without transporting anything would
     * satisfy this test too.
     *
     * The origin is a bare repository inside the fixture root like every other
     * path here, which is what the safety hold requires: nothing this test pushes
     * to can outlive it, and nothing reaches a real remote.
     */
    public function test_a_push_that_lands_reports_both_lines_and_leaves_the_run_failure_alone(): void
    {
        $root = $this->fixture('2.0');

        // helpers.md is a page only the package has, so the governance gate
        // refuses this package and the run stops before it ever reaches commit().
        // Remove it first, exactly as the all-six-checkouts fixture does, or this
        // case would be about the gate and not about the push.
        $this->removeFromPackage($root, 'helpers');

        $origin = $this->withSiteOrigin($root);

        $output = $this->sync([
            'direction' => 'pull',
            'package' => 'core',
            '--commit' => true,
            '--push' => true,
        ], $root, $exit);

        $this->assertSame(SyncDocs::SUCCESS, $exit, $output);

        // The two lines the operator reads, in order, and nothing after them:
        // the ledger block belongs to a stopped run, so a run that reached its
        // remote ends on the push.
        $this->assertSame(
            ['  committed', '  pushed'],
            array_slice(explode("\n", trim($output)), -2),
            $output,
        );

        // The committed-then-failed branch did not fire, and said so in neither
        // of the two ways it can: as the run's own line, or as the block that
        // line is printed above.
        $this->assertStringNotContainsString('push of it failed', $output);
        $this->assertStringNotContainsString('docs:sync stopped.', $output);

        // `pushed` is a claim about a remote, so it is checked against the
        // remote: `main` there is the very commit this run made in the
        // destination, with its own subject, and the destination has nothing
        // uncommitted left over behind it.
        $this->assertSame($this->shortHead($root.'/site'), $this->shortHead($origin, 'main'), $output);
        $this->assertSame(
            "Sync core docs from the package repository.\nsync fixture",
            $this->gitLog($origin, 'main'),
        );
        $this->assertSame('', $this->porcelain($root.'/site'), $output);
    }

    /**
     * The same failure on the other side of the split, where the destination is a
     * package repository instead of this site's pages — the direction the commit
     * message, the pushed branch, and the operator's cleanup all belong to. The
     * run's own line names the direction it was running in, and the ledger names
     * the commit in that repository, which is why a push failure cannot be
     * described once for both directions from the site's point of view.
     */
    public function test_a_failed_push_of_a_push_run_reports_the_commit_in_the_package_repository(): void
    {
        $root = $this->fixture('2.0');

        $output = $this->sync([
            'direction' => 'push',
            'package' => 'core',
            '--commit' => true,
            '--push' => true,
        ], $root, $exit);

        $this->assertSame(SyncDocs::FAILURE, $exit, $output);

        $sha = $this->shortHead($root.'/repo');
        $printed = trim(str_replace($sha, '<sha>', $output));

        $this->assertStringContainsString('push core committed <sha> and the push of it failed.', $printed);
        $this->assertStringContainsString('<root>/repo and this run does not undo a commit it made.', $printed);

        $this->assertSame([
            'docs:sync stopped. 1 package applied, 0 refused, 0 not evaluated.',
            '  core  applied  committed <sha>  (4 pages)',
            '  applied pages are already committed in their destination repository; this',
            '  run will not undo them. Nothing was written for the packages listed as',
            '  refused or not evaluated.',
        ], array_slice(explode("\n", $printed), -5), $output);

        $this->assertStringNotContainsString('Nothing was written.', $output);

        // The commit is in the package repository, which is the repository the
        // operator now has to push by hand.
        $this->assertSame("Sync core docs from streams.dev.\nsync fixture", $this->gitLog($root.'/repo'));
        $this->assertSame('', $this->porcelain($root.'/repo'), $output);
    }

    /**
     * The advisory pass may report; only the apply pass may write, and the apply
     * pass plans again. A held plan is a claim about the tree it was read from,
     * and every one of those trees has an upstream a third party can move.
     *
     * A test cannot race a real upstream, so this stands in for one: between the
     * two plan() calls for core, a page arrives in the package repository and its
     * page arrives on the site, each committed, which is the shape a fetch and
     * merge would leave behind. The first plan cannot have seen them — they did
     * not exist yet — so what this run writes is the proof of which plan it
     * obeyed. A run that carried the advisory plan into the write would report
     * two pages and leave `late.md` alone.
     */
    public function test_the_apply_pass_plans_again_and_the_second_plan_is_the_one_written(): void
    {
        $root = $this->fixtureWithAllSixCheckouts(false);

        $command = new class extends SyncDocs
        {
            /** @var (callable(): void)|null */
            public $mutate = null;

            /** @var list<list<string>> */
            public array $plans = [];

            /** @param  array{copy: list<string>, keep: list<string>}  $plan */
            protected function plan(string $direction, string $package, string $from, string $to, ?string $page): array
            {
                $plan = parent::plan($direction, $package, $from, $to, $page);

                if ($package === 'core') {
                    $this->plans[] = $plan['copy'];
                }

                return $plan;
            }

            /**
             * The gap between the passes is the whole subject of this case, so
             * this is where upstream moves: after the advisory pass has read and
             * checked every package, before the apply pass reads any of them.
             *
             * @param  list<string>  $names
             * @return array<string, DocsSyncRefusal>
             */
            protected function advisoryPass(string $direction, array $names, bool $verbose): array
            {
                $refusals = parent::advisoryPass($direction, $names, $verbose);

                if ($this->mutate !== null) {
                    ($this->mutate)();
                    $this->mutate = null;
                }

                return $refusals;
            }
        };

        $command->mutate = function () use ($root): void {
            // The page and its destination, each in its own commit: a page with
            // no site page is refused, and a page the site has not committed is
            // refused as well, so this is the only way upstream can be ahead.
            file_put_contents($root.'/repo/docs/late.md', <<<'MD'
                ---
                title: Late
                nav_title: Late
                description: What late does.
                section: packages
                package: core
                order: 9
                tags:
                    - late
                ---

                Package late prose.

                MD);
            $this->commit($root.'/repo');

            file_put_contents($root.'/site/core/late.md', <<<'MD'
                ---
                title: Late
                status: partial
                tracking_task: 255
                nav_title: Late
                description: What streams.dev has verified about late.
                section: packages
                package: core
                order: 9
                tags:
                    - late
                editorial_status: reviewed
                ---

                Site late prose.

                MD);
            $this->commit($root.'/site');
        };

        $command->setLaravel($this->app);

        $buffer = new BufferedOutput;

        $run = $command->run(new ArrayInput(['direction' => 'pull']), $buffer);
        $written = $buffer->fetch();

        // Two plans for the one package, and only the second one knows the page.
        $this->assertSame([['introduction', 'policies'], ['introduction', 'late', 'policies']], $command->plans, $written);
        $this->assertSame(SyncDocs::SUCCESS, $run, $written);

        // The list the apply pass wrote from contains the page, which is the
        // second plan's list: the advisory pass had read core already, and had
        // it driven the write the file below would still be the site's own.
        $this->assertStringContainsString('copy late.md', $written);

        // The page the first plan could not have known about is here, and it is
        // the package's prose with this site's governance back: a title and
        // description from upstream, the readiness marker and the task reference
        // from here.
        $this->assertSame(<<<'MD'
            ---
            title: Late
            status: partial
            tracking_task: 255
            nav_title: Late
            description: What late does.
            section: packages
            package: core
            order: 9
            tags:
                - late
            editorial_status: reviewed
            ---

            Package late prose.

            MD, (string) file_get_contents($root.'/site/core/late.md'));
    }

    /**
     * A run asked for all six packages: every checkout exists and every page
     * pairs, so the advisory pass has nothing to refuse on anywhere.
     *
     * `$uiScratch` is the whole difference between the shapes a multi-package run
     * can end in. A file in ui's destination that this run did not make dirty is
     * refused by the apply pass and not by the advisory pass — cleanliness is a
     * claim about the moment a write happens, not about the moment a plan was
     * read — so passing it gives a run that applied one package and stopped, and
     * omitting it gives a run that completes.
     */
    protected function fixtureWithAllSixCheckouts(bool $uiScratch): string
    {
        $root = $this->fixture('2.0', withUi: true);
        $this->removeFromPackage($root, 'helpers');

        // The fixture's stand-in ui page carries only a title, which is what the
        // descriptive-key gate refuses. It has to look like the page the real
        // package writes, or the advisory pass would stop here for a reason that
        // has nothing to do with what these cases are about.
        file_put_contents($root.'/ui/docs/index.md', <<<'MD'
            ---
            title: Index
            nav_title: Index
            description: What ui's index covers.
            section: getting-started
            package: ui
            order: 1
            tags:
                - ui
            ---

            Package index prose.
            MD);
        unlink($root.'/ui/docs/orphan.md');
        $this->commit($root.'/ui');

        foreach (PackageDocs::PACKAGES as $name => $package) {
            if (in_array($name, ['core', 'ui'], true)) {
                continue;
            }

            // A real checkout with nothing to sync: it must clear the advisory
            // pass, and it must not be the reason anything else is reported.
            mkdir($root.'/'.$name.'/docs', 0777, true);
            mkdir($root.'/site/'.$name, 0777, true);
            file_put_contents($root.'/'.$name.'/README.md', ucfirst($name)." docs fixture.\n");
            $this->gitInit($root.'/'.$name, $package['branch']);
            putenv('STREAMS_'.strtoupper($name).'_PATH='.$root.'/'.$name);
        }

        if ($uiScratch) {
            file_put_contents($root.'/site/ui/scratch.md', "Work in progress that belongs to someone else.\n");
        }

        return $root;
    }

    /**
     * The working tree of a fixture repository, as porcelain. `M core/policies.md`
     * is the shape a rollback that failed leaves behind, and it is the evidence a
     * report about what was written has to be checked against.
     */
    protected function porcelain(string $directory): string
    {
        $process = new Process(['git', 'status', '--porcelain'], $directory);
        $process->mustRun();

        return trim($process->getOutput());
    }

    /**
     * The short hash for a revision in a fixture repository — `HEAD` unless the
     * case is about a branch, which is the only way a test can name an upstream
     * without depending on what the repository happens to have checked out. Not
     * `head()`: Illuminate's TestCase already owns that name for HTTP requests.
     */
    protected function shortHead(string $directory, string $revision = 'HEAD'): string
    {
        $process = new Process(['git', 'rev-parse', '--short', $revision], $directory);
        $process->mustRun();

        return trim($process->getOutput());
    }

    public function test_a_paired_page_reports_unchanged_after_a_round_trip(): void
    {
        $root = $this->fixture('2.0');

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core', '--page' => 'policies'])->assertOk();
        $this->commit($root.'/repo');

        $this->artisan('docs:sync', ['direction' => 'pull', 'package' => 'core', '--page' => 'policies'])
            ->expectsOutputToContain('unchanged')
            ->assertOk();

        $this->assertSame(self::SITE_POLICY."\n", file_get_contents($root.'/site/core/policies.md'));
    }

    public function test_page_option_copies_one_file_and_leaves_the_rest(): void
    {
        $root = $this->fixture('2.0');

        $this->artisan('docs:sync', [
            'direction' => 'push',
            'package' => 'core',
            '--page' => 'introduction',
        ])->assertOk();

        $this->assertStringContainsString('Site body', file_get_contents($root.'/repo/docs/introduction.md'));
        $this->assertFileExists($root.'/repo/docs/helpers.md');
        $this->assertFileDoesNotExist($root.'/repo/docs/extra.md');
    }

    public function test_a_checkout_on_the_wrong_branch_is_refused(): void
    {
        $root = $this->fixture('main');
        $before = file_get_contents($root.'/repo/docs/introduction.md');

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core'])
            ->expectsOutputToContain('is on main')
            ->assertFailed();

        $this->assertSame($before, file_get_contents($root.'/repo/docs/introduction.md'));
    }

    public function test_uncommitted_docs_are_left_alone(): void
    {
        $root = $this->fixture('2.0');
        file_put_contents($root.'/repo/docs/introduction.md', "dirty\n");

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core'])
            ->expectsOutputToContain('uncommitted changes')
            ->assertFailed();

        $this->assertSame("dirty\n", file_get_contents($root.'/repo/docs/introduction.md'));
    }

    public function test_push_flag_requires_commit(): void
    {
        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core', '--push' => true])
            ->expectsOutputToContain('--push requires --commit')
            ->assertFailed();
    }

    public function test_hub_guides_are_not_part_of_the_sync(): void
    {
        $root = $this->fixture('2.0');
        $hub = md5_file(base_path('streams/data/docs/introduction.md'));
        $nav = md5_file(base_path('docs/nav.json'));

        $this->artisan('docs:sync', ['direction' => 'push', 'package' => 'core'])->assertOk();

        $this->assertSame($hub, md5_file(base_path('streams/data/docs/introduction.md')));
        $this->assertSame($nav, md5_file(base_path('docs/nav.json')));
        $this->assertFileDoesNotExist($root.'/repo/docs/nav.json');
        $this->assertDirectoryDoesNotExist($root.'/repo/streams');
    }

    /**
     * Take the package-only page out of the way, so a test about governance is
     * not first shown the refusal for a page this site has never had.
     */
    protected function removeFromPackage(string $root, string $id): void
    {
        unlink($root.'/repo/docs/'.$id.'.md');
        $this->commit($root.'/repo');
    }

    /**
     * Give the site repository the thing every other case here withholds: a
     * reachable `origin`. It is a bare repository inside the fixture root, so it
     * is created and destroyed with the fixture and there is no path from this
     * suite to a real remote — the same property the safety hold and the
     * no-origin cases depend on, kept while still exercising a push that lands.
     *
     * The two settings the bare `git push` inside the command reads are pinned on
     * the repository rather than left to the developer's global config: which
     * branch a new repository starts on, and what a `git push` with no refspec
     * pushes. Both have a default that works here and a setting that does not
     * (`nothing` makes a bare push an error), and a proof of the ordinary path
     * that reddened on someone's dotfiles would be a flake, not a finding.
     */
    protected function withSiteOrigin(string $root): string
    {
        $origin = $root.'/site-origin.git';

        $this->git($root, ['git', 'init', '--bare', '-b', 'main', $origin]);
        $this->git($root.'/site', ['git', 'config', 'push.default', 'simple']);
        $this->git($root.'/site', ['git', 'remote', 'add', 'origin', $origin]);
        $this->git($root.'/site', ['git', 'push', '-q', '--set-upstream', 'origin', 'main']);

        return $origin;
    }

    protected function fixture(string $branch, bool $withUi = false): string
    {
        $root = sys_get_temp_dir().'/streams-docs-sync-'.bin2hex(random_bytes(4));
        mkdir($root.'/site/core', 0777, true);
        mkdir($root.'/repo/docs', 0777, true);

        file_put_contents($root.'/site/core/introduction.md', "---\ntitle: Site\n---\n\nSite body\n");
        file_put_contents($root.'/site/core/extra.md', "site extra\n");
        file_put_contents($root.'/site/core/policies.md', self::SITE_POLICY."\n");
        file_put_contents($root.'/site/core/narrow.md', "---\ntitle: Narrow\nstatus: partial\n---\n\nSite narrow prose.\n");
        file_put_contents($root.'/repo/docs/introduction.md', "old intro\n");
        file_put_contents($root.'/repo/docs/helpers.md', "stale\n");
        file_put_contents($root.'/repo/docs/policies.md', self::PACKAGE_POLICY."\n");

        if ($withUi) {
            // A second package that pairs cleanly, plus a page this site has
            // never had, so a full run applies one package and then refuses on
            // the next. The site side has to exist before the site repo is
            // committed, or it would read as uncommitted work of its own.
            mkdir($root.'/site/ui', 0777, true);
            mkdir($root.'/ui/docs', 0777, true);

            file_put_contents($root.'/site/ui/index.md', "---\ntitle: UI\nstatus: implemented\n---\n\nSite UI prose.\n");
            file_put_contents($root.'/ui/docs/index.md', "---\ntitle: UI\n---\n\nPackage UI prose.\n");
            file_put_contents($root.'/ui/docs/orphan.md', "---\ntitle: Orphan\n---\n\nPackage-only UI prose.\n");
        }

        $this->gitInit($root.'/site', 'main');
        $this->gitInit($root.'/repo', $branch);

        // Every package path is pointed at a directory that does not exist,
        // unconditionally. A package left unpointed would resolve its candidates
        // against base_path() and reach a real checkout, and one whose path came
        // from the ambient shell — an exported STREAMS_UI_PATH, say — would reach
        // the developer's checkout of it. This suite may read neither, let alone
        // write to one, so the redirect wins over the environment rather than
        // deferring to it: safety hold t_fd9b0558 is about the real repository,
        // not only about the fallback case.
        //
        // The order below is the mechanism, so it is load-bearing. This loop runs
        // first and the checkouts the fixture genuinely carries are named after
        // it — core, and ui when asked for — so those still win, as does any path
        // a caller adds later. A path set BEFORE this loop is overwritten, which
        // is the safe direction to fail: the run reports the package as absent and
        // the test goes red, rather than quietly operating on someone's checkout.
        foreach (PackageDocs::names() as $name) {
            putenv('STREAMS_'.strtoupper($name).'_PATH='.$root.'/absent/'.$name);
        }

        putenv('STREAMS_DOCS_ROOT='.$root.'/site');
        putenv('STREAMS_CORE_PATH='.$root.'/repo');

        if ($withUi) {
            $this->gitInit($root.'/ui', '1.0');
            putenv('STREAMS_UI_PATH='.$root.'/ui');
        }

        $this->fixtures[] = $root;

        return $root;
    }

    protected function gitInit(string $directory, string $branch): void
    {
        $this->git($directory, ['git', 'init', '-b', $branch]);
        $this->git($directory, ['git', 'config', 'user.email', 'docs-sync@example.com']);
        $this->git($directory, ['git', 'config', 'user.name', 'Docs Sync Test']);
        $this->commit($directory);
    }

    protected function commit(string $directory): void
    {
        $this->git($directory, ['git', 'add', '.']);
        $this->git($directory, ['git', 'commit', '-m', 'sync fixture']);
    }

    protected function git(string $directory, array $command): void
    {
        $process = new Process($command, $directory);
        $process->mustRun();
    }

    /**
     * Run docs:sync and hand back what it actually printed, with the exit code
     * in $exit and the fixture directory reduced to a placeholder. Laravel's
     * fluent output mock satisfies one expectation per write and a refusal is
     * one multi-line write, so it cannot assert a message of several lines; a
     * buffer can be read whole.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function sync(array $parameters, string $root, ?int &$exit): string
    {
        $buffer = new BufferedOutput;

        $exit = Artisan::call('docs:sync', $parameters, $buffer);

        return str_replace($root, '<root>', $buffer->fetch());
    }

    /**
     * Commit subjects, newest first, so a test can say exactly how many commits
     * a run made and which side of the split they landed on. `$revision` names the
     * branch to read rather than the checked-out head, which is how a remote —
     * which has no working tree and no opinion about checkout — gets audited.
     */
    protected function gitLog(string $directory, string $revision = 'HEAD'): string
    {
        $process = new Process(['git', 'log', '--format=%s', $revision], $directory);
        $process->mustRun();

        return trim($process->getOutput());
    }

    protected function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
