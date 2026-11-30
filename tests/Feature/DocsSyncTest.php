<?php

namespace Tests\Feature;

use App\Support\DocsGovernance;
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
 * no site value to restore. Every case runs against temp fixtures: this suite
 * never writes a real package repository.
 */
class DocsSyncTest extends TestCase
{
    /** @var list<string> */
    protected array $fixtures = [];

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

    protected function tearDown(): void
    {
        putenv('STREAMS_DOCS_ROOT');
        putenv('STREAMS_CORE_PATH');
        unset($_ENV['STREAMS_DOCS_ROOT'], $_ENV['STREAMS_CORE_PATH']);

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

    protected function fixture(string $branch): string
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

        $this->gitInit($root.'/site', 'main');
        $this->gitInit($root.'/repo', $branch);

        putenv('STREAMS_DOCS_ROOT='.$root.'/site');
        putenv('STREAMS_CORE_PATH='.$root.'/repo');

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
