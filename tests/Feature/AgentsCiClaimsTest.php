<?php

namespace Tests\Feature;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Governance guard for what AGENTS.md claims about CI (t_795fca31).
 *
 * WHY. AGENTS.md is the file a coding agent reads to learn what this repo
 * enforces, and it twice asserted a guarantee the repo does not provide. First
 * `ci.yml` ran only `phpunit --filter=Playground` while the prose implied the
 * whole suite gated a branch (t_3b164976); then the sentence said "a failing
 * test blocks the branch" when `master` has no branch protection, no rulesets
 * and no required status checks at all. Both were repaired with prose, and
 * `grep -rln AGENTS.md tests/` returned zero files, so the repaired sentence was
 * guarded by nothing: a later commit can restore the same false claim and
 * `php artisan test` stays green. That is the same silence that let the nav
 * "Planned" label contradict docs/registry.json (t_e8ffd122).
 *
 * RULE. Two joins. Both derive their facts; neither snapshots the file.
 *
 *  1. ENFORCEMENT STRENGTH. A claim that a failing test blocks a branch or a
 *     merge needs an artifact *in this repository* that provides the block. A
 *     workflow cannot supply one — ci.yml declares what runs, never what a merge
 *     is permitted to do — so the guard looks for protection/settings files
 *     (ENFORCEMENT_SOURCES). None exist, so no unqualified blocking claim may
 *     appear. Naming a mechanism is not claiming it is in force: that is why
 *     "required status check" and "branch protection" are NOT veto phrases, and
 *     why a denial is read as a denial, so the file is free to keep stating the
 *     truth in the negative ("no required status checks", "will merge it if you
 *     ask").
 *
 *  2. SUITE GATING. For every suite the repo declares, the doc's claim must
 *     agree with the commands the workflow actually runs, read from the
 *     workflow's own `run:` values. Both directions are tested, so a sentence
 *     breaks in the same commit that would make it false — the live case is
 *     laravel-streams/streams.dev#71, which adds `npm run test:js` to the job
 *     while AGENTS.md still says that suite is not gated.
 *
 * OFFLINE BY DESIGN. Nothing here calls `gh api`. Whether GitHub *protection* is
 * switched on is repo settings, not repo content, and a green suite must not
 * depend on it or on the network (t_0fac07d5). If protection lands through
 * decision cards t_a30e83e7 / t_dc3533fe, record it as settings-as-code at one
 * of the ENFORCEMENT_SOURCES paths and join 1 follows the artifact. Deleting this
 * guard, or silencing the prose, is not the fix.
 *
 * WHAT STAYS OPEN. This reads claims, it does not parse English: a gating claim
 * phrased outside these vocabularies is not read, and a suite CI runs that the
 * doc never mentions is not reported either. The liveness tests below — parse
 * fidelity, vocabulary coverage, "the doc still makes a readable claim", and the
 * detector's own positive/negative controls — exist so that blindness fails
 * loudly instead of quietly going green.
 */
class AgentsCiClaimsTest extends TestCase
{
    /**
     * Repo paths that would declare merge enforcement. All are absent today, and
     * that absence is what makes an enforcement claim false. `.github/workflows/`
     * is deliberately not a candidate: a workflow can only ever say what runs.
     */
    protected const ENFORCEMENT_SOURCES = [
        '.github/settings.yml',
        '.github/settings.yaml',
        '.github/branch-protection.yml',
        '.github/branch_protection.yml',
        '.github/required-status-checks.yml',
        '.github/branch-protection.json',
    ];

    /** Keys inside such a file whose presence really does block a merge. */
    protected const ENFORCEMENT_KEYS = ['protection', 'branch_protection', 'required_status_checks', 'required_status_check'];

    /**
     * Phrases that assert a hard stop. Each one, plainly read, says something
     * prevents a merge. Deliberately absent: names of mechanisms ("required
     * status check", "branch protection", "ruleset"), because the file has to be
     * able to say those are missing, and a bare name asserts nothing.
     */
    protected const ENFORCEMENT_CLAIMS = [
        '/\bblock(?:s|es|ed|ing)?\s+(?:the\s+|that\s+|a\s+|an\s+|your\s+|our\s+|any\s+)?(?:branch|branches|merge|merging|merge\s+request|pull\s+request|pr\b|landing)\b/i' => 'blocks the branch / blocks the merge',
        '/\bblock(?:s|es|ed|ing)?\b[^.;:]{0,20}\bmerg(?:e|es|ed|ing)\b/i' => 'blocks a merge',
        '/\b(?:prevent|prevents|prevented|preventing)\b(?:\s+(?:you|us|them|anyone|a|the|it|this|that|red|failing))*\s+(?:from\s+)?merg(?:e|es|ed|ing)\b/i' => 'prevents merging',
        '/\b(?:cannot|can\s+not|can\'t|can’t)\s+(?:ever\s+)?(?:be\s+)?merg(?:e|ed)\b/i' => 'cannot be merged',
        '/\b(?:will|’ll|would|’d|shall)\s*not\s+(?:ever\s+)?(?:be\s+)?merg(?:e|ed)\b/i' => 'will not be merged',
        '/\bwon(?:’t|\'t)\s+(?:ever\s+)?(?:be\s+)?merg(?:e|ed)\b/i' => 'won\'t be merged',
        '/\b(?:merge|merging)\s+(?:is|are|stays|remains|gets|will\s+be|would\s+be)\s*block(?:s|ed|ing)?\b/i' => 'the merge is blocked',
        '/\bmust\s+(?:first\s+)?pass(?:es|ed)?\s+before\s+(?:it\s+|they\s+|you\s+|we\s+)?(?:can\s+)?merg/i' => 'must pass before merging',
        '/\brequired\s+to\s+(?:be\s+)?merg(?:e|ed)\b/i' => 'required to merge',
        '/\bgate(?:s|d|ing)?\s+(?:the\s+|any\s+|a\s+)?merge\b/i' => 'gates the merge',
        '/\benforc(?:e|es|ed|ing)\b[^.;:]{0,20}\b(?:the\s+|that\s+|php\s+|js\s+|whole\s+)*(?:test\s+suite|tests?|suite)\b/i' => 'enforces the test suite',
        '/\benforced\s+by\s+ci\b/i' => 'enforced by CI',
        '/\bci\s+(?:blocks?|block(?:s|ed|ing)?|enforces?|prevents?|stops?|guarantees?|makes\s+sure)\b/i' => 'CI blocks / CI enforces',
    ];

    /**
     * Sentences that MUST be flagged, written the way the last three rounds of
     * this repo actually phrased them. The detector is tested, not trusted:
     * without these, deleting a veto pattern would keep the suite green.
     */
    protected const ENFORCEMENT_TRUE_POSITIVES = [
        'CI (github/workflows/ci.yml, job "PHP test suite") runs the whole php artisan test suite, so a failing test blocks the branch.',
        'A red suite blocks the merge.',
        'You cannot merge without a green test suite.',
        'CI enforces the test suite.',
        'The PHP test suite is required to merge.',
        'A failing test prevents merging.',
        'A failing test prevents you from merging.',
        'The merge is blocked until the suite is green.',
        'The suite must pass before you can merge.',
        'The whole suite is enforced by CI.',
    ];

    /**
     * Sentences that must NOT be flagged: every one is either true of this repo
     * today or advice rather than a claim. If the guard reddens on these it has
     * become a churn magnet, which is the failure this card warns about.
     */
    protected const ENFORCEMENT_TRUE_NEGATIVES = [
        'CI runs the whole php artisan test suite on PHP 8.2 on every push to master and on every pull request, so a failing test reddens that branch\'s PHP test suite check.',
        'master has no branch protection, no rulesets, and no required status checks.',
        'The PHP check is a signal, not a wall: nothing on GitHub enforces it.',
        'so a branch whose run failed still reports MERGEABLE — GitHub will merge it if you ask.',
        'npm run test:js is not gated by CI yet — run it yourself until it is.',
        'Do not merge red, and do not assume a red master will be stopped or caught downstream.',
        'Keep php artisan test and npm run test:js green.',
        'It installs with composer install and deliberately not --prefer-dist.',
        'Re-check those three endpoints before calling the gate "enforced"; making it one is a repo-settings decision (required status checks), not something ci.yml can do from inside.',
    ];

    /**
     * The suites this repo has. `doc` is how AGENTS.md may name the suite, `ci`
     * is how a workflow step would invoke it. Adding a suite to the repo means
     * adding a row here; test_the_suite_vocabulary_sees_every_suite_the_repo_or_the_prose_declares
     * reddens when a new test script appears without one.
     */
    protected const SUITES = [
        'php suite' => [
            'doc' => ['php artisan test', 'vendor/bin/phpunit', 'phpunit', 'php test suite', 'php suite', 'php feature tests'],
            'ci' => ['php artisan test', 'vendor/bin/phpunit', 'phpunit', 'pest'],
        ],
        'js suite' => [
            'doc' => ['npm run test:js', 'npm test', 'node --test', 'js suite', 'javascript suite', 'js unit tests'],
            'ci' => ['npm run test:js', 'npm test', 'yarn test', 'pnpm test', 'node --test'],
        ],
    ];

    /** A gating verb has to sit this close to the suite name to be about it. */
    protected const CLAIM_WINDOW = 60;

    /** Verbs that state a suite is executed somewhere. */
    protected const GATING_VERB = '/\b(?:gate|gates|gated|gating|run|runs|ran|is run|are run|cover|covers|covered|check|checks|checked|execute|executes|executed|enforce|enforces|enforced)\b/i';

    /** Without one of these in the sentence, nothing is being claimed about CI. */
    protected const CI_REFERENT = '/\b(?:ci|ci\.yml|github|actions|workflow|workflows|pipeline)\b/i';

    /**
     * Negators, so the file can keep saying the true negative. Matches contractions
     * on their truncatable stem ("isn\'t" -> "isn", "doesn\'t" -> "doesn").
     */
    protected const NEGATOR = '/\b(?:not|no|never|nothing|neither|without|non|isn|aren|doesn|doesn’t|won|wouldn|cannot|can’t)\b/i';

    // ------------------------------------------------------------------
    // Join 1 — enforcement strength
    // ------------------------------------------------------------------

    public function test_agents_md_makes_no_enforcement_claim_the_repo_does_not_provide(): void
    {
        $artifacts = $this->repoEnforcementArtifacts();
        $claims = $this->enforcementClaims($this->docSentences());

        if ($artifacts === []) {
            $reported = array_map(
                fn (array $claim): string => sprintf('%s — "%s"', $claim['label'], $claim['sentence']),
                $claims
            );

            $this->assertSame(
                [],
                $reported,
                "AGENTS.md claims a failing test blocks a branch or a merge, and this repository provides nothing that blocks anything.\n".
                'Measured: no enforcement artifact exists among '.implode(', ', static::ENFORCEMENT_SOURCES).', and a workflow cannot '.
                "provide one — ci.yml declares what runs, not what a merge may do.\n".
                'Say what the check does do (it reddens the `PHP test suite` check) and that GitHub will still merge on request. If '.
                'decision cards t_a30e83e7 / t_dc3533fe have landed required status checks, commit the settings file at one of the '.
                'paths above so this test can see it — do not delete this guard.'
            );

            return;
        }

        // The other direction: with real enforcement in the repo, the doc may
        // claim it but must credit the artifact, or the claim is unverifiable.
        foreach ($artifacts as $artifact) {
            $this->assertNotEmpty(
                $claims,
                "{$artifact['path']} declares ".implode('/', $artifact['keys']).', so a failing test really does block a merge, '
                ."but AGENTS.md never says so. A reader would still trust the old 'signal, not a wall' wording."
            );
        }
    }

    public function test_the_enforcement_detector_flags_the_false_claim_and_ignores_the_true_ones(): void
    {
        foreach (static::ENFORCEMENT_TRUE_POSITIVES as $sentence) {
            $this->assertNotEmpty(
                $this->enforcementClaims([$sentence]),
                "The enforcement detector did not flag a sentence that claims a hard block: \"{$sentence}\""
            );
        }

        foreach (static::ENFORCEMENT_TRUE_NEGATIVES as $sentence) {
            $this->assertSame(
                [],
                $this->enforcementClaims([$sentence]),
                "The enforcement detector flagged a sentence that makes no such claim: \"{$sentence}\" — widening the veto list to ".
                'sentences that are true of this repo turns this guard into a churn magnet.'
            );
        }
    }

    // ------------------------------------------------------------------
    // Join 2 — suite gating, both directions
    // ------------------------------------------------------------------

    public function test_no_suite_is_claimed_ungated_that_the_workflow_runs(): void
    {
        $gated = $this->gatedSuites();
        $claims = $this->suiteClaims($this->docSentences());

        foreach ($claims as $suite => $claim) {
            if ($claim['ungated'] === [] || ! isset($gated[$suite])) {
                continue;
            }

            $this->fail(sprintf(
                "AGENTS.md says the %s is not gated by CI, but the workflow does run it.\n  claimed: \"%s\"\n  the step: [%s] %s\n    $ %s\n".
                "Delete the 'not gated' clause in the same commit that adds the step — AGENTS.md is what an agent reads to decide ".
                'whether it has to run the suite itself.',
                $suite,
                $claim['ungated'][0]['sentence'],
                $gated[$suite]['file'],
                $gated[$suite]['name'] ?? 'step without a name',
                $gated[$suite]['line']
            ));
        }

        $this->assertTrue(true);
    }

    public function test_no_suite_is_claimed_gated_that_the_workflow_does_not_run(): void
    {
        $gated = $this->gatedSuites();
        $claims = $this->suiteClaims($this->docSentences());

        foreach ($claims as $suite => $claim) {
            if ($claim['gated'] === [] || isset($gated[$suite])) {
                continue;
            }

            $this->fail(sprintf(
                "AGENTS.md says CI runs the %s, but no step in %s runs it.\n  claimed: \"%s\"\n".
                'Either add the step or correct the sentence; an agent that trusts this will skip a suite it still has to run.',
                $suite,
                '.github/workflows/',
                $claim['gated'][0]['sentence']
            ));
        }

        $this->assertTrue(true);
    }

    public function test_the_gating_claim_reader_reads_claims_and_ignores_prose(): void
    {
        $jsRun = [['file' => 'ci.yml', 'job' => 'php', 'name' => 'JS', 'line' => 'npm run test:js']];
        $phpRun = [['file' => 'ci.yml', 'job' => 'php', 'name' => 'PHP', 'line' => 'php artisan test --testdox']];

        // A negated claim is a claim: it has to be compared with the workflow.
        $ungated = $this->suiteClaims(['npm run test:js is not gated by CI yet — run it yourself until it is.']);
        $this->assertNotEmpty($ungated['js suite']['ungated'], 'the reader missed an explicit "not gated by CI" claim');
        $this->assertSame([], $ungated['js suite']['gated'], 'a negated claim was read as a claim that CI runs the suite');

        // ... and it disagrees with a workflow that does run the suite.
        $this->assertSame(['js suite'], $this->ungatedButActuallyGated($ungated, $jsRun));

        // Affirmations, and an affirmative the workflow does not back up.
        $gated = $this->suiteClaims(['CI runs the whole php artisan test suite on every pull request.']);
        $this->assertNotEmpty($gated['php suite']['gated'], 'the reader missed an affirmative "CI runs" claim');
        $this->assertSame(
            ['php suite'],
            $this->gatedButNotActuallyRun($gated, $jsRun),
            'a claim that CI runs the PHP suite has to disagree with a workflow that only runs the JS suite'
        );
        $this->assertSame([], $this->gatedButNotActuallyRun($gated, $phpRun), 'a true claim must not disagree with its own step');

        // Instructions and advice name suites without claiming anything about CI.
        foreach ([
            'Keep php artisan test and npm run test:js green.',
            'Then run npm run test:js yourself before you push.',
            'A failing test reddens that branch\'s PHP test suite check.',
        ] as $sentence) {
            $claims = $this->suiteClaims([$sentence]);

            $this->assertSame(
                [],
                $claims['php suite']['gated'] + $claims['php suite']['ungated'] + $claims['js suite']['gated'] + $claims['js suite']['ungated'],
                "a sentence that says nothing about CI produced a gating claim: \"{$sentence}\""
            );
        }
    }

    // ------------------------------------------------------------------
    // Liveness — so a green run means the guard actually looked
    // ------------------------------------------------------------------

    public function test_the_workflow_parse_sees_every_run_key_in_the_file(): void
    {
        $values = $this->workflowRunValues();
        $raw = $this->rawRunKeyCount();

        $this->assertGreaterThan(0, $raw, 'no `run:` key in .github/workflows/*.yml, so this guard has no CI facts to read.');
        $this->assertSame(
            $raw,
            count($values),
            'the YAML parser found a different number of `run:` steps than the file text contains. Trusting a partial parse would '
            .'silently blind the gating join, so compare the two before continuing.'
        );
        $this->assertNotEmpty($this->gatedSuites(), 'the workflow runs no recognised test command, so the gating join is blind — extend SUITES.');
    }

    public function test_the_suite_vocabulary_sees_every_suite_the_repo_or_the_prose_declares(): void
    {
        $package = json_decode((string) file_get_contents(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);

        foreach (($package['scripts'] ?? []) as $name => $command) {
            if (! str_starts_with((string) $name, 'test') && ! preg_match('/\b(?:node --test|phpunit|artisan test)\b/', (string) $command)) {
                continue;
            }

            $known = false;

            foreach (static::SUITES as $suite => $vocab) {
                foreach ($vocab['ci'] as $invocation) {
                    if (str_contains(strtolower($command), $invocation) || str_contains($invocation, strtolower((string) $name))) {
                        $known = true;
                    }
                }
            }

            $this->assertTrue(
                $known,
                "package.json declares script \"{$name}\" (\"{$command}\"), which no row in SUITES can see: a suite CI could start "
                .'gating would go unclaimed and this guard would stay green.'
            );
        }

        foreach (static::SUITES as $suite => $vocab) {
            $this->assertNotEmpty($vocab['doc'], "suite \"{$suite}\" has no doc names");
            $this->assertNotEmpty($vocab['ci'], "suite \"{$suite}\" has no ci invocations");
        }

        // The other direction of blindness: a suite named only in prose. Both gating
        // joins look for suites through SUITES, so a sentence about a suite this table
        // does not know would be skipped and the guard would stay green with the claim
        // unguarded. Scoped to sentences that use the word "suite" — prose about
        // enforcement strength ("nothing on GitHub enforces it") names no suite and is
        // judged by the enforcement join instead.
        foreach ($this->docSentences() as $sentence) {
            if (! preg_match(static::CI_REFERENT, $sentence)
                || ! preg_match('/\bsuites?\b/i', $sentence)
                || ! preg_match(static::GATING_VERB, $sentence)) {
                continue;
            }

            $lower = strtolower($sentence);
            $seen = [];

            foreach (static::SUITES as $suite => $vocab) {
                foreach ($vocab['doc'] as $term) {
                    if (str_contains($lower, $term)) {
                        $seen[] = $suite;

                        break;
                    }
                }
            }

            $this->assertNotEmpty(
                $seen,
                'AGENTS.md makes a gating claim about a suite no SUITES row can read: "'
                    .preg_replace('/\s+/', ' ', $sentence).'". Add its names to SUITES, or this claim is unguarded.'
            );
        }
    }

    public function test_agents_md_still_states_claims_this_guard_can_read(): void
    {
        $sentences = $this->docSentences();
        $claims = $this->suiteClaims($sentences);

        $readable = 0;

        foreach ($claims as $claim) {
            $readable += count($claim['gated']) + count($claim['ungated']);
        }

        $this->assertNotEmpty(
            $readable,
            'AGENTS.md makes no CI gating claim this guard can read. If the CI bullet was deleted or reworded past the vocabulary, '
            .'teach the guard the new wording — a guard that passes because it read nothing is worse than no guard.'
        );

        $this->assertGreaterThan(
            20,
            count($sentences),
            'AGENTS.md yielded almost no prose, so every claim in this file went unread (a stray code fence swallowing the file?).'
        );
    }

    // ------------------------------------------------------------------
    // Reading the repo
    // ------------------------------------------------------------------

    /**
     * AGENTS.md as prose: fenced blocks dropped (those are commands, not claims),
     * markdown emphasis and inline-code ticks removed so "is **not** gated" and
     * "`php artisan test`" read as the words they are.
     */
    protected function agentsProse(): string
    {
        $path = base_path('AGENTS.md');

        $this->assertFileExists($path, 'AGENTS.md is missing, so there are no CI claims left to check.');

        $prose = (string) file_get_contents($path);
        $prose = (string) preg_replace('/^[ \t]*```.*?^[ \t]*```/ms', '', $prose);

        return str_replace(['`', '*'], '', $prose);
    }

    /**
     * Prose split into sentences on end punctuation followed by a space, so
     * "ci.yml", "PHP 8.2" and "vendor/streams/core/.git" stay in one piece.
     *
     * @return list<string>
     */
    protected function docSentences(): array
    {
        $sentences = [];

        foreach (preg_split('/\R/', $this->agentsProse()) ?: [] as $line) {
            $line = trim((string) preg_replace('/^[\s>#*\-]+/', '', $line));

            if ($line === '') {
                continue;
            }

            foreach (preg_split('/(?<=[.!?:])\s+/', $line) ?: [] as $sentence) {
                if (trim($sentence) !== '') {
                    $sentences[] = trim($sentence);
                }
            }
        }

        return $sentences;
    }

    /**
     * Enforcement artifacts the repo actually carries.
     *
     * @return list<array{path: string, keys: list<string>}>
     */
    protected function repoEnforcementArtifacts(): array
    {
        $found = [];

        foreach (static::ENFORCEMENT_SOURCES as $relative) {
            $path = base_path($relative);

            if (! is_file($path)) {
                continue;
            }

            $keys = [];

            foreach (static::ENFORCEMENT_KEYS as $key) {
                $haystack = strtolower((string) file_get_contents($path));

                if (str_contains($haystack, $key)) {
                    $keys[] = $key;
                }
            }

            $found[] = ['path' => $relative, 'keys' => $keys === [] ? ['declared, but no protection key'] : $keys];
        }

        return $found;
    }

    /**
     * Sentences asserting a hard block. A negation inside the clause in front of
     * the phrase cancels it, because "does not block the branch" is the honest
     * sentence and the guard must not push the doc away from the truth.
     *
     * @param  list<string>  $sentences
     * @return list<array{label: string, phrase: string, sentence: string}>
     */
    protected function enforcementClaims(array $sentences): array
    {
        $claims = [];

        foreach ($sentences as $sentence) {
            foreach (static::ENFORCEMENT_CLAIMS as $pattern => $label) {
                if (! preg_match_all($pattern, $sentence, $matches, PREG_OFFSET_CAPTURE)) {
                    continue;
                }

                foreach ($matches[0] as $match) {
                    if ($this->negatedInClause($sentence, (int) $match[1])) {
                        continue;
                    }

                    $claims[] = ['label' => $label, 'phrase' => $match[0], 'sentence' => $sentence];
                }
            }
        }

        return $claims;
    }

    /**
     * Is there a negator between the start of the clause and $at? A clause ends
     * at . ! ? : ; , or an em dash — a period only when a space follows, so a
     * file name cannot cut a clause in half.
     */
    protected function negatedInClause(string $sentence, int $at): bool
    {
        $start = $this->clauseStart($sentence, $at);
        $clause = substr($sentence, $start, $at - $start);

        return (bool) preg_match(static::NEGATOR, $clause);
    }

    protected function clauseStart(string $sentence, int $at): int
    {
        for ($i = max(0, min($at, strlen($sentence)) - 1); $i >= 0; $i--) {
            $char = $sentence[$i];

            if ($char === ',' || $char === ';' || $char === ':' || $char === '!' || $char === '?' || $char === '—') {
                return $i + 1;
            }

            if ($char === '.' && ($sentence[$i + 1] ?? '') === ' ') {
                return $i + 2;
            }
        }

        return 0;
    }

    /**
     * Every `run:` step value in every workflow, block scalars included.
     *
     * @return list<array{file: string, job: string, name: ?string, run: string}>
     */
    protected function workflowRunValues(): array
    {
        $steps = [];

        foreach ($this->workflowFiles() as $file) {
            $parsed = Yaml::parseFile($file);

            $this->assertIsArray($parsed, "{$file} did not parse as a workflow mapping.");

            foreach (($parsed['jobs'] ?? []) as $jobId => $job) {
                $this->assertIsArray($job, "job \"{$jobId}\" in ".basename($file).' is not a mapping.');

                foreach (($job['steps'] ?? []) as $index => $step) {
                    if (! is_array($step) || ! isset($step['run']) || ! is_string($step['run'])) {
                        continue;
                    }

                    $steps[] = [
                        'file' => basename($file),
                        'job' => (string) $jobId,
                        'name' => isset($step['name']) ? (string) $step['name'] : null,
                        'run' => $step['run'],
                    ];
                }
            }
        }

        return $steps;
    }

    /**
     * Shell command lines CI would execute, lower-cased, comments and blanks
     * dropped. Split on newlines so a block scalar contributes every command.
     *
     * @return list<array{file: string, job: string, name: ?string, line: string}>
     */
    protected function workflowCommandLines(): array
    {
        $lines = [];

        foreach ($this->workflowRunValues() as $step) {
            foreach (preg_split('/\R/', $step['run']) ?: [] as $line) {
                $line = trim($line);

                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }

                $lines[] = ['file' => $step['file'], 'job' => $step['job'], 'name' => $step['name'], 'line' => strtolower($line)];
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    protected function workflowFiles(): array
    {
        $files = array_merge(
            glob(base_path('.github/workflows/*.yml')) ?: [],
            glob(base_path('.github/workflows/*.yaml')) ?: []
        );

        sort($files);

        return $files;
    }

    /** `run:` keys in the raw text, comment lines excluded, for the fidelity check. */
    protected function rawRunKeyCount(): int
    {
        $count = 0;

        foreach ($this->workflowFiles() as $file) {
            $raw = (string) preg_replace('/^[ \t]*#.*$/m', '', (string) file_get_contents($file));

            preg_match_all('/^[ \t]*(?:-[ \t]+)?run:/m', $raw, $matches);

            $count += count($matches[0]);
        }

        return $count;
    }

    /**
     * Which suites the workflow really runs, keyed by suite name.
     *
     * @return array<string, array{file: string, job: string, name: ?string, line: string}>
     */
    protected function gatedSuites(): array
    {
        $gated = [];

        foreach ($this->workflowCommandLines() as $command) {
            foreach (static::SUITES as $suite => $vocab) {
                if (isset($gated[$suite])) {
                    continue;
                }

                foreach ($vocab['ci'] as $invocation) {
                    if (str_contains($command['line'], $invocation)) {
                        $gated[$suite] = $command;

                        break;
                    }
                }
            }
        }

        return $gated;
    }

    /**
     * What AGENTS.md claims per suite, from sentences that mention CI at all.
     * A verb is about the suite when it sits within CLAIM_WINDOW of it, and the
     * claim is negative when a negator sits in the clause spanning verb+token.
     *
     * @param  list<string>  $sentences
     * @return array<string, array{gated: list<array{sentence: string, verb: string}>, ungated: list<array{sentence: string, verb: string}>}>
     */
    protected function suiteClaims(array $sentences): array
    {
        $claims = [];

        foreach (static::SUITES as $suite => $vocab) {
            $claims[$suite] = ['gated' => [], 'ungated' => []];
        }

        foreach ($sentences as $sentence) {
            if (! preg_match(static::CI_REFERENT, $sentence)) {
                continue;
            }

            foreach (static::SUITES as $suite => $vocab) {
                foreach ($this->tokenSpans($sentence, $vocab['doc']) as [$token, $start, $end]) {
                    foreach ($this->spans($sentence, static::GATING_VERB) as [$verb, $verbStart, $verbEnd]) {
                        if ($verbStart < $end && $verbEnd > $start) {
                            continue; // the verb is a word inside the suite name itself
                        }

                        $gap = $verbStart >= $end
                            ? substr($sentence, $end, $verbStart - $end)
                            : substr($sentence, $verbEnd, $start - $verbEnd);

                        if (strlen(trim($gap)) > static::CLAIM_WINDOW) {
                            continue;
                        }

                        $scope = substr(
                            $sentence,
                            $this->clauseStart($sentence, min($start, $verbStart)),
                            max($end, $verbEnd) - $this->clauseStart($sentence, min($start, $verbStart))
                        );

                        $claim = ['sentence' => $sentence, 'verb' => $verb, 'suite' => $token];

                        $claims[$suite][preg_match(static::NEGATOR, $scope) ? 'ungated' : 'gated'][] = $claim;
                    }
                }
            }
        }

        return $claims;
    }

    /**
     * @param  list<string>  $tokens
     * @return list<array{0: string, 1: int, 2: int}>
     */
    protected function tokenSpans(string $sentence, array $tokens): array
    {
        $spans = [];

        foreach ($tokens as $token) {
            $offset = 0;

            while (($found = stripos($sentence, $token, $offset)) !== false) {
                $spans[] = [$token, $found, $found + strlen($token)];
                $offset = $found + 1;
            }
        }

        return $spans;
    }

    /**
     * @return list<array{0: string, 1: int, 2: int}>
     */
    protected function spans(string $subject, string $pattern): array
    {
        if (! preg_match_all($pattern, $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }

        $spans = [];

        foreach ($matches as $match) {
            $spans[] = [$match[0][0], $match[0][1], $match[0][1] + strlen($match[0][0])];
        }

        return $spans;
    }

    // ------------------------------------------------------------------
    // Disagreements, factored out so the reader has its own control test
    // ------------------------------------------------------------------

    /**
     * @param  array<string, array{gated: array, ungated: array}>  $claims
     * @param  list<array{file: string, job: string, name: ?string, line: string}>  $commands
     * @return list<string>
     */
    protected function ungatedButActuallyGated(array $claims, array $commands): array
    {
        $disagreements = [];

        foreach ($claims as $suite => $claim) {
            if ($claim['ungated'] === []) {
                continue;
            }

            foreach ($commands as $command) {
                foreach (static::SUITES[$suite]['ci'] as $invocation) {
                    if (str_contains($command['line'], $invocation)) {
                        $disagreements[] = $suite;

                        continue 3;
                    }
                }
            }
        }

        return $disagreements;
    }

    /**
     * @param  array<string, array{gated: array, ungated: array}>  $claims
     * @param  list<array{file: string, job: string, name: ?string, line: string}>  $commands
     * @return list<string>
     */
    protected function gatedButNotActuallyRun(array $claims, array $commands): array
    {
        $disagreements = [];

        foreach ($claims as $suite => $claim) {
            if ($claim['gated'] === []) {
                continue;
            }

            $run = false;

            foreach ($commands as $command) {
                foreach (static::SUITES[$suite]['ci'] as $invocation) {
                    if (str_contains($command['line'], $invocation)) {
                        $run = true;
                    }
                }
            }

            if (! $run) {
                $disagreements[] = $suite;
            }
        }

        return $disagreements;
    }
}
