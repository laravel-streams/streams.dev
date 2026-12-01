<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Governance guard for the JS half of the CI test gate.
 *
 * AGENTS.md tells every worker to keep `php artisan test` **and**
 * `npm run test:js` green. CI runs the first unconditionally and, since the
 * JS step landed, the second through `scripts/js-gate.sh`. That step is the
 * only thing standing between "the JS suite is green" and "the JS suite ran
 * nothing".
 *
 * WHY THE GUARD SITS IN PHP AND NOT IN JS
 *
 * A test inside `tests/js/` cannot guard its own runner: delete the JS step
 * from the workflow and that test is never executed, so it stays green by
 * never running. The PHP suite runs unconditionally, one step earlier in the
 * same job, so assertions made here survive every edit to the JS lane. That
 * asymmetry is the whole design.
 *
 * WHY NOTHING HERE MATCHES WORKFLOW *TEXT*
 *
 * An earlier revision of this file asserted `assertStringContainsString
 * ('scripts/js-gate.sh', $workflow)`. Measured: reverting the step to
 * `run: npm --silent run test:js` left every assertion green, because the step's
 * own explanatory comment still contained the string the check was looking for.
 * Prose cannot guard a command — the check was satisfied by text that has no
 * effect on what the runner executes. So the workflow is now **parsed** with
 * Symfony Yaml (a production dependency, via `streams/core`) and asserted on the
 * parsed step: the value under test is the string a runner would execute, and
 * comments are no longer in the comparison.
 *
 * WHY SOME ASSERTIONS RUN THE GATE INSTEAD OF READING IT
 *
 * The same tautology exists one level down. Reading `scripts/js-gate.sh` and
 * looking for its discovery glob, its floor and its `npm run test:js` line is
 * satisfied by a file whose first executed statement is `exit 0`: measured, an
 * `exit 0` inserted after `set -u`, and a stub that prints a green summary
 * without running anything, both left every text assertion green while CI went
 * green on a suite that never executed. So `the gate actually gates` is settled
 * behaviourally: the gate is run in a throwaway directory against a stubbed npm
 * whose output is supplied here, and it must refuse. What is asserted is a
 * decision the gate makes, not a sentence it contains.
 *
 * THE COMPARISON PAIRS
 *
 *   workflow (parsed)  vs  gate script  — the step must execute the guard, not
 *                                        the raw command whose exit code cannot
 *                                        report an empty suite.
 *   gate (behaving)    vs  its contract — zero discovery, a zero-pass summary
 *                                        and an unreadable summary must each
 *                                        exit non-zero.
 *   manifest  vs  gate script           — the glob `node` is given must be the
 *                                        glob the gate counts, or the floor is
 *                                        enforced over files the runner never
 *                                        saw.
 *   floor     vs  the suite             — above the declared tests the gate can
 *                                        never go green; at zero it is the
 *                                        vacuity bug wearing the guard's
 *                                        clothes.
 *
 * Adding tests never reddens this file. Removing them trips the floor check,
 * which is the point: a shrinking suite has to pass through a deliberate edit
 * to `scripts/js-gate.sh`, in the open, instead of turning the gate into a
 * vacuous pass on the way down.
 */
class CiJsGateTest extends TestCase
{
    private string $root;

    /** @var list<string> throwaway directories to remove in tearDown */
    private array $sandboxes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->sandboxes as $dir) {
            $this->removeSandbox($dir);
        }

        $this->sandboxes = [];
        parent::tearDown();
    }

    /**
     * Remove a throwaway directory. Depth-first and bounded to the directory
     * this test created: nothing here recurses into the repository, and the
     * sandbox holds only files written above.
     */
    private function removeSandbox(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    // ---------------------------------------------------------------------
    // The workflow, read as a workflow
    // ---------------------------------------------------------------------

    public function test_the_js_step_executes_the_gate_script(): void
    {
        $step = $this->jsWorkflowStep();

        $this->assertSame(
            'bash scripts/js-gate.sh',
            trim((string) ($step['run'] ?? '')),
            "The CI job's JS step no longer runs scripts/js-gate.sh by itself.\n\n"
            .'.github/workflows/ci.yml has '.count($this->workflowSteps())." steps; the one whose name\n"
            ."matches /JS/i runs:\n\n    ".str_replace("\n", "\n    ", trim((string) ($step['run'] ?? '')))."\n\n"
            .'A bare `npm run test:js` cannot fail on an empty suite: npm hands the script to sh,\n'
            ."sh expands tests/js/*.test.mjs, node receives the literal pattern when nothing\n"
            ."matches, and the step goes green on `tests 0`. Keep the step on the gate script, or\n"
            .'replace it with something that can still fail on all of: zero discovery, a zero pass\n'
            ."count, and an unreadable summary. (This compares the step's parsed `run`, so a\n"
            .'comment that merely mentions the gate no longer satisfies it.)'
        );
    }

    public function test_the_js_step_still_reports_when_the_php_suite_is_red(): void
    {
        $step = $this->jsWorkflowStep();

        $this->assertSame(
            'always()',
            $step['if'] ?? null,
            'The JS step lost `if: always()`. Without it a failing PHP run hides the JS verdict\n'
            .'behind the earlier failure, so the first red you see is not the whole story.'
        );
    }

    public function test_the_js_step_is_the_only_js_step(): void
    {
        $jsSteps = $this->jsWorkflowSteps();

        $this->assertCount(
            1,
            $jsSteps,
            'Expected exactly one JS-named step in .github/workflows/ci.yml, found '.count($jsSteps)
            ." (names: ".implode(', ', array_map(fn ($s) => $s['name'] ?? '(unnamed)', $jsSteps)).").\n"
            .'This guard reaches the step by name, so a renamed or duplicated JS step means it is\n'
            .'checking a step that may not be the one CI relies on. Update the selection here in\n'
            .'the same commit that renames it, and make sure the new step still fails on an empty\n'
            .'suite (see test_the_gate_fails_when_no_js_test_file_matches).'
        );
    }

    // ---------------------------------------------------------------------
    // The floor: read from the one place the workflow cannot reach
    // ---------------------------------------------------------------------

    public function test_the_pass_floor_cannot_be_moved_by_the_environment(): void
    {
        // Behaviour, not text. An earlier revision asserted the gate contained
        // no `${MIN_JS_PASSES` — and was reddened by this file's own header
        // comment, which quotes that syntax to explain why it is gone. Text
        // matching cuts both ways: it cannot tell a floor from a sentence about
        // a floor, so the floor is now probed by running the gate with a hostile
        // environment and checking that nothing happened.
        $refused = $this->runSandboxGate(
            files: $this->suiteFiles(),
            npmOutput: "ℹ tests 3\nℹ pass 0\nℹ fail 0\nℹ skipped 3\n",
            npmExit: 0,
            env: ['MIN_JS_PASSES' => '0'],
        );

        $this->assertNotSame(
            0,
            $refused['exit'],
            "MIN_JS_PASSES=0 in the environment switched the gate off.\n\n"
            ."With `MIN_JS_PASSES=\"\${MIN_JS_PASSES:-3}\"` in the gate, adding\n"
            ."    env:\n      MIN_JS_PASSES: \"0\"\n"
            ."to the JS step — at step, job or workflow level, all three work — made it report\n"
            ."    gate: tests=3 pass=0 fail=0 exit=0 floor=0\n"
            ."and exit 0 on a fully skipped suite, while every text assertion stayed green, because\n"
            ."a guard that reads the *default* out of a file is not reading the floor in force. The\n"
            ."floor has to be assigned unconditionally. Output was:\n\n".$refused['tail']
        );

        // The symmetric half: an inherited floor must not be able to *raise* the
        // bar either. A gate whose green state depends on whose environment it
        // inherited is not a gate.
        $inert = $this->runSandboxGate(
            files: $this->suiteFiles(),
            npmOutput: "ℹ tests 3\nℹ pass 3\nℹ fail 0\n",
            npmExit: 0,
            env: ['MIN_JS_PASSES' => '999'],
        );

        $this->assertSame(
            0,
            $inert['exit'],
            "MIN_JS_PASSES=999 in the environment turned a green suite red.\n\n"
            ."The floor is whatever scripts/js-gate.sh says it is, and nothing else gets a vote —\n"
            ."otherwise the same commit is green on one runner and red on another. Output was:\n\n"
            .$inert['tail']
        );
    }

    public function test_the_pass_floor_is_a_real_floor(): void
    {
        $this->assertGreaterThanOrEqual(
            1,
            $this->passFloor(),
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

    // ---------------------------------------------------------------------
    // The gate: does it still refuse? (behaviour, not text)
    // ---------------------------------------------------------------------

    public function test_the_gate_fails_when_no_js_test_file_matches(): void
    {
        $run = $this->runSandboxGate(files: [], npmOutput: "ℹ tests 0\nℹ pass 0\nℹ fail 0\n", npmExit: 0);

        $this->assertNotSame(
            0,
            $run['exit'],
            "The gate exited 0 with no test files in tests/js/.\n\n"
            ."That is the vacuous-green condition this whole gate exists to refuse: node was handed\n"
            ."the unexpanded glob, reported `tests 0`, and left CI free to go green on a suite that\n"
            ."never ran. Output was:\n\n".$run['tail']
        );
    }

    public function test_the_gate_fails_when_nothing_in_the_suite_passed(): void
    {
        $run = $this->runSandboxGate(
            files: $this->suiteFiles(),
            npmOutput: "ℹ tests 3\nℹ pass 0\nℹ fail 0\nℹ skipped 3\n",
            npmExit: 0,
        );

        $this->assertNotSame(
            0,
            $run['exit'],
            "The gate exited 0 on a suite that reported zero passes.\n\n"
            ."Rewriting every `test(` to `test.skip(` measures exactly this summary with exit 0.\n"
            ."Counting tests would call that green; the floor is on passes because skipping is not\n"
            ."testing. Output was:\n\n".$run['tail']
        );
    }

    public function test_the_gate_fails_closed_when_the_summary_cannot_be_read(): void
    {
        $run = $this->runSandboxGate(files: $this->suiteFiles(), npmOutput: "no summary here\n", npmExit: 0);

        $this->assertNotSame(
            0,
            $run['exit'],
            "The gate exited 0 on output with no tests/pass/fail summary.\n\n"
            .'If an unreadable summary counts as green, a node upgrade that moves the summary block\n'
            .'quietly turns the gate into a no-op. Failing closed is the contract in its header.'
        );
    }

    public function test_the_gate_passes_a_real_green_suite(): void
    {
        $run = $this->runSandboxGate(
            files: $this->suiteFiles(),
            npmOutput: "ℹ tests 3\nℹ pass 3\nℹ fail 0\n",
            npmExit: 0,
        );

        $this->assertSame(
            0,
            $run['exit'],
            "The gate refuses a suite it should accept:\n\n".$run['tail']."\n\n"
            .'A gate that is always red gets deleted, and the JS half of CI goes unguarded — which\n'
            .'is the failure this file is trying to prevent, not a safer version of it.'
        );
    }

    public function test_the_gate_fails_when_the_suite_command_fails(): void
    {
        $run = $this->runSandboxGate(
            files: $this->suiteFiles(),
            npmOutput: "ℹ tests 3\nℹ pass 2\nℹ fail 1\n",
            npmExit: 1,
        );

        $this->assertNotSame(
            0,
            $run['exit'],
            "The gate swallowed a failing suite (npm exit 1) and still reported green.\n\n".$run['tail']
        );
    }

    // ---------------------------------------------------------------------
    // Manifest vs gate: two artefacts that must not drift
    // ---------------------------------------------------------------------

    public function test_the_gate_counts_the_same_files_the_manifest_hands_to_node(): void
    {
        $manifest_glob = $this->manifestTestGlob();
        $gate_glob = $this->gateDiscoveryGlob();

        $this->assertSame(
            $manifest_glob,
            $gate_glob,
            "node is handed `{$manifest_glob}` but scripts/js-gate.sh counts `{$gate_glob}`.\n"
            .'The floor would then be enforced over files the runner never executed.'
        );
    }

    // ---------------------------------------------------------------------
    // Reading the artefacts
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> the single JS step, parsed from the workflow */
    private function jsWorkflowStep(): array
    {
        $jsSteps = $this->jsWorkflowSteps();

        $this->assertCount(
            1,
            $jsSteps,
            'Expected exactly one JS-named step in .github/workflows/ci.yml, found '
            .count($jsSteps).'. This guard identifies the step by name; rename it here in the same '
            .'commit that renames it in the workflow.'
        );

        return $jsSteps[0];
    }

    /** @return list<array<string, mixed>> every step whose name mentions JS */
    private function jsWorkflowSteps(): array
    {
        $matches = [];

        foreach ($this->workflowSteps() as $step) {
            if (preg_match('/\bJS\b/i', (string) ($step['name'] ?? ''))) {
                $matches[] = $step;
            }
        }

        return $matches;
    }

    /**
     * Every step of every job, as parsed. Parsed rather than matched as text:
     * a comment has no effect on a runner, so it must not be able to satisfy
     * an assertion either.
     *
     * @return list<array<string, mixed>>
     */
    private function workflowSteps(): array
    {
        $path = $this->root.'/.github/workflows/ci.yml';
        $this->assertFileExists($path, 'Missing .github/workflows/ci.yml, which the JS gate depends on.');

        $workflow = Yaml::parseFile($path);

        $this->assertIsArray($workflow, '.github/workflows/ci.yml did not parse to a mapping.');

        $steps = [];
        foreach (($workflow['jobs'] ?? []) as $jobName => $job) {
            $this->assertIsArray($job, "Job {$jobName} in ci.yml is not a mapping.");
            foreach (($job['steps'] ?? []) as $index => $step) {
                $this->assertIsArray($step, "Step {$index} of job {$jobName} in ci.yml is not a mapping.");
                $steps[] = $step;
            }
        }

        $this->assertNotEmpty($steps, '.github/workflows/ci.yml declares no steps at all.');

        return $steps;
    }

    private function manifestTestGlob(): string
    {
        $manifest = json_decode($this->read('package.json'), true, 512, JSON_THROW_ON_ERROR);
        $script = $manifest['scripts']['test:js'] ?? null;

        $this->assertIsString($script, 'package.json lost scripts.test:js, so the JS gate runs nothing.');
        $this->assertSame(
            1,
            preg_match('/(\S+\.test\.mjs)/', $script, $matches),
            "scripts.test:js does not name a *.test.mjs glob I can compare against: {$script}"
        );

        return $matches[1];
    }

    /**
     * The glob scripts/js-gate.sh expands for its discovery assertion. Parsed,
     * not hard-coded, so changing either side alone fails the comparison.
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
     * The floor the gate will actually apply. The pattern is the one the test
     * above proves is the only legal shape, so this cannot read a default that
     * the environment is about to override.
     */
    private function passFloor(): int
    {
        $this->assertSame(
            1,
            preg_match('/^MIN_JS_PASSES=([0-9]+)$/m', $this->read('scripts/js-gate.sh'), $matches),
            'scripts/js-gate.sh no longer declares MIN_JS_PASSES as a plain integer literal. '
            .'test_the_pass_floor_is_a_literal_the_workflow_cannot_override explains why that shape is required.'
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

    // ---------------------------------------------------------------------
    // Sandbox: run the gate against a stubbed npm
    // ---------------------------------------------------------------------

    /**
     * The candidate tree's JS suite, so the sandbox holds real files.
     *
     * Only the test files: `npm` is stubbed, so nothing imports `resources/js`
     * and copying it would imply the sandbox exercises the code under test.
     * What is under test here is the gate's decision, not the filter.
     *
     * @return array<string, string> path => contents
     */
    private function suiteFiles(): array
    {
        $files = [];

        foreach (glob($this->root.'/tests/js/*.test.mjs') ?: [] as $file) {
            $files['tests/js/'.basename($file)] = (string) file_get_contents($file);
        }

        return $files;
    }

    /**
     * Run scripts/js-gate.sh in a throwaway directory against a stub npm whose
     * output is chosen by the caller, and report what it decided.
     *
     * The stub is the point. A text assertion asks the gate what it would do;
     * this asks it to do it. Stubbing npm (and node, so the gate stays hermetic
     * and needs no toolchain in the PHP lane) means the summary the gate reads
     * is exactly the one under test — including the summaries only a mutation
     * can produce, which is what makes the zero-pass case reachable here.
     *
     * @param  array<string, string>  $files  files to place in the sandbox
     * @param  array<string, string>  $env  environment to run the gate under
     * @return array{exit: int, tail: string}
     */
    private function runSandboxGate(array $files, string $npmOutput, int $npmExit, array $env = []): array
    {
        $dir = sys_get_temp_dir().'/js-gate-guard-'.bin2hex(random_bytes(6));
        $this->sandboxes[] = $dir;

        $this->mkdir($dir.'/scripts');
        $this->mkdir($dir.'/bin');
        $this->mkdir($dir.'/tests/js');

        file_put_contents($dir.'/scripts/js-gate.sh', $this->read('scripts/js-gate.sh'));

        // A manifest with the real test:js line, so the gate's `npm run test:js`
        // resolves against the candidate package.json rather than nothing.
        $manifest = json_decode($this->read('package.json'), true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($dir.'/package.json', json_encode([
            'name' => 'js-gate-guard-sandbox',
            'private' => true,
            'scripts' => ['test:js' => $manifest['scripts']['test:js'] ?? 'node --test tests/js/*.test.mjs'],
        ], JSON_PRETTY_PRINT));

        foreach ($files as $path => $contents) {
            $this->mkdir(dirname($dir.'/'.$path));
            file_put_contents($dir.'/'.$path, $contents);
        }

        // npm/node stubs. stdout is what the gate captures through its `2>&1`,
        // and it is where npm reports node's summary, so the stub stays on stdout.
        $summary = escapeshellarg($npmOutput);
        file_put_contents($dir.'/bin/npm', <<<STUB
            #!/usr/bin/env bash
            printf '%s' {$summary}
            exit {$npmExit}

            STUB);
        file_put_contents($dir.'/bin/node', "#!/usr/bin/env bash\necho v0.0.0-guard-stub\n");
        chmod($dir.'/bin/npm', 0755);
        chmod($dir.'/bin/node', 0755);

        // Actions injects `env:` keys as real environment variables, so the
        // simulation does the same. The PATH prefix keeps the stubs first.
        $exports = '';
        foreach ($env as $name => $value) {
            $exports .= 'export '.escapeshellcmd((string) $name).'='.escapeshellarg((string) $value)."\n";
        }

        $command = sprintf(
            'cd %s && PATH=%s/bin:"$PATH" bash scripts/js-gate.sh 2>&1',
            escapeshellarg($dir),
            escapeshellarg($dir)
        );

        if ($exports !== '') {
            $command = $exports.$command;
        }

        $output = [];
        $exit = 0;
        exec($command, $output, $exit);

        $this->assertGreaterThanOrEqual(
            1,
            count($output),
            'The gate produced no output at all, so this sandbox proved nothing. '
            .'Check that scripts/js-gate.sh still runs under `bash scripts/js-gate.sh`.'
        );

        return ['exit' => $exit, 'tail' => implode("\n", array_slice($output, -12))];
    }

    private function mkdir(string $path): void
    {
        $this->assertTrue(
            is_dir($path) || mkdir($path, 0777, true) || is_dir($path),
            "Could not create sandbox directory {$path}."
        );
    }
}
