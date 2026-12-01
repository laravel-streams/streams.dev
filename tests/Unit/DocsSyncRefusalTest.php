<?php

namespace Tests\Unit;

use App\Console\Commands\SyncDocs;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A refusal is only actionable if the operator can act on the text they were
 * given, so these assert the whole message byte for byte rather than one
 * substring: which page, why, and what to do next. An earlier draft of these
 * messages ended a single-quoted string with '\n', which printed a literal
 * backslash-n at the one point in the output that tells whoever hit it that
 * nothing was written — the shape of assertion here is what catches that.
 *
 * Each message bounds that claim to the package it refuses ("nothing was
 * written for core"), because packages are applied one after another and a
 * later refusal does not undo an earlier one. Whole-message equality is also
 * what keeps the claim bounded: an unqualified "Nothing was written." fails
 * these assertions on the last line.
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
     * A refusal is scoped to its own package, so the run has to account for the
     * packages before it separately. An empty ledger is the only state in which
     * the command may be silent about what it applied, and a populated one names
     * each package with what actually happened to it.
     */
    public function test_a_failure_with_nothing_applied_before_it_claims_nothing_was_applied(): void
    {
        $refusal = 'pull ui refuses: orphan.md has no page here to restore governance from.';

        $this->assertMessage($this->command()->failureFor([], $refusal), $refusal);
    }

    public function test_the_failure_names_each_package_the_run_had_applied_and_what_it_did(): void
    {
        $refusal = 'pull client refuses: orphan.md has no page here to restore governance from.';

        $this->assertMessage(
            $this->command()->failureFor(
                ['core' => 'written', 'ui' => 'written and committed'],
                $refusal
            ),
            <<<'TXT'
            pull client refuses: orphan.md has no page here to restore governance from.
              Applied earlier in this run: core (written), ui (written and committed). Those changes stand.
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

            /** @param array<string, string> $applied */
            public function failureFor(array $applied, string $message): string
            {
                return $this->failure($applied, $message);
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
