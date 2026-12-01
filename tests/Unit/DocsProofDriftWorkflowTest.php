<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The drift job runs on the default branch with a token, on someone's schedule,
 * against repositories this one does not own. Three properties decide whether that
 * is safe to leave switched on, and none of them are visible from the test suite:
 * the job must not be reachable from a pull request, it must not be able to change
 * anything, and it must not have become the thing the PR gate waits on.
 *
 * So this reads the workflow file rather than exercising it. That is a weaker check
 * than running the job, and it is the right one: the failure being guarded against
 * is an edit that quietly adds a trigger or a write permission, which only shows up
 * later as a pull request going red for a reason its author cannot see.
 */
class DocsProofDriftWorkflowTest extends TestCase
{
    private const WORKFLOW = __DIR__.'/../../.github/workflows/docs-proof-drift.yml';

    public function test_the_drift_job_is_recorded_rather_than_absent(): void
    {
        $this->assertFileExists(
            self::WORKFLOW,
            'tests/fixtures/ancestry/README.md documents drift detection as this workflow\'s job. '
            .'If the file was renamed, update the README and this test together.'
        );
    }

    public function test_nothing_about_it_can_be_reached_from_a_pull_request(): void
    {
        $triggers = $this->triggers();

        foreach (['push', 'pull_request', 'pull_request_target', 'repository_dispatch', 'workflow_run'] as $forbidden) {
            $this->assertArrayNotHasKey(
                $forbidden,
                $triggers,
                'docs-proof-drift.yml triggered by "'.$forbidden.'" would put a live re-derivation of the '
                .'branch proofs in front of a pull request. The PR gate has to stay able to run with no '
                .'network and no token; this job is where the network lives.'
            );
        }

        $this->assertArrayHasKey('schedule', $triggers, 'A drift check nobody schedules enforces nothing.');
        $this->assertArrayHasKey('workflow_dispatch', $triggers, 'The job needs a manual run to investigate drift on demand.');
    }

    public function test_it_cannot_certify_its_own_findings(): void
    {
        $this->assertSame(
            ['contents' => 'read'],
            $this->permissions(),
            'The drift job must not be able to write. A job that re-records the fixtures it was asked to '
            .'verify can always make itself green, which is the failure this job exists to catch; and '
            .'GITHUB_TOKEN cannot trigger workflows for a pull request it opens anyway. It reports, and a '
            .'person sends the change.'
        );

        foreach ($this->runSteps() as $name => $body) {
            foreach (['git commit', 'git push', 'gh pr create', 'gh pr merge', 'gh workflow run'] as $forbidden) {
                $this->assertStringNotContainsString(
                    $forbidden,
                    $body,
                    'The step "'.$name.'" would let the drift job ('.$forbidden.') decide the outcome of '
                    .'the check it is reporting.'
                );
            }
        }
    }

    public function test_the_pr_gate_does_not_wait_on_anything_it_does_not_record(): void
    {
        // The reason the proofs are recorded at all is that the gate cannot depend
        // on the network. A live --check reaching ci.yml would undo that, and the
        // file is a collision hotspot, so the guard belongs somewhere stable.
        $ci = file_get_contents(__DIR__.'/../../.github/workflows/ci.yml');

        $this->assertNotFalse($ci, 'No ci.yml to guard.');
        $this->assertStringNotContainsString(
            'record-branch-ancestry',
            $ci,
            'ci.yml now invokes the recorder or its --check mode. That puts an authenticated network call '
            .'on the pull request gate, which is the flake the recorded fixtures were added to remove.'
        );
    }

    public function test_it_asks_the_real_question_rather_than_trusting_its_own_copy(): void
    {
        $steps = implode("\n", $this->runSteps());

        $this->assertStringContainsString(
            '--check',
            $steps,
            'The drift job must run the audit that re-derives ancestry from the live remote.'
        );

        // Without this line the job clones anonymously, because Actions does not put
        // secrets into a run step's environment unless the job maps them.
        $this->assertMatchesRegularExpression(
            '/GITHUB_TOKEN:\s*\$\{\{\s*secrets\.GITHUB_TOKEN\s*\}\}/',
            file_get_contents(self::WORKFLOW),
            'The token has to be mapped into the job environment or the job runs unauthenticated.'
        );

        $this->assertStringNotContainsString(
            'vendor/streams',
            $steps,
            'A vendor/streams clone reports a stale branch tip as current. Ancestry is asked of the remote.'
        );
    }

    public function test_it_leaves_a_readable_report_whatever_it_found(): void
    {
        $steps = $this->runSteps();
        $joined = implode("\n", $steps);

        $this->assertStringContainsString(
            'GITHUB_STEP_SUMMARY',
            $joined,
            'A red drift job has to say what drifted, in the run page, for whoever reads it.'
        );

        $report = $steps['Report what was verified'] ?? null;

        $this->assertNotNull(
            $report,
            'The job must have a step named "Report what was verified" so the run page says what was checked.'
        );

        // A green run is the one anyone reads months later, when the question is
        // "what did that job actually confirm on the day it went quiet?". A report
        // that only prints on failure leaves no evidence behind.
        $this->assertMatchesRegularExpression(
            '/if:\s*always\(\)/',
            $this->stepCondition('Report what was verified'),
            'The report step must run on success as well; a green scheduled run has to leave a record of what it verified.'
        );
    }

    /**
     * The whole YAML text of one named step, so a condition can be asserted on it
     * without a step in the middle of a `run:` block being mistaken for one.
     */
    private function stepCondition(string $name): string
    {
        $workflow = file_get_contents(self::WORKFLOW);

        $this->assertMatchesRegularExpression(
            '/- name: '.preg_quote($name, '/').'\b/',
            $workflow,
            'docs-proof-drift.yml has no step named "'.$name.'".'
        );

        // Slice from the step's own header to the next step, and read the mapping
        // lines that precede its `run:` block.
        preg_match(
            '/- name: '.preg_quote($name, '/').'\b(?P<body>.*?)(?=\n      - |\z)/s',
            $workflow,
            $match
        );

        $body = $match['body'] ?? '';
        $head = explode("\n        run:", $body)[0];

        return $head;
    }

    /**
     * The workflow has no `name:` on its `workflow_dispatch`, so YAML gives the
     * mapping a null value rather than an empty map — hence keys, not truthiness.
     *
     * @return array<string, mixed>
     */
    private function triggers(): array
    {
        $workflow = Yaml::parse(file_get_contents(self::WORKFLOW));
        $on = $workflow['on'] ?? null;

        $this->assertIsArray($on, 'docs-proof-drift.yml has no triggers to read.');

        return $on;
    }

    /**
     * @return array<string, string>
     */
    private function permissions(): array
    {
        $workflow = Yaml::parse(file_get_contents(self::WORKFLOW));

        $permissions = $workflow['permissions'] ?? null;
        $this->assertIsArray($permissions, 'docs-proof-drift.yml must state its permissions rather than inherit them.');

        return $permissions;
    }

    /**
     * Each job's `run:` bodies, keyed by step name.
     *
     * @return array<string, string>
     */
    private function runSteps(): array
    {
        $workflow = Yaml::parse(file_get_contents(self::WORKFLOW));
        $jobs = $workflow['jobs'] ?? null;
        $this->assertIsArray($jobs, 'docs-proof-drift.yml declares no jobs.');

        $steps = [];

        foreach ($jobs as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (isset($step['run'])) {
                    $steps[$step['name'] ?? 'unnamed'] = (string) $step['run'];
                }
            }
        }

        $this->assertNotEmpty($steps, 'docs-proof-drift.yml has no run steps.');

        return $steps;
    }
}
