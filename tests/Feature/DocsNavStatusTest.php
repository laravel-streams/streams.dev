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
 * The rule, stated once: the statuses a heading names must be exactly the
 * statuses the pages it files are audited as, and a status the heading rules
 * out may appear on none of them. A heading that names no status ("Start",
 * "Extend", "Tools") stays out of the argument — the audit decides status and
 * a heading is free to claim nothing, which is the repair this board chose
 * (t_8456e65e: drop the "Planned" groups, re-file the pages).
 *
 * CLAIMING. A heading claims a status on a whole word, not on the whole label.
 * The drift this guard exists to stop does not arrive wearing the bare enum
 * word: renaming the two "Planned" groups to "Planned features" and "Planned
 * tools" leaves the reader-facing contradiction untouched while a label
 * equality check stays green. Whole-word rather than substring so real docs
 * vocabulary is not drafted into the argument — "Partials" is Blade
 * vocabulary and claims nothing — and bare "Plan" or "Implementation" names an
 * activity rather than a readiness state, so it is left alone. "Partially
 * implemented" states the `partial` status and is read as that one claim. The
 * cost is deliberate and stated here rather than discovered later: any heading
 * that does use a status word is held to the audit for every page under it.
 *
 * DENYING. "Not implemented" and "Unplanned" name a status in order to rule it
 * out, so a negation is read as a denial instead of as the bare word. Read the
 * other way, a heading denying `implemented` over pages the audit calls
 * implemented would agree with itself and go green while telling the reader
 * the opposite of the proof — the same defect in the other direction.
 *
 * BROADENING. A heading naming several statuses is held to the same equality:
 * every status it names has to be realised by a filed page, and every filed
 * page has to carry a named status. That is what stops a per-page check being
 * diluted by adding a second word to the heading — "Partial / Implemented"
 * over an all-implemented group is red, not a wider pass.
 */
class DocsNavStatusTest extends TestCase
{
    /**
     * Same enum as DocsContentTest::STATUSES and the assertContains in
     * DocsRegistryTest::test_audited_rows_match_frontmatter_and_have_proof.
     * Change it in all three places together.
     */
    protected const STATUSES = ['implemented', 'partial', 'planned'];

    /**
     * The status vocabulary a heading may use, with the inflections that carry
     * the same readiness claim. Deliberately narrow: a bare "plan" or an
     * "implementation" guide describes work, not whether the feature exists.
     */
    protected const STATUS_WORDS = 'planned|planning|partial|implemented|implementing';

    /**
     * How each vocabulary word maps onto the registry enum.
     */
    protected const STATUS_WORDS_TO_ENUM = [
        'planned' => 'planned',
        'planning' => 'planned',
        'partial' => 'partial',
        'implemented' => 'implemented',
        'implementing' => 'implemented',
    ];

    public function test_nav_group_labels_that_name_a_status_agree_with_the_registry(): void
    {
        $audited = $this->auditedStatuses();
        $groups = 0;

        foreach (DocsNav::packages() as $package => $config) {
            foreach ($config['groups'] ?? [] as $group) {
                $groups++;
                $this->assertArrayHasKey('label', $group, "{$package} has a nav group without a label.");

                $label = (string) $group['label'];
                $claim = $this->claimedStatuses($label);

                if ($claim['claimed'] === [] && $claim['denied'] === []) {
                    continue; // A heading that makes no status claim cannot contradict the audit.
                }

                $pages = $group['pages'] ?? [];
                $this->assertNotEmpty($pages, "{$package} group \"{$label}\" files no pages.");

                $realised = [];

                foreach ($pages as $id) {
                    $page = "docs/packages/{$package}/{$id}.md";

                    $this->assertArrayHasKey(
                        $page,
                        $audited,
                        "{$page} is filed under the \"{$label}\" heading but has no docs/registry.json row. ".
                        'The proof audit is the truth-maker for status, so the page has to be registered.'
                    );

                    $status = $audited[$page];
                    $realised[$status] = ($realised[$status] ?? 0) + 1;

                    foreach ($claim['denied'] as $denied) {
                        $this->assertNotSame(
                            $denied,
                            $status,
                            "{$page} is filed under the nav heading \"{$label}\", which rules out \"{$denied}\", while ".
                            "docs/registry.json audits it as \"{$status}\". Either rename the heading or re-audit the ".
                            'page; the sidebar may not deny a status the proof audit does record.'
                        );
                    }

                    if ($claim['claimed'] === []) {
                        continue; // A pure denial claims nothing, so only the check above applies.
                    }

                    $this->assertContains(
                        $status,
                        $claim['claimed'],
                        "{$page} is filed under the nav heading \"{$label}\" while docs/registry.json audits it as ".
                        "\"{$status}\". Either rename the heading or re-audit the page; the sidebar may not claim a ".
                        'status the proof audit does not record.'
                    );
                }

                foreach ($claim['claimed'] as $status) {
                    $this->assertArrayHasKey(
                        $status,
                        $realised,
                        "The nav heading \"{$label}\" names the status \"{$status}\", but no page it files is audited ".
                        "\"{$status}\" — the audit records ".implode(' and ', array_keys($realised)).'. Either widen the '.
                        'heading to the statuses actually filed or move the pages; a heading may not advertise a '.
                        'readiness state nothing under it has.'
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
     * Which statuses a nav heading claims, and which it rules out.
     *
     * @return array{claimed: list<string>, denied: list<string>}
     */
    protected function claimedStatuses(string $label): array
    {
        // "Partially implemented" states the partial status. Read it as that
        // claim, not as an `implemented` claim wearing a hedge.
        $label = str_ireplace('partially implemented', 'partial', $label);

        // Group 1/2: a negation in front of the status word, spaced ("not yet
        // planned"), hyphened ("non-planned") or prefixed ("unplanned"). Group
        // 3: the status word itself, as a whole word — `\b` is what keeps
        // "Partials" and "Implementation" out of the argument. The `\b` after
        // the negation word is what stops "not" inside "nothing" matching.
        $pattern = '/\b(?:(nothing|never|without|not|no)\b[\s-]+(?:yet\s+)?|(un|non)[-_]?)?('.static::STATUS_WORDS.')\b/i';

        preg_match_all($pattern, $label, $matches, PREG_SET_ORDER);

        $claimed = $denied = [];

        foreach ($matches as $match) {
            $status = static::STATUS_WORDS_TO_ENUM[strtolower($match[3])];

            if (($match[1] ?? '') !== '' || ($match[2] ?? '') !== '') {
                $denied[$status] = true;
            } else {
                $claimed[$status] = true;
            }
        }

        return [
            'claimed' => array_keys($claimed),
            'denied' => array_keys($denied),
        ];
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
