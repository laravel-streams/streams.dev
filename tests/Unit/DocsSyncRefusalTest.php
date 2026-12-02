<?php

namespace Tests\Unit;

use App\Console\Commands\SyncDocs;
use App\Support\DocsSyncRefusal;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A refusal `docs:sync` can be acted on, and a run can be accounted for.
 *
 * Those are two different texts and both are asserted here byte for byte. The
 * first is the report an operator reads: which page, why, and what to do next.
 * An earlier draft of these messages ended a single-quoted string with '\n',
 * which printed a literal backslash-n at the one point in the output that tells
 * whoever hit it that nothing was written — whole-message equality is what
 * catches that, and it is also what keeps the claim bounded: an unqualified
 * "Nothing was written." on the last line of a per-package refusal fails here,
 * because packages are applied one after another and a later refusal does not
 * undo an earlier one.
 *
 * The second text is the block a run that stopped early prints last, one line
 * per package. It is asserted the same way, for the same reason: its words are
 * quoted by people who were not watching the run.
 */
class DocsSyncRefusalTest extends TestCase
{
    protected string $root;

    /** @var list<string> */
    protected array $files = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/docs-sync-refusal-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/repo/docs', 0777, true);
        mkdir($this->root.'/site/core', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }

        $this->files = [];

        @rmdir($this->root.'/repo/docs');
        @rmdir($this->root.'/repo');
        @rmdir($this->root.'/site/core');
        @rmdir($this->root.'/site');
        @rmdir($this->root);

        parent::tearDown();
    }

    public function test_a_page_this_site_has_never_had_names_the_page_and_the_work_it_needs(): void
    {
        $source = $this->write('repo/docs/helpers.md', "stale prose\n");

        $this->assertMessage(
            $this->refusal('pull', 'core', $source, $this->root.'/site/core/helpers.md'),
            <<<'TXT'
            pull core refuses: helpers.md has no page here to restore governance from.
              The package has <root>/repo/docs/helpers.md and this site has no <root>/site/core/helpers.md.
              docs:sync will not invent a status: someone who has checked the feature sets status,
              tracking_task and editorial_status on the site page by hand.
              Add the page, its docs/nav.json entry and its docs/registry.json row in one commit,
              then sync again. Nothing was written for core.
            TXT
        );
    }

    public function test_a_page_arriving_without_frontmatter_says_which_page_and_what_to_give_it(): void
    {
        $source = $this->write('repo/docs/policies.md', "Package prose with no frontmatter at all.\n");
        $this->write('site/core/policies.md', "---\ntitle: Policies\nstatus: partial\n---\n\nSite prose.\n");

        $this->assertMessage(
            $this->refusal('pull', 'core', $source, $this->root.'/site/core/policies.md'),
            <<<'TXT'
            pull core refuses: policies.md arrives with no YAML frontmatter, so the governance of the
              page here has nowhere to go: <root>/site/core/policies.md.
              Give that page a frontmatter block where it is written, then sync again.
              Nothing was written for core.
            TXT
        );
    }

    public function test_a_field_the_site_cannot_answer_names_the_field_and_says_who_sets_it(): void
    {
        $source = $this->write('repo/docs/narrow.md', "---\ntitle: Narrow\ntracking_task: 999\n---\n\nPackage prose.\n");
        $this->write('site/core/narrow.md', "---\ntitle: Narrow\nstatus: partial\n---\n\nSite prose.\n");

        $this->assertMessage(
            $this->refusal('pull', 'core', $source, $this->root.'/site/core/narrow.md'),
            <<<'TXT'
            pull core refuses: narrow.md carries tracking_task and the page here has no value to restore it from.
              <root>/site/core/narrow.md has no such line to put back.
              Set tracking_task on the site page yourself. docs:sync copies prose,
              it does not certify it. Nothing was written for core.
            TXT
        );
    }

    /**
     * The end of a run that did not reach every package is a block, one line per
     * package, and the block is where a reader looks to find out what the run did
     * to the packages the refusal does not name. These build dispositions with
     * the command's own builders and assert the rendered block as a whole, so a
     * word that drifts — `not evaluated` becoming `skipped`, a page count going
     * missing — fails here rather than in someone's recollection of the output.
     */
    public function test_a_run_that_applied_nothing_prints_the_block_and_says_nothing_was_written(): void
    {
        $command = $this->command();

        $this->assertMessage(
            $command->blockFor([
                'core' => $command->refusedFor('core', 'helpers.md has no page here to restore governance from.'),
            ]),
            <<<'TXT'
            docs:sync stopped. 0 packages applied, 1 refused, 0 not evaluated.
              core  refused  helpers.md has no page here to restore governance from.
              Nothing was written.
            TXT
        );
    }

    public function test_the_block_prints_the_commit_and_the_page_count_of_a_package_it_applied(): void
    {
        $command = $this->command();

        $this->assertMessage(
            $command->blockFor([
                'core' => $command->appliedFor('2b1d1d7', 1),
                'ui' => $command->refusedFor('ui', 'orphan.md has no page here to restore governance from.'),
                'api' => $command->notEvaluatedFor(),
            ]),
            <<<'TXT'
            docs:sync stopped. 1 package applied, 1 refused, 1 not evaluated.
              core  applied  committed 2b1d1d7  (1 page)
              ui    refused  orphan.md has no page here to restore governance from.
              api   not evaluated
              applied pages are already committed in their destination repository; this
              run will not undo them. Nothing was written for the packages listed as
              refused or not evaluated.
            TXT
        );
    }

    /**
     * `committed <sha>` and `written, not committed` are different promises: one
     * says a commit exists, the other says no commit exists. A run that wrote a
     * page and then refused before committing may not borrow the first, and it
     * may not print an empty hash where a hash would have gone.
     */
    public function test_a_package_written_without_a_commit_is_not_permitted_to_borrow_one(): void
    {
        $command = $this->command();

        $this->assertMessage(
            $command->blockFor([
                'core' => $command->appliedFor(null, 2),
                'ui' => $command->refusedFor('ui', 'orphan.md has no page here to restore governance from.'),
            ]),
            <<<'TXT'
            docs:sync stopped. 1 package applied, 1 refused, 0 not evaluated.
              core  applied  written, not committed  (2 pages)
              ui    refused  orphan.md has no page here to restore governance from.
              applied pages are written in their destination repository as the lines above
              record them, and this run will not undo them. Nothing was written for the
              packages listed as refused or not evaluated.
            TXT
        );
    }

    /**
     * A package the apply pass never reached is the case the block exists for.
     * `ok`, `clean` and `unchanged` would each report a fact nobody checked, so
     * the line says only that it was not evaluated — and it says it of itself,
     * because every other package on the block is named by its own word.
     *
     * The header counts applied, refused and not evaluated, which is what the
     * ruling specifies; a package reported `unchanged` is in neither count, and
     * the lines under the header are the complete account, one per package.
     */
    public function test_a_package_the_run_never_reached_claims_nothing_about_itself(): void
    {
        $command = $this->command();

        $this->assertMessage(
            $command->blockFor([
                'core' => $command->appliedFor('2b1d1d7', 1),
                'ui' => $command->unchangedFor(),
                'api' => $command->refusedFor('api', 'the docs checks failed.'),
                'sdk' => $command->notEvaluatedFor(),
            ]),
            <<<'TXT'
            docs:sync stopped. 1 package applied, 1 refused, 1 not evaluated.
              core  applied  committed 2b1d1d7  (1 page)
              ui    unchanged
              api   refused  the docs checks failed.
              sdk   not evaluated
              applied pages are already committed in their destination repository; this
              run will not undo them. Nothing was written for the packages listed as
              refused or not evaluated.
            TXT
        );
    }

    /**
     * The unqualified sentence is a claim about the whole run, and a run that
     * wrote a page it could not put back has not earned it — not even when it
     * committed nothing and applied no package. This is the one disposition the
     * block's closing sentence cannot derive from counts alone.
     */
    public function test_a_refusal_that_left_a_page_behind_is_not_permitted_to_say_nothing_was_written(): void
    {
        $command = $this->command();

        $reason = 'the docs checks failed, and this run could not put 1 of the files it wrote back.';

        $this->assertMessage(
            $command->blockFor(['core' => $command->refusedFor('core', $reason, 1)]),
            <<<'TXT'
            docs:sync stopped. 0 packages applied, 1 refused, 0 not evaluated.
              core  refused  the docs checks failed, and this run could not put 1 of the files it wrote back.
              Nothing was committed. The refusal above names files this run wrote that it
              could not put back, so the tree it left is not the tree it found.
            TXT
        );
    }

    /**
     * The command's own page-shaping step, reachable without a container: it
     * reads two files and returns bytes, which is everything a refusal is.
     */
    protected function refusal(string $direction, string $package, string $source, string $destination): string
    {
        try {
            $bytes = $this->command()->message($direction, $package, $source, $destination);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        $this->fail("Expected a refusal; the sync returned bytes for {$destination} instead.");
    }

    protected function command(): SyncDocs
    {
        return new class extends SyncDocs
        {
            public function message(string $direction, string $package, string $source, string $destination): string
            {
                return $this->outbound($direction, $package, $source, $destination);
            }

            /** @param array<string, array<string, mixed>> $dispositions */
            public function blockFor(array $dispositions): string
            {
                return $this->dispositionBlock($dispositions);
            }

            /** @return array<string, mixed> */
            public function appliedFor(?string $sha, int $pages): array
            {
                return $this->applied($sha, $pages);
            }

            /** @return array<string, mixed> */
            public function unchangedFor(): array
            {
                return $this->unchanged();
            }

            /** @return array<string, mixed> */
            public function notEvaluatedFor(): array
            {
                return $this->notEvaluated();
            }

            /** @return array<string, mixed> */
            public function refusedFor(string $package, string $reason, int $residue = 0): array
            {
                return $this->refusedBy(DocsSyncRefusal::raised(
                    $package,
                    $reason,
                    ['the operator report; its text is asserted by the cases above'],
                    $residue
                ));
            }
        };
    }

    /**
     * Whole-message equality, with the fixture directory reduced to a
     * placeholder so the sentence around it is what is actually asserted.
     */
    protected function assertMessage(string $actual, string $expected): void
    {
        $this->assertSame($expected, str_replace($this->root, '<root>', $actual));
        $this->assertStringNotContainsString('\n', $actual);
    }

    protected function write(string $relative, string $contents): string
    {
        $path = $this->root.'/'.$relative;
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }
}
