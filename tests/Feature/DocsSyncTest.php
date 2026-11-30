<?php

namespace Tests\Feature;

use App\Support\PackageDocs;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * docs:sync refuses before it destroys.
 *
 * These tests are written against the damage this command has actually done: a
 * stale checkout copying older prose over newer site pages while reporting zero
 * deletions, pulls deleting site pages that nav.json and registry.json still
 * point at, and package frontmatter landing in the site corpus and only failing
 * later, in CI, after the commit. Every gate has to fire before the first write.
 *
 * The command runs through Artisan::call rather than $this->artisan() because a
 * refusal names several things on one line (both commits, every offending page)
 * and that is exactly what these tests have to read.
 */
class DocsSyncTest extends TestCase
{
    /** @var list<string> */
    protected array $fixtures = [];

    protected function tearDown(): void
    {
        foreach (PackageDocs::names() as $package) {
            $this->forgetEnv('STREAMS_'.strtoupper($package).'_PATH');
        }

        $this->forgetEnv('STREAMS_DOCS_ROOT');

        foreach ($this->fixtures as $path) {
            $this->removeTree($path);
        }

        parent::tearDown();
    }

    public function test_push_copies_the_site_and_keeps_pages_the_package_has_on_its_own()
    {
        $root = $this->fixture('2.0');

        [$code, $output] = $this->push(['--dry-run' => true]);
        $this->assertSynced($code, $output, 'copy introduction.md', 'keep helpers.md');
        $this->assertSame($this->page('introduction', 'Old intro'), file_get_contents($root.'/repo/docs/introduction.md'));

        [$code, $output] = $this->push();
        $this->assertSynced($code, $output, 'copy introduction.md');

        $this->assertStringContainsString('Site intro body.', file_get_contents($root.'/repo/docs/introduction.md'));
        $this->assertFileExists($root.'/repo/docs/extra.md');
        $this->assertFileExists($root.'/repo/docs/helpers.md', 'a page only the package has must survive a push');
    }

    public function test_nothing_is_deleted_without_prune_and_every_deletion_is_printed()
    {
        $root = $this->fixture('2.0');

        [$code, $output] = $this->push(['--dry-run' => true]);
        $this->assertSynced($code, $output);
        $this->assertStringNotContainsString('delete helpers.md', $output);
        $this->assertStringContainsString('keep helpers.md', $output);

        [$code, $output] = $this->push(['--dry-run' => true, '--prune' => true]);
        $this->assertSynced($code, $output, 'delete helpers.md');
        $this->assertFileExists($root.'/repo/docs/helpers.md', 'a dry run writes nothing');

        [$code, $output] = $this->push(['--prune' => true]);
        $this->assertSynced($code, $output, 'delete helpers.md');
        $this->assertFileDoesNotExist($root.'/repo/docs/helpers.md');
    }

    public function test_a_pull_keeps_site_pages_the_package_does_not_have()
    {
        $root = $this->fixture('2.0');
        $this->writeRepoPage($root, 'introduction', 'From repo');

        [$code, $output] = $this->pull();
        $this->assertSynced($code, $output, 'copy introduction.md', 'keep extra.md');

        $this->assertSame($this->page('introduction', 'From repo'), file_get_contents($root.'/site/core/introduction.md'));
        $this->assertFileExists($root.'/site/core/extra.md', 'a site-only page is not this pull to delete');
        $this->assertFileExists($root.'/site/core/helpers.md');
    }

    public function test_page_option_copies_one_file_and_leaves_the_rest()
    {
        $root = $this->fixture('2.0');

        [$code, $output] = $this->push(['--page' => 'introduction']);
        $this->assertSynced($code, $output, 'copy introduction.md');
        $this->assertStringNotContainsString('keep extra.md', $output, '--page leaves other pages alone');

        $this->assertStringContainsString('Site intro body.', file_get_contents($root.'/repo/docs/introduction.md'));
        $this->assertFileExists($root.'/repo/docs/helpers.md');
        $this->assertFileDoesNotExist($root.'/repo/docs/extra.md');
    }

    public function test_a_checkout_on_the_wrong_branch_is_refused()
    {
        $root = $this->fixture('main');
        $before = file_get_contents($root.'/repo/docs/introduction.md');

        [$code, $output] = $this->push();
        $this->assertRefused($code, $output, 'is on main');
        $this->assertSame($before, file_get_contents($root.'/repo/docs/introduction.md'));
    }

    public function test_uncommitted_docs_are_left_alone()
    {
        $root = $this->fixture('2.0');
        file_put_contents($root.'/repo/docs/introduction.md', "dirty\n");

        [$code, $output] = $this->push();
        $this->assertRefused($code, $output, 'uncommitted changes');
        $this->assertSame("dirty\n", file_get_contents($root.'/repo/docs/introduction.md'));
    }

    public function test_a_checkout_behind_its_upstream_is_refused_naming_both_commits()
    {
        // The silent one. A pull reads the working tree, so a checkout nobody
        // updated copies the past over the present and reports no deletions at all.
        $root = $this->fixture('2.0');
        $stale = file_get_contents($root.'/site/core/introduction.md');
        $local = $this->rev($root.'/repo', 'HEAD');
        $published = $this->remoteCommit($root, $this->page('introduction', 'Published intro'));

        [$code, $output] = $this->pull();
        $this->assertRefused($code, $output, 'behind', $local, $published);
        $this->assertSame($stale, file_get_contents($root.'/site/core/introduction.md'));
    }

    public function test_a_checkout_with_unpushed_commits_is_refused()
    {
        // A push onto a checkout whose commits never landed would rewrite
        // published history from a tree only this machine has.
        $root = $this->fixture('2.0');
        file_put_contents($root.'/repo/notes.txt', "local only\n");
        $this->commit($root.'/repo');
        $before = file_get_contents($root.'/repo/docs/introduction.md');

        [$code, $output] = $this->push();
        $this->assertRefused($code, $output, 'ahead');
        $this->assertSame($before, file_get_contents($root.'/repo/docs/introduction.md'));
    }

    public function test_a_checkout_that_has_never_been_published_is_refused()
    {
        // Nothing to compare against is not the same as nothing wrong.
        $root = $this->fixture('2.0', published: false);

        [$code, $output] = $this->pull();
        $this->assertRefused($code, $output, 'no upstream');
    }

    public function test_pages_that_fail_the_shared_schema_are_refused_before_anything_is_written()
    {
        $root = $this->fixture('2.0');
        file_put_contents(
            $root.'/repo/docs/introduction.md',
            "---\ntitle: No schema\nsection: packages\npackage: core\n---\n\nNo description, no order, no tags, no status.\n"
        );
        file_put_contents($root.'/repo/docs/helpers.md', "# Help\n\nNo frontmatter at all.\n");
        $this->commitRepo($root);

        $site = file_get_contents($root.'/site/core/introduction.md');

        [$code, $output] = $this->pull();
        $this->assertRefused(
            $code,
            $output,
            'introduction.md is missing nav_title, description, order, tags, status',
            'helpers.md has no YAML frontmatter'
        );

        $this->assertSame($site, file_get_contents($root.'/site/core/introduction.md'));
        $this->assertFileDoesNotExist($root.'/site/core/helpers.md', 'the gate runs before the copy, not after it');
    }

    public function test_force_overrides_the_schema_gate_and_nothing_else()
    {
        $root = $this->fixture('2.0');
        file_put_contents($root.'/repo/docs/helpers.md', "# Help\n\nNo frontmatter at all.\n");
        $this->commitRepo($root);

        [$code, $output] = $this->pull(['--force' => true]);
        $this->assertSynced($code, $output, '--force: copying 1 page(s)', 'helpers.md has no YAML frontmatter');
        $this->assertStringContainsString('No frontmatter', file_get_contents($root.'/site/core/helpers.md'));

        // The same tree, now also stale: --force must not talk its way past freshness.
        $this->commit($root.'/site');
        $this->remoteCommit($root, $this->page('introduction', 'Published intro'));

        [$code, $output] = $this->pull(['--force' => true]);
        $this->assertRefused($code, $output, 'behind');
    }

    public function test_a_page_that_nav_or_registry_still_lists_is_never_deleted()
    {
        $root = $this->fixture('2.0');
        file_put_contents($root.'/nav.json', json_encode([
            'core' => ['groups' => [['pages' => ['extra']]]],
        ]));
        file_put_contents($root.'/registry.json', json_encode([
            ['page' => 'docs/packages/core/extra.md'],
        ]));

        [$code, $output] = $this->pull(['--prune' => true]);
        $this->assertRefused($code, $output, 'Refusing to delete extra.md', 'nav.json', 'registry.json');
        $this->assertFileExists($root.'/site/core/extra.md');

        file_put_contents($root.'/nav.json', '{}');
        file_put_contents($root.'/registry.json', '[]');

        [$code, $output] = $this->pull(['--prune' => true]);
        $this->assertSynced($code, $output, 'delete extra.md');
        $this->assertFileDoesNotExist($root.'/site/core/extra.md');
    }

    public function test_a_nav_file_that_is_not_json_cannot_be_cleared_for_deletion()
    {
        $root = $this->fixture('2.0');
        file_put_contents($root.'/nav.json', '{not json');

        [$code, $output] = $this->pull(['--prune' => true]);
        $this->assertRefused($code, $output, 'is not valid JSON');
        $this->assertFileExists($root.'/site/core/extra.md');
    }

    public function test_push_needs_an_explicit_package()
    {
        // A push to every package at once has no reviewable diff and no undo.
        $this->fixture('2.0');

        $code = Artisan::call('docs:sync', ['direction' => 'push', '--skip-lint' => true]);
        $this->assertRefused($code, Artisan::output(), 'push needs a package name');
    }

    public function test_a_pull_restores_the_tree_when_the_docs_lint_fails()
    {
        // The copy can be byte-perfect and still wrong for this site: package
        // frontmatter used to fail DocsContentTest only after the commit.
        $root = $this->fixture('2.0');
        $before = [
            'introduction' => file_get_contents($root.'/site/core/introduction.md'),
            'extra' => file_get_contents($root.'/site/core/extra.md'),
        ];
        $this->writeRepoPage($root, 'introduction', 'From repo');
        $this->writeRepoPage($root, 'second', 'Brand new page');

        [$code, $output] = $this->sync('pull', ['--lint-command' => 'exit 1', '--commit' => true], lint: true);

        $this->assertSame(Command::FAILURE, $code, $output);
        $this->assertStringContainsString('restored', $output);
        $this->assertSame($before['introduction'], file_get_contents($root.'/site/core/introduction.md'));
        $this->assertSame($before['extra'], file_get_contents($root.'/site/core/extra.md'));
        $this->assertFileDoesNotExist($root.'/site/core/second.md', 'a page the failed lint brought in must go back out');
        $this->assertSame('', $this->gitStatus($root.'/site'), 'a refused pull leaves no commit and no dirty file');
    }

    public function test_a_pull_lints_before_it_commits()
    {
        $root = $this->fixture('2.0');
        $marker = $root.'/lint-ran';
        $this->writeRepoPage($root, 'introduction', 'From repo');

        [$code, $output] = $this->sync('pull', [
            '--lint-command' => 'touch '.escapeshellarg($marker),
            '--commit' => true,
        ], lint: true);

        $this->assertSynced($code, $output, 'lint passed', 'committed');
        $this->assertFileExists($marker, 'the lint has to run before the commit');
        $this->assertSame($this->page('introduction', 'From repo'), file_get_contents($root.'/site/core/introduction.md'));
        $this->assertStringContainsString('Sync core docs', $this->git($root.'/site', ['git', 'log', '-1', '--pretty=%s'])['out']);
    }

    public function test_pull_then_push_then_pull_reports_unchanged_for_every_package()
    {
        // Idempotence is the contract: if a sync still has an opinion after both
        // directions ran, the two corpora disagree and a human has to know.
        foreach (PackageDocs::names() as $package) {
            $root = $this->fixture(PackageDocs::PACKAGES[$package]['branch'], package: $package, identical: true);

            foreach (['pull', 'push', 'pull'] as $direction) {
                [$code, $output] = $this->sync($direction, ['package' => $package]);

                $this->assertSame(Command::SUCCESS, $code, "{$direction} {$package}: {$output}");
                $this->assertStringContainsString('unchanged', $output, "{$direction} {$package}");
                $this->assertStringNotContainsString('copy ', $output, "{$direction} {$package}");
            }

            $this->assertSame('', $this->gitStatus($root.'/site'), "{$package} site tree");
            $this->assertSame('', $this->gitStatus($root.'/repo'), "{$package} checkout tree");
        }
    }

    public function test_a_release_candidate_checkout_is_never_the_first_candidate()
    {
        // The release-candidate tree exists to be installed, not to hold docs.
        // If it wins the lookup, docs are read from and written to a tree the
        // package class itself says they do not belong in.
        $expected = [
            'core' => ['../_packages/streams-core', '../streams-core', '../_rc/streams-core'],
            'ui' => ['../_packages/streams-ui', '../streams-ui', '../_rc/streams-ui'],
            'api' => ['../_packages/streams-api', '../streams-api', '../_rc/streams-api'],
            'sdk' => ['../_packages/streams-sdk', '../streams-sdk', '../_rc/streams-sdk'],
            'testing' => ['../_packages/streams-testing', '../streams-testing', '../_rc/streams-testing'],
        ];

        foreach ($expected as $package => $candidates) {
            $this->assertSame($candidates, PackageDocs::PACKAGES[$package]['candidates'], "{$package} candidates");
            $this->assertStringNotContainsString('_rc', $candidates[0], "{$package} must not prefer the release candidate");
        }
    }

    public function test_push_flag_requires_commit()
    {
        [$code, $output] = $this->sync('push', ['--push' => true]);
        $this->assertRefused($code, $output, '--push requires --commit');
    }

    public function test_hub_guides_are_not_part_of_the_sync()
    {
        $root = $this->fixture('2.0');
        $hub = md5_file(base_path('streams/data/docs/introduction.md'));
        $nav = md5_file(base_path('docs/nav.json'));

        [$code, $output] = $this->push();
        $this->assertSynced($code, $output);

        $this->assertSame($hub, md5_file(base_path('streams/data/docs/introduction.md')));
        $this->assertSame($nav, md5_file(base_path('docs/nav.json')));
        $this->assertFileDoesNotExist($root.'/repo/docs/nav.json');
        $this->assertDirectoryDoesNotExist($root.'/repo/streams');
    }

    public function test_a_lint_that_never_reports_is_a_refusal_not_a_pass()
    {
        // A hung or killed lint says nothing about the tree. Silence must not read
        // as the gate having passed; the write goes back and the run fails.
        $root = $this->fixture('2.0');
        $before = file_get_contents($root.'/site/core/introduction.md');
        $this->writeRepoPage($root, 'introduction', 'From repo');

        [$code, $output] = $this->sync('pull', [
            '--lint-command' => 'sleep 5',
            '--lint-timeout' => '1',
            '--commit' => true,
        ], lint: true);

        $this->assertSame(Command::FAILURE, $code, $output);
        $this->assertStringContainsString('did not report', $output);
        $this->assertSame($before, file_get_contents($root.'/site/core/introduction.md'), 'the tree still went back');
        $this->assertSame('', $this->gitStatus($root.'/site'));
    }

    /**
     * @return array{0: int, 1: string}
     */
    protected function pull(array $options = []): array
    {
        return $this->sync('pull', $options);
    }

    /**
     * @return array{0: int, 1: string}
     */
    protected function push(array $options = []): array
    {
        return $this->sync('push', $options);
    }

    /**
     * Run a sync. The post-write lint is off unless the test is about the lint,
     * because the default lint is the whole docs suite.
     *
     * @return array{0: int, 1: string}
     */
    protected function sync(string $direction, array $options = [], bool $lint = false): array
    {
        if (! $lint) {
            $options['--skip-lint'] = true;
        }

        $code = Artisan::call('docs:sync', $options + [
            'direction' => $direction,
            'package' => 'core',
        ]);

        return [$code, Artisan::output()];
    }

    protected function assertSynced(int $code, string $output, string ...$needles): void
    {
        $this->assertSame(Command::SUCCESS, $code, $output);

        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $output);
        }
    }

    protected function assertRefused(int $code, string $output, string ...$needles): void
    {
        $this->assertSame(Command::FAILURE, $code, $output);

        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $output);
        }
    }

    /**
     * A package checkout and the site folder it syncs to, both committed, the
     * checkout tracking a published branch, which is the only state docs:sync
     * accepts. $published: false leaves the branch unpushed.
     */
    protected function fixture(string $branch, bool $published = true, string $package = 'core', bool $identical = false): string
    {
        $root = realpath(sys_get_temp_dir()).'/streams-docs-sync-'.bin2hex(random_bytes(4));
        mkdir($root.'/site/'.$package, 0777, true);
        mkdir($root.'/repo/docs', 0777, true);

        $intro = $this->page('introduction', 'Site intro');

        file_put_contents($root.'/site/'.$package.'/introduction.md', $intro);
        file_put_contents($root.'/repo/docs/introduction.md', $identical ? $intro : $this->page('introduction', 'Old intro'));

        if (! $identical) {
            file_put_contents($root.'/site/'.$package.'/extra.md', $this->page('extra', 'Site only', $package));
            file_put_contents($root.'/repo/docs/helpers.md', $this->page('helpers', 'Package only', $package));
        }

        $this->gitInit($root.'/site', 'main');
        $this->gitInit($root.'/repo', $branch);

        mkdir($root.'/remote.git', 0777, true);
        $this->git($root.'/remote.git', ['git', 'init', '--bare', '--initial-branch='.$branch, '.']);
        $this->git($root.'/repo', ['git', 'remote', 'add', 'origin', $root.'/remote.git']);

        if ($published) {
            $this->git($root.'/repo', ['git', 'push', '-u', 'origin', $branch]);
        }

        putenv('STREAMS_DOCS_ROOT='.$root.'/site');
        putenv('STREAMS_'.strtoupper($package).'_PATH='.$root.'/repo');

        $this->fixtures[] = $root;

        return $root;
    }

    /**
     * Publish a commit to the checkout's remote from a second clone, leaving the
     * checkout behind it. Returns the new remote commit.
     */
    protected function remoteCommit(string $root, string $contents, string $id = 'introduction'): string
    {
        $branch = PackageDocs::branch($root.'/repo');
        $other = $root.'/published';
        mkdir($other, 0777, true);
        $this->git($root, ['git', 'clone', '--quiet', '--branch', $branch, $root.'/remote.git', $other]);
        file_put_contents($other.'/docs/'.$id.'.md', $contents);
        $this->git($other, ['git', 'config', 'user.email', 'docs-sync@example.com']);
        $this->git($other, ['git', 'config', 'user.name', 'Docs Sync Test']);
        $this->commit($other);
        $this->git($other, ['git', 'push', '--quiet', 'origin', $branch]);

        return $this->rev($other, 'HEAD');
    }

    protected function writeRepoPage(string $root, string $id, string $title, string $package = 'core'): void
    {
        file_put_contents($root.'/repo/docs/'.$id.'.md', $this->page($id, $title, $package));
        $this->commitRepo($root);
    }

    /**
     * Commit the checkout and publish it, because docs:sync only accepts a
     * checkout that matches its upstream.
     */
    protected function commitRepo(string $root): void
    {
        $this->commit($root.'/repo');
        $this->git($root.'/repo', ['git', 'push', 'origin', PackageDocs::branch($root.'/repo')]);
    }

    /**
     * A page carrying every key the shared schema requires.
     */
    protected function page(string $id, string $title, string $package = 'core'): string
    {
        return implode("\n", [
            '---',
            "title: {$title}",
            "nav_title: {$title}",
            "description: Fixture page {$id} for the {$package} corpus.",
            'section: packages',
            "package: {$package}",
            'order: 10',
            'tags: [docs]',
            'status: implemented',
            'tracking_task: null',
            '---',
            '',
            "{$title} body.",
            '',
        ]);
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

    /**
     * @param  list<string>  $command
     * @return array{out: string, err: string}
     */
    protected function git(string $directory, array $command): array
    {
        $process = new Process($command, $directory);
        $process->mustRun();

        return ['out' => trim($process->getOutput()), 'err' => trim($process->getErrorOutput())];
    }

    protected function rev(string $directory, string $revision): string
    {
        return $this->git($directory, ['git', 'rev-parse', $revision])['out'];
    }

    protected function gitStatus(string $directory): string
    {
        return $this->git($directory, ['git', 'status', '--porcelain'])['out'];
    }

    protected function forgetEnv(string $name): void
    {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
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
