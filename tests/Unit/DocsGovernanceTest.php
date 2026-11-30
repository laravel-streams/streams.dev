<?php

namespace Tests\Unit;

use App\Support\DocsGovernance;
use PHPUnit\Framework\TestCase;

/**
 * The governance lines are the only thing docs:sync is allowed to touch, so
 * everything here asserts an exact byte string: what survives a strip, and
 * where a restored line lands back. "It looked right" is not enough for a tool
 * that rewrites files it cannot review afterwards.
 */
class DocsGovernanceTest extends TestCase
{
    /**
     * A site page with its governance keys scattered through the block, which
     * is what real pages look like: the panel writes them where the author
     * typed them, and a sync has no business re-ordering them.
     */
    protected const SITE = <<<'MD'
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

    public function test_strip_removes_the_three_governance_lines_and_nothing_else(): void
    {
        $expected = <<<'MD'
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

        $this->assertSame($expected."\n", DocsGovernance::strip(static::SITE."\n"));
    }

    public function test_a_governance_key_nested_under_another_key_is_not_a_governance_field(): void
    {
        $markdown = <<<'MD'
            ---
            title: Matrix
            checks:
                status: partial
            matrix:
                - tracking_task: 12
            tags:
                - status
            ---

            Prose.
            MD;

        $this->assertSame($markdown, DocsGovernance::strip($markdown));
        $this->assertSame([], DocsGovernance::keys($markdown));
        $this->assertSame([], DocsGovernance::record($markdown));
    }

    public function test_restore_puts_each_line_back_where_the_site_had_it(): void
    {
        // The package's own page: prose it wrote, the seven descriptive keys,
        // and a readiness marker of its own the site has no use for.
        $package = <<<'MD'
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

        $expected = <<<'MD'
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

        $restored = DocsGovernance::restore($package."\n", DocsGovernance::record(static::SITE."\n"));

        $this->assertSame($expected."\n", $restored);
        $this->assertStringNotContainsString('ready', $restored);
        $this->assertStringContainsString('Package policy prose.', $restored);
    }

    public function test_a_pull_of_unchanged_prose_reproduces_the_site_page_exactly(): void
    {
        $this->assertSame(
            static::SITE."\n",
            DocsGovernance::restore(
                DocsGovernance::strip(static::SITE."\n"),
                DocsGovernance::record(static::SITE."\n")
            )
        );
    }

    public function test_the_body_is_carried_untouched_however_yaml_it_looks(): void
    {
        $markdown = <<<'MD'
            ---
            title: Odd
            status: implemented
            tracking_task: 267
            ---

            A horizontal rule, a fence and a line that parses as YAML:

            ---

            ```yaml
            status: ready
            ```

              trailing whitespace here:
            MD;

        $body = substr($markdown, strpos($markdown, "\n\n"));

        $this->assertSame($body, substr(DocsGovernance::strip($markdown), strpos(DocsGovernance::strip($markdown), "\n\n")));
        $this->assertStringContainsString("\n---\n", DocsGovernance::strip($markdown));
        $this->assertStringContainsString('trailing whitespace here:', DocsGovernance::strip($markdown));
    }

    public function test_keys_are_reported_once_and_in_the_order_the_page_writes_them(): void
    {
        $this->assertSame(
            ['status', 'tracking_task', 'editorial_status'],
            DocsGovernance::keys(static::SITE."\n")
        );

        $this->assertSame(
            ['status', 'tracking_task'],
            DocsGovernance::keys("---\ntitle: X\nstatus: partial\nstatus: planned\ntracking_task: 1\n---\n\nProse\n")
        );
    }

    public function test_a_page_without_frontmatter_is_neither_stripped_nor_rewritten(): void
    {
        $markdown = "stale page with no frontmatter at all\n";

        $this->assertNull(DocsGovernance::lines($markdown));
        $this->assertSame($markdown, DocsGovernance::strip($markdown));
        $this->assertSame($markdown, DocsGovernance::restore($markdown, DocsGovernance::record(static::SITE)));
        $this->assertSame([], DocsGovernance::keys($markdown));
    }

    public function test_a_block_holding_only_governance_becomes_an_empty_block_not_a_blank_line(): void
    {
        $this->assertSame("---\n---\n\nProse\n", DocsGovernance::strip("---\nstatus: partial\n---\n\nProse\n"));
    }

    public function test_frontmatter_closed_at_end_of_file_is_still_frontmatter(): void
    {
        $markdown = "---\ntitle: X\nstatus: partial\n---";

        $this->assertSame(['title: X', 'status: partial'], DocsGovernance::lines($markdown));
        $this->assertSame("---\ntitle: X\n---", DocsGovernance::strip($markdown));
    }
}
