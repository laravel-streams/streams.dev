<?php

namespace Tests\Feature;

use App\Support\DocsNav;
use Tests\TestCase;

/**
 * Governance guard for the `status` field (doctrine C, t_28ced91f).
 *
 * docs/registry.json is the sole truth-maker for a page's status: every row
 * carries the proof commit and the written finding behind it. A docs/nav.json
 * group heading is a hand-maintained label, but resources/views/partials/
 * sidebar.blade.php renders it verbatim above the page links, so a label that
 * names a status restates the governance field to the reader.
 *
 * Nothing compared the restatement to the audit, and it drifted: core/
 * authorization and sdk/tap were filed under a "Planned" heading while the
 * registry audited both as `implemented` (t_e8ffd122). DocsRegistryTest
 * compares the registry against frontmatter, and DocsContentTest only proves
 * the nav points at real files — neither looks at a label.
 *
 * The rule is deliberately one-directional: the audit decides status, and a
 * heading is free to stay out of the argument ("Start", "Extend", "Tools").
 * Only a label that IS a status word can contradict the audit, and then every
 * page it files must carry that status. Both repairs satisfy it — rename the
 * heading, or correct the audit — which is the point: the two sources can no
 * longer disagree silently.
 */
class DocsNavStatusTest extends TestCase
{
    /**
     * Same enum as DocsContentTest::STATUSES and the assertContains in
     * DocsRegistryTest::test_audited_rows_match_frontmatter_and_have_proof.
     * Change it in all three places together.
     */
    protected const STATUSES = ['implemented', 'partial', 'planned'];

    public function test_nav_group_labels_that_name_a_status_agree_with_the_registry(): void
    {
        $audited = $this->auditedStatuses();
        $groups = 0;

        foreach (DocsNav::packages() as $package => $config) {
            foreach ($config['groups'] ?? [] as $group) {
                $groups++;
                $this->assertArrayHasKey('label', $group, "{$package} has a nav group without a label.");

                $claimed = strtolower(trim((string) $group['label']));

                if (! in_array($claimed, static::STATUSES, true)) {
                    continue; // A heading that makes no status claim cannot contradict the audit.
                }

                $this->assertNotEmpty($group['pages'], "{$package} group \"{$group['label']}\" files no pages.");

                foreach ($group['pages'] as $id) {
                    $page = "docs/packages/{$package}/{$id}.md";

                    $this->assertArrayHasKey(
                        $page,
                        $audited,
                        "{$page} is filed under the \"{$group['label']}\" heading but has no docs/registry.json row. ".
                        'The proof audit is the truth-maker for status, so the page has to be registered.'
                    );

                    $this->assertSame(
                        $claimed,
                        $audited[$page],
                        "{$page} is filed under the nav heading \"{$group['label']}\" while docs/registry.json audits it as "
                        .("\"{$audited[$page]}\". Either rename the heading or re-audit the page; the sidebar may not claim a ").
                        'status the proof audit does not record.'
                    );
                }
            }
        }

        // Guards the guard: nav.json still carries the group structure this test reads,
        // so a green run is a real comparison and not an empty loop. A repair that
        // renames every status-word heading is still allowed to land here, because a
        // heading that claims no status has nothing left to contradict.
        $this->assertGreaterThan(0, $groups, 'docs/nav.json has no groups, so there were no labels to compare.');
    }

    public function test_every_nav_page_resolves_to_an_audited_page(): void
    {
        $audited = $this->auditedStatuses();
        $resolved = 0;

        foreach (DocsNav::packages() as $package => $config) {
            foreach ($config['groups'] ?? [] as $group) {
                foreach ($group['pages'] ?? [] as $id) {
                    $page = "docs/packages/{$package}/{$id}.md";

                    $this->assertArrayHasKey(
                        $page,
                        $audited,
                        "{$package} nav heading \"{$group['label']}\" files {$page}, which docs/registry.json does not audit."
                    );

                    $this->assertContains($audited[$page], static::STATUSES, "{$page} has an out-of-vocabulary registry status.");

                    $resolved++;
                }
            }
        }

        $this->assertGreaterThan(0, $resolved, 'docs/nav.json resolved no page against docs/registry.json, so this join proves nothing.');
    }

    /**
     * Audited status per page path, straight from the proof audit.
     *
     * @return array<string, string>
     */
    protected function auditedStatuses(): array
    {
        $rows = json_decode(file_get_contents(base_path('docs/registry.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($rows, 'docs/registry.json is empty, so no nav label can be validated against it.');

        $statuses = [];

        foreach ($rows as $row) {
            $this->assertArrayHasKey('page', $row);
            $this->assertArrayHasKey('status', $row, "{$row['page']} registry row has no status.");
            $this->assertArrayNotHasKey($row['page'], $statuses, "{$row['page']} is audited twice.");

            $statuses[$row['page']] = $row['status'];
        }

        return $statuses;
    }
}
