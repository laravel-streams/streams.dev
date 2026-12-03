<?php

namespace Tests\Feature;

use App\Console\Commands\SyncDocs;
use App\Support\PackageDocs;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The pre-flight gates around docs:sync, and what they refuse.
 *
 * tests/Feature/DocsSyncTest.php covers where prose and governance go. This file
 * covers the other question: whether a sync may run at all. Each case here
 * exists because a sync did damage without it — a pull that read a checkout two
 * commits behind its branch and reported zero deletes while it overwrote newer
 * site prose, a bare push that wrote into every package repository, a page that
 * arrived without the frontmatter this site needs and was found by a red suite
 * after the commit had already been made.
 *
 * The freshness gate needs a remote, so the fixtures here build one. Every case
 * runs against temp directories; nothing here touches a real package repository.
 * The second half of that sentence is fixture()'s job rather than a property of
 * these tests: it redirects every package path into its own temp tree, because a
 * checkout path exported in the shell the suite was started from would otherwise
 * be read as the real thing.
 */
class DocsSyncGuardsTest extends TestCase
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

    protected string $output = '';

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
        // Put back exactly what was found: an unset stays unset, a value comes
        // back whole, and both putenv and $_ENV are written because env() reads
        // through either. A bare putenv($variable) UNSETS, so as a restore it
        // deletes whatever the developer exported and hides that from every later
        // class in the same process — which is how a leak becomes invisible
        // rather than how it becomes impossible.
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

    /**
     * A page as the package writes it: prose, and the seven descriptive keys it
     * owns. No governance key, because that is not this corpus's to claim.
     */
    protected function packagePage(string $title, string $id): string
    {
        return <<<MD
            ---
            title: {$title}
            nav_title: {$title}
            description: How {$id} works.
            section: packages
            package: core
            order: 4
            tags:
                - core
            ---

            Package prose for {$id}.
            MD;
    }

    public function test_a_pull_reads_a_checkout_that_is_exactly_its_upstream(): void
    {
        $root = $this->fixture();

        $this->sync(['direction' => 'pull', 'package' => 'core']);

        $this->assertStringContainsString('PULL core', $this->output);
        $this->assertFileContainsString('Package prose for policies.', $root.'/site/core/policies.md');

        // A page only this site wrote is reported and untouched, not deleted.
        $this->assertStringContainsString('keep authorization.md', $this->output);
        $this->assertFileExists($root.'/site/core/authorization.md');
    }

    public function test_a_pull_refuses_a_checkout_behind_its_upstream_and_names_both_commits(): void
    {
        $root = $this->fixture();

        // The site is current and the package moves under it: exactly the state
        // that used to read as a clean no-op while it copied stale prose in.
        $this->advanceOrigin($root, 'package moves on');

        $local = $this->commitOf($root.'/repo', 'HEAD');
        $remote = $this->commitOf($root.'/repo', 'origin/2.0');

        $this->sync(['direction' => 'pull', 'package' => 'core'], expect: 1);

        $this->assertStringContainsString($local, $this->output);
        $this->assertStringContainsString($remote, $this->output);
        $this->assertStringContainsString('0 ahead, 1 behind', $this->output);
        $this->assertStringNotContainsString('PULL core', $this->output);

        // Refused before the write, so the site still holds its own prose.
        $this->assertFileContainsString('Site policy prose.', $root.'/site/core/policies.md');
    }

    public function test_a_freshness_check_that_cannot_reach_origin_is_a_refusal_not_a_pass(): void
    {
        $root = $this->fixture();

        // The remote is moved out from under the checkout. A gate that could not
        // run used to count the same as a gate that passed.
        rename($root.'/origin', $root.'/origin-moved');

        $this->sync(['direction' => 'pull', 'package' => 'core'], expect: 1);

        $this->assertStringContainsString('Could not fetch origin', $this->output);
        $this->assertFileContainsString('Site policy prose.', $root.'/site/core/policies.md');
    }

    public function test_a_pull_names_every_page_missing_a_descriptive_key_in_one_pass(): void
    {
        $root = $this->fixture();

        file_put_contents($root.'/repo/docs/policies.md', <<<'MD'
            ---
            title: Policies
            nav_title: Policies
            section: packages
            ---

            Package prose for policies.
            MD);

        file_put_contents($root.'/repo/docs/actions.md', <<<'MD'
            ---
            title: Actions
            description: What actions do.
            ---

            Package prose for actions.
            MD);

        $this->commitAndSyncOrigin($root);

        $this->sync(['direction' => 'pull', 'package' => 'core'], expect: 1);

        $this->assertStringContainsString('2 page(s)', $this->output);
        $this->assertStringContainsString('policies.md is missing description, package, order, tags', $this->output);
        $this->assertStringContainsString('actions.md is missing nav_title, section, package, order, tags', $this->output);

        // The three governance keys are not asked of this corpus: this site sets
        // them, so a package page cannot be required to know them.
        $this->assertStringNotContainsString('status, tracking_task', $this->output);

        // Nothing was written, and --commit never got the chance to run.
        $this->assertFileContainsString('Site policy prose.', $root.'/site/core/policies.md');
        $this->assertFileContainsString('Site actions prose.', $root.'/site/core/actions.md');
    }

    public function test_a_package_page_carrying_its_own_status_is_not_refused_for_it(): void
    {
        $root = $this->fixture();

        // The real package corpus looks like this: seven descriptive keys plus a
        // readiness marker of its own. That line is the package's opinion, not a
        // field this sync may demand or honour.
        file_put_contents(
            $root.'/repo/docs/policies.md',
            str_replace('tags:', 'status: ready'.PHP_EOL.'tags:', $this->packagePage('Policies', 'policies')).PHP_EOL
        );

        $this->commitAndSyncOrigin($root);

        $this->sync(['direction' => 'pull', 'package' => 'core']);

        $site = (string) file_get_contents($root.'/site/core/policies.md');

        $this->assertStringContainsString('Package prose for policies.', $site);
        $this->assertStringNotContainsString('ready', $site);
        $this->assertStringContainsString('status: partial', $site);
    }

    public function test_force_buys_the_frontmatter_gate_and_nothing_else(): void
    {
        $root = $this->fixture();

        file_put_contents($root.'/repo/docs/policies.md', <<<'MD'
            ---
            title: Policies
            nav_title: Policies
            section: packages
            ---

            Package prose for policies.
            MD);

        $this->commitAndSyncOrigin($root);

        $this->sync(['direction' => 'pull', 'package' => 'core'], expect: 1);

        $this->sync(['direction' => 'pull', 'package' => 'core', '--force' => true]);

        $this->assertStringContainsString('--force: copying them as they are', $this->output);
        $this->assertFileContainsString('Package prose for policies.', $root.'/site/core/policies.md');

        // And the same --force does not buy a checkout that has moved.
        $this->advanceOrigin($root, 'package moves on');

        $this->sync(['direction' => 'pull', 'package' => 'core', '--force' => true], expect: 1);

        $this->assertStringContainsString('behind', $this->output);
    }

    public function test_a_push_names_the_package_it_is_pushing_to(): void
    {
        $root = $this->fixture();

        $this->sync(['direction' => 'push'], expect: 1);

        $this->assertStringContainsString('docs:sync push <package>', $this->output);

        $this->assertFileContainsString('Package prose for policies.', $root.'/repo/docs/policies.md');
        $this->assertFileDoesNotExist($root.'/repo/docs/authorization.md');
    }

    public function test_a_push_of_one_page_still_names_the_package(): void
    {
        $this->fixture();

        $this->sync(['direction' => 'push', '--page' => 'policies'], expect: 1);

        $this->assertStringContainsString('docs:sync push <package>', $this->output);
    }

    /**
     * The exposure this file had until its fixture started redirecting every
     * package path: a case that names a package other than core, run from a shell
     * that exports that package's STREAMS_*_PATH, resolved its checkout against
     * the inherited directory — the developer's real checkout of it. Measured at
     * the base of PR #85's stack, before the redirect landed here, a `push ui`
     * planned against the exported path rather than against the fixture.
     *
     * The inherited values are directories inside the temp tree that do not
     * exist. A proof must not name a real checkout (safety hold t_fd9b0558), and
     * the redirect is target-independent, so nothing is lost by the substitution.
     */
    public function test_a_package_path_inherited_from_the_environment_cannot_reach_a_non_core_package(): void
    {
        $inherited = sys_get_temp_dir().'/streams-docs-inherited-'.bin2hex(random_bytes(4));

        $hostile = [];

        foreach (PackageDocs::names() as $name) {
            $hostile['STREAMS_'.strtoupper($name).'_PATH'] = $inherited.'/'.$name;
        }

        $found = [];

        // Set here, immediately before fixture(), so the run really does start
        // from an environment that carries package paths.
        foreach ($hostile as $variable => $value) {
            $found[$variable] = getenv($variable);
            putenv($variable.'='.$value);
        }

        try {
            $root = $this->fixture();

            // The mechanism: fixture() overwrote every inherited path, and the
            // only one that comes back as something else is the checkout the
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

            // Then the exposure: a push of one non-core package, which is the
            // first case in this file that resolves a path other than core's. It
            // is refused — no checkout is on the branch this site documents — and
            // the refusal is about the fixture, not about the inherited directory.
            $this->sync(['direction' => 'push', 'package' => 'ui'], expect: 1);

            $this->assertStringNotContainsString(
                basename($inherited),
                $this->output,
                'the run resolved ui against the inherited path:'.PHP_EOL.$this->output
            );

            $reported = str_replace([$root, realpath($root) ?: $root], '<root>', $this->output);

            $this->assertStringContainsString('<root>/absent/ui', $reported);

            // And nothing was created there, in either direction.
            $this->assertDirectoryDoesNotExist($inherited);
        } finally {
            // Put back exactly what was found, mid-failure included, so this test
            // cannot leave the inherited values standing for the tests after it.
            foreach ($found as $variable => $value) {
                if ($value === false) {
                    putenv($variable);
                    unset($_ENV[$variable]);

                    continue;
                }

                putenv($variable.'='.$value);
                $_ENV[$variable] = $value;
            }
        }

        // What the finally restores is part of what this test is for. A hostile
        // environment manufactured here must not stand for the tests that follow
        // it, and an unset has to come back unset — assertSame against the value
        // captured above covers both, because getenv() returns false for a
        // variable that is not set.
        foreach ($found as $variable => $value) {
            $this->assertSame($value, getenv($variable), $variable.' outlived the test that set it.');
        }
    }

    public function test_a_check_that_disagrees_with_a_pull_puts_the_tree_back(): void
    {
        $root = $this->fixture();

        $dirty = $this->porcelain($root.'/site');

        $this->sync([
            'direction' => 'pull',
            'package' => 'core',
            '--lint' => true,
            '--commit' => true,
            '--lint-command' => 'grep -q unverified '.escapeshellarg($root.'/site/core/policies.md'),
        ], expect: 1);

        $this->assertStringContainsString('docs checks failed', $this->output);

        // Every page the pull moved is back as it was, the commit it was about to
        // make was not made, and the tree is exactly what it was beforehand.
        $this->assertFileContainsString('Site policy prose.', $root.'/site/core/policies.md');
        $this->assertFileContainsString('Site actions prose.', $root.'/site/core/actions.md');
        $this->assertSame($dirty, $this->porcelain($root.'/site'));
        $this->assertStringNotContainsString('Sync core docs', $this->git($root.'/site', 'log', '--format=%s'));
    }

    public function test_a_page_it_cannot_put_back_is_named_rather_than_reassured(): void
    {
        $directory = sys_get_temp_dir().'/streams-rollback-'.uniqid('', true);
        mkdir($directory, 0755, true);
        $this->fixtures[] = $directory;

        // What the rollback has to undo: one page this run modified, one it created.
        // The modified one is read-only, so putting it back cannot succeed quietly.
        file_put_contents($directory.'/modified.md', 'the bytes this run wrote');
        chmod($directory.'/modified.md', 0444);
        file_put_contents($directory.'/created.md', 'a page this run created');

        $residue = $this->rollback($directory, [
            'modified' => 'the bytes that were there before',
            'created' => null,
        ]);

        // The page it created goes (unlink answers to the directory, not the file's
        // own mode). The page that stayed modified is the one reported: under
        // Laravel the failed write arrives as an ErrorException, never as a false
        // return, so this is the branch that has to catch it.
        $this->assertFileDoesNotExist($directory.'/created.md');
        $this->assertCount(1, $residue);
        $this->assertStringContainsString('modified.md', $residue[0]);
        $this->assertSame('the bytes this run wrote', file_get_contents($directory.'/modified.md'));

        chmod($directory.'/modified.md', 0644);
    }

    public function test_a_page_it_cannot_remove_is_named_as_well(): void
    {
        $directory = sys_get_temp_dir().'/streams-rollback-'.uniqid('', true);
        mkdir($directory, 0755, true);
        $this->fixtures[] = $directory;

        // A page this run created, in a directory that will not permit unlinking.
        // This is the residue branch a permission error on a file cannot reach:
        // unlink answers to the directory, not the file.
        $pages = $directory.'/pages';
        mkdir($pages, 0755, true);
        file_put_contents($pages.'/created.md', 'a page this run created');
        chmod($pages, 0555);

        $residue = $this->rollback($pages, ['created' => null]);

        $this->assertCount(1, $residue);
        $this->assertStringContainsString('created.md', $residue[0]);
        $this->assertStringContainsString('still there', $residue[0]);
        $this->assertFileExists($pages.'/created.md');

        chmod($pages, 0755);
    }

    public function test_a_write_that_claimed_success_and_left_nothing_is_named(): void
    {
        $directory = sys_get_temp_dir().'/streams-rollback-'.uniqid('', true);
        mkdir($directory, 0755, true);
        $this->fixtures[] = $directory;

        // The case the exception branch cannot catch: a destination that accepts
        // the write, reports success, and holds none of the bytes. A symlink to
        // /dev/null is that shape — open() and write() both succeed, and nothing
        // is ever there to read back.
        symlink('/dev/null', $directory.'/hollow.md');

        $residue = $this->rollback($directory, ['hollow' => 'the bytes that were there before']);

        $this->assertCount(1, $residue);
        $this->assertStringContainsString('hollow.md', $residue[0]);
        $this->assertStringContainsString('still holds what this run wrote', $residue[0]);

        $this->assertNotSame('the bytes that were there before', @file_get_contents($directory.'/hollow.md'));
    }

    /**
     * Call the rollback the command uses, so its honesty is testable on its own.
     *
     * @param  array<string, ?string>  $previous
     * @return list<string>
     */
    protected function rollback(string $directory, array $previous): array
    {
        $restore = new \ReflectionMethod(SyncDocs::class, 'restore');

        return $restore->invoke(app(SyncDocs::class), $directory, $previous);
    }

    public function test_a_pull_whose_check_passes_writes_and_commits(): void
    {
        $root = $this->fixture();

        $this->sync([
            'direction' => 'pull',
            'package' => 'core',
            '--lint' => true,
            '--commit' => true,
            '--lint-command' => 'test -f '.escapeshellarg($root.'/site/core/policies.md'),
        ]);

        $this->assertStringContainsString('check passed', $this->output);
        $this->assertStringContainsString('committed', $this->output);
        $this->assertStringContainsString('Sync core docs', $this->git($root.'/site', 'log', '--format=%s'));
    }

    public function test_a_check_that_never_reports_is_a_refusal_not_a_pass(): void
    {
        $root = $this->fixture();

        $this->sync([
            'direction' => 'pull',
            'package' => 'core',
            '--lint' => true,
            '--commit' => true,
            '--lint-command' => 'sleep 5',
            '--lint-timeout' => '1',
        ], expect: 1);

        $this->assertStringContainsString('The check did not report', $this->output);

        // Silence bought nothing: no write stood, and certainly no commit.
        $this->assertFileContainsString('Site policy prose.', $root.'/site/core/policies.md');
        $this->assertStringNotContainsString('Sync core docs', $this->git($root.'/site', 'log', '--format=%s'));
    }

    public function test_skipping_the_check_says_so(): void
    {
        $root = $this->fixture();

        $this->sync(['direction' => 'pull', 'package' => 'core', '--skip-lint' => true]);

        $this->assertStringContainsString('--skip-lint', $this->output);
        $this->assertFileContainsString('Package prose for policies.', $root.'/site/core/policies.md');
    }

    public function test_a_dry_run_writes_nothing_even_when_everything_passes(): void
    {
        $root = $this->fixture();

        $this->sync(['direction' => 'pull', 'package' => 'core', '--dry-run' => true]);

        $this->assertStringContainsString('copy policies.md', $this->output);
        $this->assertFileContainsString('Site policy prose.', $root.'/site/core/policies.md');
        $this->assertFileContainsString('Site actions prose.', $root.'/site/core/actions.md');
    }

    public function test_a_second_pull_of_the_same_checkout_has_nothing_left_to_copy(): void
    {
        $root = $this->fixture();

        // Committed, because a second pull that found the first one's work
        // uncommitted would be refused by the cleanliness gate before it got to
        // the point of this test.
        $this->sync(['direction' => 'pull', 'package' => 'core', '--commit' => true, '--skip-lint' => true]);

        // The first pass is what a sync is for. The second is what proves it did
        // not leave the two trees in a state only it could produce: a sync that
        // never converges keeps rewriting files nobody changed. The plan is what
        // shows it — no page left to copy, and the page only this site wrote
        // still reported as kept rather than quietly removed.
        $before = (string) file_get_contents($root.'/site/core/policies.md');

        $this->sync(['direction' => 'pull', 'package' => 'core']);

        $this->assertStringNotContainsString('copy ', $this->output);
        $this->assertStringContainsString('keep authorization.md', $this->output);
        $this->assertSame($before, (string) file_get_contents($root.'/site/core/policies.md'));

        // And converging did not leak: prose came from the package, governance
        // stayed with this site.
        $this->assertStringContainsString('Package prose for policies.', $before);
        $this->assertStringContainsString('status: partial', $before);
        $this->assertStringContainsString('tracking_task: 255', $before);
    }

    protected function sync(array $arguments, int $expect = 0): void
    {
        $code = Artisan::call('docs:sync', $arguments);

        $this->output = Artisan::output();

        $this->assertSame($expect, $code, 'docs:sync said:'.PHP_EOL.$this->output);
    }

    /**
     * Site tree plus a package repository on its own origin, sitting exactly on
     * its upstream until a test moves one side. The package page starts ahead of
     * the site's so that a passing pull has something to copy.
     */
    protected function fixture(): string
    {
        $root = sys_get_temp_dir().'/streams-docs-guards-'.bin2hex(random_bytes(4));

        mkdir($root.'/site/core', 0777, true);
        mkdir($root.'/repo/docs', 0777, true);

        file_put_contents($root.'/site/core/policies.md', <<<'MD'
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
            MD);

        file_put_contents($root.'/site/core/actions.md', <<<'MD'
            ---
            title: Actions
            status: implemented
            nav_title: Actions
            description: What streams.dev has verified about actions.
            tracking_task: 257
            section: packages
            package: core
            order: 6
            tags:
                - actions
            editorial_status: reviewed
            ---

            Site actions prose.
            MD);

        file_put_contents($root.'/site/core/authorization.md', <<<'MD'
            ---
            title: Authorization
            status: implemented
            nav_title: Authorization
            description: Who may do what.
            section: packages
            package: core
            order: 9
            tags:
                - authorization
            editorial_status: reviewed
            ---

            A page only this site wrote, wired into nav and registry.
            MD);

        file_put_contents($root.'/repo/docs/policies.md', $this->packagePage('Policies', 'policies').PHP_EOL);

        $this->gitInit($root.'/site', 'main', 'Site page');
        mkdir($root.'/origin', 0777, true);
        $this->git($root.'/origin', 'init', '-q', '--bare', '.');
        $this->gitInit($root.'/repo', '2.0', 'Package page');
        $this->git($root.'/repo', 'remote', 'add', 'origin', $root.'/origin');
        $this->git($root.'/repo', 'push', '-q', '-u', 'origin', '2.0');

        // Every package path is pointed at a directory that does not exist,
        // unconditionally. A package left unpointed resolves its candidates
        // against base_path() and reaches a real checkout, and one whose path came
        // from the ambient shell — an exported STREAMS_UI_PATH, say — reaches the
        // developer's checkout of it. Nothing here may read either, let alone
        // write to one, so the redirect wins over the environment rather than
        // deferring to it: safety hold t_fd9b0558 is about the real repository,
        // not only about the fallback case. This is the twin of the hole PR #85
        // closed in DocsSyncTest::fixture(), and the ordering below is what
        // closed it: a loop that ran after these two lines would leave the five
        // packages this fixture does not carry pointed at whatever the shell
        // handed the process.
        //
        // The order below is the mechanism, so it is load-bearing. This loop runs
        // first and the checkout this fixture genuinely carries — core — is named
        // after it, so core still wins. A path set BEFORE this loop is
        // overwritten, which is the safe direction to fail: the run reports the
        // package as absent and the test goes red, rather than quietly operating
        // on someone's checkout.
        foreach (PackageDocs::names() as $name) {
            putenv('STREAMS_'.strtoupper($name).'_PATH='.$root.'/absent/'.$name);
        }

        putenv('STREAMS_DOCS_ROOT='.$root.'/site');
        putenv('STREAMS_CORE_PATH='.$root.'/repo');

        $this->fixtures[] = $root;

        return $root;
    }

    /**
     * Commit what a test wrote into the package docs and push it, so the checkout
     * and its upstream stay equal.
     */
    protected function commitAndSyncOrigin(string $root): void
    {
        $this->git($root.'/repo', 'add', '.');
        $this->git($root.'/repo', 'commit', '-q', '-m', 'package edits docs');
        $this->git($root.'/repo', 'push', '-q', '-u', 'origin', '2.0');
    }

    /**
     * Move origin ahead while the checkout stands still. This is the shape of
     * every stale-checkout accident: nothing local looks wrong.
     */
    protected function advanceOrigin(string $root, string $message): void
    {
        $this->git($root.'/repo', 'commit', '-q', '--allow-empty', '-m', $message);
        $this->git($root.'/repo', 'push', '-q', 'origin', '2.0');
        $this->git($root.'/repo', 'reset', '-q', '--hard', 'HEAD~1');
    }

    protected function commitOf(string $directory, string $revision): string
    {
        return trim($this->git($directory, 'rev-parse', $revision));
    }

    /** The working tree of a fixture repository, as porcelain. */
    protected function porcelain(string $directory): string
    {
        return trim($this->git($directory, 'status', '--porcelain'));
    }

    protected function assertFileContainsString(string $expected, string $path): void
    {
        $this->assertStringContainsString($expected, (string) file_get_contents($path), $path.' did not hold '.$expected);
    }

    protected function gitInit(string $directory, string $branch, string $message): void
    {
        $this->git($directory, 'init', '-q', '-b', $branch, '.');
        $this->git($directory, 'config', 'user.email', 'docs-sync@example.com');
        $this->git($directory, 'config', 'user.name', 'Docs Sync Test');
        $this->git($directory, 'add', '.');
        $this->git($directory, 'commit', '-q', '-m', $message);
    }

    /**
     * Run git in a fixture directory and fail loudly with its output, because a
     * fixture that half-built is worse than a test that never ran.
     */
    protected function git(string $directory, string ...$arguments): string
    {
        $process = new Process(array_merge(['git'], $arguments), $directory);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), 'git '.implode(' ', $arguments).':'.PHP_EOL.$output);

        return $output;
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
