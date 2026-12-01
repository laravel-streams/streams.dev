<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Governance guard for the JS half of the CI test gate.
 *
 * AGENTS.md tells every worker to keep `php artisan test` **and**
 * `npm run test:js` green. CI runs the first unconditionally and, since the
 * JS step landed, the second through `scripts/js-gate.sh`. That step is the
 * only thing standing between "the JS suite is green" and "the JS suite ran
 * nothing", and it lives in a file whose whole purpose is to *run* things —
 * so nothing in the repository could notice if the step were edited back into
 * a bare `npm run test:js`, if its floor were quietly set to 0, or if
 * `package.json` started pointing at a directory the gate does not count.
 *
 * WHY THE GUARD SITS IN PHP AND NOT IN JS
 *
 * A test inside `tests/js/` cannot guard its own runner: delete the JS step
 * from the workflow and that test is never executed, so it stays green by
 * never running. The PHP suite runs unconditionally, one step earlier in the
 * same job, so assertions made here survive every edit to the JS lane. That
 * asymmetry is the whole design.
 *
 * WHY THESE ASSERTIONS AND NOT "does package.json mention node --test"
 *
 * Reading the manifest and asserting the manifest is a tautology: the answer
 * is in the input, so the check cannot disagree with anything and proves
 * nothing (the same trap the reviewer caught in the manual verification
 * script for the gate). Each assertion below compares **two independent
 * artefacts** and can therefore fail while both files still parse:
 *
 *   workflow  vs  gate script   — the job must invoke the guard, not the raw
 *                                 command whose exit code cannot report an
 *                                 empty suite (node was handed an unexpanded
 *                                 glob and printed `tests 0`, exit 0).
 *   manifest  vs  gate script   — the glob `node` is given must be the glob
 *                                 the gate counts. If they diverge, the floor
 *                                 is enforced over files the runner never saw.
 *   floor     vs  the suite     — a floor above the declared tests is a
 *                                 permanently red gate someone will delete
 *                                 rather than fix; a floor of zero is the
 *                                 vacuity bug wearing the guard's clothes.
 *
 * Adding tests never reddens this file. Removing them trips the floor check,
 * which is the point: a shrinking suite has to pass through a deliberate edit
 * to `scripts/js-gate.sh`, in the open, instead of turning the gate into a
 * vacuous pass on the way down.
 */
class CiJsGateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
    }

    public function test_the_js_step_runs_the_gate_script_rather_than_the_raw_command(): void
    {
        $workflow = $this->read('.github/workflows/ci.yml');

        $this->assertFileExists($this->root.'/scripts/js-gate.sh');
        $this->assertStringContainsString(
            'scripts/js-gate.sh',
            $workflow,
            "The CI job no longer runs scripts/js-gate.sh for the JS half.\n"
            ."A bare `npm run test:js` cannot fail on an empty suite: sh expands\n"
            ."tests/js/*.test.mjs, node receives the literal pattern when nothing\n"
            ."matches, and the step goes green on `tests 0`. Keep the step on the\n"
            ."gate script, or replace it with something that can still fail."
        );

        $this->assertStringNotContainsString(
            'run: npm run test:js',
            $workflow,
            'A bare `run: npm run test:js` step is the vacuous-green gate this guard exists to stop.'
        );
    }

    public function test_the_gate_counts_the_same_files_the_manifest_hands_to_node(): void
    {
        $manifest = json_decode($this->read('package.json'), true, 512, JSON_THROW_ON_ERROR);
        $script = $manifest['scripts']['test:js'] ?? null;

        $this->assertIsString($script, 'package.json lost scripts.test:js, so the JS gate runs nothing.');
        $this->assertSame(
            1,
            preg_match('/(\S+\.test\.mjs)/', $script, $matches),
            "scripts.test:js does not name a *.test.mjs glob I can compare against: {$script}"
        );
        $manifest_glob = $matches[1];

        $gate_glob = $this->gateDiscoveryGlob();

        $this->assertSame(
            $manifest_glob,
            $gate_glob,
            "node is handed `{$manifest_glob}` but scripts/js-gate.sh counts `{$gate_glob}`.\n"
            .'The floor would then be enforced over files the runner never executed.'
        );
    }

    public function test_the_pass_floor_is_a_real_floor(): void
    {
        $floor = $this->passFloor();

        $this->assertGreaterThanOrEqual(
            1,
            $floor,
            'MIN_JS_PASSES in scripts/js-gate.sh is zero or unreadable, which makes the '
            .'zero-test guard it stands for vacuous.'
        );
    }

    public function test_the_pass_floor_does_not_claim_tests_that_are_not_declared(): void
    {
        $floor = $this->passFloor();
        $declared = $this->declaredJsTests();

        $this->assertGreaterThan(
            0,
            $declared,
            'tests/js/*.test.mjs declares no tests, so the JS gate is guarding an empty suite. '
            .'A gutted .test.mjs still reports one passing test, which is why a floor alone is not enough.'
        );

        $this->assertLessThanOrEqual(
            $declared,
            $floor,
            "scripts/js-gate.sh requires {$floor} passing tests but tests/js declares only {$declared}.\n"
            .'The gate can never go green. Lower MIN_JS_PASSES in the same commit that removed a test.'
        );
    }

    /**
     * The glob scripts/js-gate.sh expands for its discovery assertion. Parsed,
     * not hard-coded, so changing either side alone fails the comparison above.
     */
    private function gateDiscoveryGlob(): string
    {
        $this->assertSame(
            1,
            preg_match('/test_files=\((\S+\.test\.mjs)\)/', $this->read('scripts/js-gate.sh'), $matches),
            'scripts/js-gate.sh no longer discovers files in the shape this guard parses.'
        );

        return $matches[1];
    }

    /**
     * MIN_JS_PASSES as the gate reads it when the environment does not override it.
     */
    private function passFloor(): int
    {
        $this->assertSame(
            1,
            preg_match('/MIN_JS_PASSES:-([0-9]+)\}/', $this->read('scripts/js-gate.sh'), $matches),
            'scripts/js-gate.sh no longer declares a MIN_JS_PASSES default this guard can read.'
        );

        return (int) $matches[1];
    }

    /**
     * Tests the JS suite declares, counted from source.
     *
     * Counts `test(` / `it(` and their `.only`/`.skip`/`.todo` modifiers: a
     * skipped test is still a declared test (the pass floor, not this number,
     * is what refuses to call skipping testing), and `it(` is counted so a
     * future describe/it rewrite is read as declarations rather than as a
     * deletion.
     */
    private function declaredJsTests(): int
    {
        $declared = 0;

        foreach (glob($this->root.'/tests/js/*.test.mjs') ?: [] as $file) {
            preg_match_all(
                '/^\s*(?:test|it)(?:\.(?:only|skip|todo))?\s*\(/m',
                (string) file_get_contents($file),
                $matches
            );
            $declared += count($matches[0]);
        }

        return $declared;
    }

    private function read(string $relative): string
    {
        $path = $this->root.'/'.$relative;
        $this->assertFileExists($path, "Missing {$relative}, which the JS gate depends on.");

        return (string) file_get_contents($path);
    }
}
