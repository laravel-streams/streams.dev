<?php

namespace Tests\Feature;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;
use Throwable;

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
 *     is permitted to do — so the guard looks for a protection/settings file
 *     (ENFORCEMENT_SOURCES) whose CONTENT requires a status check. Presence is
 *     not content: a labels-only settings.yml, a `protection: false`, or the word
 *     "protection" inside a comment declares nothing, and crediting it would
 *     demand a hard-enforcement sentence the repo still does not provide — the
 *     guard would manufacture the very false guarantee it exists to prevent. Only
 *     a required status check can make a failing test block a merge, so only that
 *     is credited. None exists today, so no unqualified blocking claim may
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

    /** Keys inside such a file that could carry enforcement; see ::enforcementDeclarations(). */
    protected const ENFORCEMENT_KEYS = ['protection', 'branch_protection', 'required_status_checks', 'required_status_check'];

    /**
     * Where a protection block lists the checks a merge has to wait for. This is
     * the narrowest thing that can make "a failing test blocks the merge" true:
     * protection that requires a review, a signed commit, up-to-date branches or a
     * linear history still lets a red test through, so it is not credited — see
     * ENFORCEMENT_AMBIGUOUS.
     */
    protected const STATUS_CHECK_LIST_KEYS = ['contexts', 'checks'];

    /**
     * Documents that declare NO enforcement. Each one was seeded as a real
     * `.github/settings.yml` in round 1 and made the guard demand a hard-
     * enforcement sentence from AGENTS.md — on a repo with `protected: false`,
     * `rulesets: []` and no required status checks, which is how a guard meant to
     * stop a false guarantee ends up writing one. If any of these is credited as
     * an artifact, that defect is back.
     *
     * @var array<string, string> label => file contents
     */
    protected const ENFORCEMENT_NON_DECLARATIONS = [
        'a labels-only settings file' => <<<'YAML'
            repository:
              name: streams.dev
              description: The website and canonical documentation.

            labels:
              - name: bug
                color: d73a4a
              - name: docs
                color: 0075ca
            YAML,
        'protection switched off' => <<<'YAML'
            repository:
              name: streams.dev

            protection: false

            required_status_checks: []

            enforce_admins: false
            YAML,
        'the word protection only inside a comment' => <<<'YAML'
            repository:
              name: streams.dev

            # protection is deliberately not configured here; see t_a30e83e7

            labels:
              - name: bug
                color: d73a4a
            YAML,
        'required_status_checks that lists no context' => <<<'YAML'
            main:
              protection:
                required_status_checks:
                  strict: true
                  contexts: []
            YAML,
        'protection requiring a review, not a check' => <<<'YAML'
            main:
              protection:
                enforce_admins: true
                required_pull_request_reviews:
                  required_approving_review_count: 1
                required_linear_history: true
            YAML,
        'protection described in a sentence' => <<<'YAML'
            repository:
              protection: see the repository settings on GitHub
            YAML,
        'an empty file' => '',
        'a list, not a mapping' => <<<'YAML'
            - streams/core
            - streams/ui
            YAML,
    ];

    /**
     * Documents that DO declare enforcement: every one of them lists a status
     * check a merge must wait for. If the reader stops crediting these, join 1 can
     * never see protection land and the enforcement join goes quietly blind.
     *
     * @var array<string, array{yaml: string, json?: bool, contexts: list<string>}>
     */
    protected const ENFORCEMENT_DECLARATIONS = [
        'probot-style nested protection' => [
            'yaml' => <<<'YAML'
                repository:
                  name: streams.dev

                branches:
                  master:
                    protection:
                      required_status_checks:
                        strict: true
                        contexts:
                          - PHP test suite
                      enforce_admins: false
                YAML,
            'contexts' => ['PHP test suite'],
        ],
        'branch-protection action shape' => [
            'yaml' => <<<'YAML'
                master:
                  protection:
                    required_status_checks:
                      contexts:
                        - PHP test suite
                        - JS suite
                YAML,
            'contexts' => ['PHP test suite', 'JS suite'],
        ],
        'a flat required_status_checks list' => [
            'yaml' => <<<'YAML'
                required_status_checks:
                  - PHP test suite
                YAML,
            'contexts' => ['PHP test suite'],
        ],
        'contexts keyed by check name' => [
            'yaml' => <<<'YAML'
                protection:
                  required_status_checks:
                    contexts:
                      PHP test suite: true
                YAML,
            'contexts' => ['PHP test suite'],
        ],
        'the singular key, in JSON' => [
            'json' => true,
            'yaml' => '{"master":{"required_status_check":{"contexts":["PHP test suite"]}}}',
            'contexts' => ['PHP test suite'],
        ],
    ];

    /**
     * Documents that switch protection on WITHOUT naming a check a merge must wait
     * for. These are not credited, and that is deliberate: protection requiring a
     * review, a signature, up-to-date branches or a linear history still lets a red
     * test merge, so crediting one would demand the hard-enforcement sentence this
     * card exists to police — the round-1 defect again, one level narrower. It was
     * measured: with `protection: true` on disk and AGENTS.md untouched, a credit-on
     * -truthy reader exits 1 saying "so a failing test really does block a merge,
     * but AGENTS.md never says so".
     *
     * They are still REPORTED (see ::enforcementSources()), because a maintainer who
     * lands real protection in a shape the reader cannot use must be told exactly
     * what to write, or the guard never notices protection arrived.
     *
     * Some of these documents also appear in ENFORCEMENT_NON_DECLARATIONS on
     * purpose: that const asserts they are NOT CREDITED, this one asserts they are
     * still REPORTED. Two different properties, so they are asserted separately.
     *
     * @var array<string, string> label => file contents
     */
    protected const ENFORCEMENT_AMBIGUOUS = [
        'a bare on-switch' => "protection: true\n",
        'protection listing only non-check requirements' => <<<'YAML'
            master:
              protection:
                required_status_checks:
                  strict: true
                required_pull_request_reviews:
                  required_approving_review_count: 1
            YAML,
        'the narrow key switched on with no list' => <<<'YAML'
            required_status_checks: true
            YAML,
        'a check list that is empty' => <<<'YAML'
            main:
              protection:
                required_status_checks:
                  strict: true
                  contexts: []
            YAML,
    ];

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
        // Measured gaps (review round 1): each sentence below was seeded into
        // AGENTS.md and the guard stayed green, because the patterns above only
        // covered "block"/"prevent"/"enforced by CI" in their verbatim shape.
        '/\b(?:stop|stops|stopped|stopping|halt|halts|halting|delay|delays|delayed)\b[^.;:]{0,20}\b(?:the\s+|that\s+|a\s+|any\s+|your\s+|our\s+)?merg(?:e|es|ed|ing)\b/i' => 'stops the merge',
        '/\bmerg(?:e|ing)\b[^.;:]{0,15}\b(?:is|are|stays|remains|was|were|will\s+be|would\s+be)\s*not\s+(?:possible|allowed|permitted|accepted|advised|an\s+option)\b/i' => 'merging is not possible',
        '/\bmust\b(?![^.;:]{0,15}\b(?:not|never)\b)[^.;:]{0,30}?\bbefore\b[^.;:]{0,25}?\b(?:merg|land)\w*\b/i' => 'must be green before merging or landing',
        '/\b(?:required|necessary|mandatory)\b[^.;:]{0,25}?\bbefore\b[^.;:]{0,25}?\b(?:merg|land)\w*\b/i' => 'required before merging',
        '/\benforc(?:e|es|ed|ing)\b[^.;:]{0,25}\b(?:by|in|through|via|from)\s+(?:the\s+|our\s+|both\s+)?(?:ci|github|actions|workflow|workflows|pipeline|job|jobs|runner|runners)\b/i' => 'enforced by / in CI',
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
        'The PHP test suite is enforced in CI.',
        'A red suite stops the merge.',
        'Merging is not possible while the suite is red.',
        'You must have a green suite before merging.',
        'The suite is required before you can merge.',
        'Every pull request must be green before it lands.',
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
        // The widened patterns must still read advice as advice and a denial as a
        // denial: these use the same verbs ("before", "stops", "green") while
        // claiming no block, so a red here means the widening overreached.
        'You should run the whole suite before you merge.',
        'Nothing stops you from merging a red branch; do not do it.',
        'Merging is allowed while the suite is red, though you should not.',
        'A red suite is a signal to fix, not a wall: nothing enforces it in CI.',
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

    /**
     * Without one of these in the sentence, nothing is being claimed about CI.
     *
     * `job`, `build`, `runner` and `step` are here because that is how this repo
     * names its gate: the replacement prose agreed on laravel-streams/streams.dev#71
     * reads "`npm run test:js` is gated by the same job", and with only
     * "ci|ci.yml|github|actions|workflow|workflows|pipeline" accepted, that sentence
     * produced no claim at all — the guard was blind in the maintainers' own wording
     * (measured, review round 1). Widened by audit, not by taste: against today's
     * AGENTS.md these nouns add zero
     * gating claims and zero vocabulary demands. `check`/`checks` are deliberately NOT
     * referents — they appear in honest prose that claims nothing. Measured by adding
     * `checks?` to this very regex: the corpus test reddens on
     * "A failing test reddens that branch's PHP test suite check." read as a claim
     * that the `php test suite` is gated by a referent called "check".
     */
    protected const CI_REFERENT = '/\b(?:ci|ci\.yml|github|actions|workflow|workflows|pipeline|jobs?|builds?|runners?|steps?)\b/i';

    /**
     * "Gated" asserts a gate all by itself, so a sentence can be about CI without
     * naming the system ("`npm run test:js` is gated now"). Churn-checked: adds no
     * new sentence to either join on today's AGENTS.md.
     */
    protected const GATING_ADJECTIVE = '/\bgated\b/i';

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

            $present = array_values(array_filter(
                $this->enforcementSources(),
                fn (array $source): bool => $source['exists']
            ));

            $why = $present === []
                ? 'Measured: none of '.implode(', ', static::ENFORCEMENT_SOURCES).' exists.'
                : 'Measured: '.implode('; ', array_map(
                    fn (array $source): string => $source['path'].' '.$source['note'],
                    $present
               )).'.';

            $this->assertSame(
                [],
                $reported,
                "AGENTS.md claims a failing test blocks a branch or a merge, and this repository provides nothing that blocks anything.\n".
                $why." A workflow cannot provide one either — ci.yml declares what runs, not what a merge may do.\n".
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
                implode('; ', $artifact['declarations'])." in {$artifact['path']}, so a failing test really does block a merge, "
                ."but AGENTS.md never says so. A reader would still trust the old 'signal, not a wall' wording."
            );
        }
    }

    public function test_the_enforcement_artifact_reader_credits_content_and_not_file_presence(): void
    {
        // Round 1 defect: any file at an ENFORCEMENT_SOURCES path counted as an
        // enforcement artifact, so a labels-only settings.yml reddened the guard
        // with "...declares declared, but no protection key, so a failing test
        // really does block a merge, but AGENTS.md never says so" on a repo whose
        // master is unprotected. The only way to silence that was to write the
        // false hard-enforcement claim into AGENTS.md — the guard demanding the
        // exact fabrication this card was filed to prevent.
        foreach (static::ENFORCEMENT_NON_DECLARATIONS as $label => $raw) {
            $decoded = $this->decodeEnforcementSource('.github/settings.yml', $raw);

            $this->assertSame(
                [],
                $decoded === null ? [] : $this->enforcementDeclarations($decoded),
                "the artifact reader credited \"{$label}\" as enforcement. Presence is not content: a benign settings file ".
                'must not push AGENTS.md toward a claim that a failing test blocks a merge.'
            );
        }

        // The half-step case, and the one this round actually caught: a document
        // that SWITCHES protection on but names no check. Not crediting it is
        // necessary but not sufficient — if the reader also stays silent about it, a
        // maintainer who lands real protection in an unreadable shape never learns
        // what to write, and join 1 keeps believing "signal, not a wall" after the
        // wall went up. So these must be uncredited AND reported.
        foreach (static::ENFORCEMENT_AMBIGUOUS as $label => $raw) {
            $decoded = $this->decodeEnforcementSource('.github/settings.yml', $raw);

            $this->assertNotNull($decoded, "\"{$label}\" did not decode, so neither verdict could be reached");

            $this->assertSame(
                [],
                $this->enforcementDeclarations($decoded),
                "the artifact reader credited \"{$label}\" as enforcement. Protection that names no check a merge waits ".
                'for still lets a red test merge, so it cannot make a hard-enforcement sentence true.'
            );

            $this->assertNotSame(
                [],
                $this->protectionWithoutChecks($decoded),
                "the artifact reader had nothing to say about \"{$label}\". Protection is switched on there, and a ".
                'maintainer needs to be told to name the check, not left guessing why the guard still reads the '.
                'repo as unguarded.'
            );
        }

        foreach (static::ENFORCEMENT_DECLARATIONS as $label => $fixture) {
            $path = isset($fixture['json']) ? '.github/branch-protection.json' : '.github/settings.yml';
            $decoded = $this->decodeEnforcementSource($path, $fixture['yaml']);

            $this->assertNotNull($decoded, "\"{$label}\" did not decode, so the guard would never see protection land");

            $declarations = $this->enforcementDeclarations($decoded);
            $this->assertNotEmpty(
                $declarations,
                "\"{$label}\" requires a status check and the reader missed it — join 1 would stay blind when protection lands."
            );

            foreach ($fixture['contexts'] as $context) {
                $this->assertStringContainsString(
                    '"'.$context.'"',
                    implode(' | ', $declarations),
                    "\"{$label}\" requires the \"{$context}\" check and the message did not name it."
                );
            }
        }

        // JSON and YAML must not be judged by different rules.
        $this->assertNull(
            $this->decodeEnforcementSource('.github/branch-protection.json', '{"protection": [oops}'),
            'unparseable JSON has to be reported, not credited'
        );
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

        // The wording this repo actually agreed to (laravel-streams/streams.dev#71,
        // comment 7300839845): "the same job", never the letters "CI". Round 1
        // measured this sentence producing no claim at all, so the day someone
        // deletes the step — the regression the card names — `php artisan test`
        // would have stayed green. It must now read the claim and disagree.
        $byJob = $this->suiteClaims([
            '`npm run test:js` is gated by the same job since 9c5312a, so a failing test reddens it.',
        ]);
        $this->assertNotEmpty(
            $byJob['js suite']['gated'],
            'the reader cannot read "gated by the same job", so dropping the workflow step would go unguarded'
        );
        $this->assertSame(
            ['js suite'],
            $this->gatedButNotActuallyRun($byJob, $phpRun),
            'a suite claimed gated by the job has to disagree with a job that never runs it'
        );
        $this->assertSame([], $this->gatedButNotActuallyRun($byJob, $jsRun));

        // "gated" on its own already asserts a gate exists.
        $bareGated = $this->suiteClaims(['`npm run test:js` is gated now.']);
        $this->assertNotEmpty($bareGated['js suite']['gated'], 'the reader missed a bare "is gated" claim');
        $this->assertSame(['js suite'], $this->gatedButNotActuallyRun($bareGated, $phpRun));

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
            if (! $this->ciScoped($sentence)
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
     * Enforcement artifacts the repo actually carries: a file at an
     * ENFORCEMENT_SOURCES path whose parsed content requires a status check.
     * A file that merely exists is not an artifact — see ENFORCEMENT_NON_DECLARATIONS.
     *
     * @return list<array{path: string, declarations: list<string>}>
     */
    protected function repoEnforcementArtifacts(): array
    {
        $found = [];

        foreach ($this->enforcementSources() as $source) {
            if ($source['declarations'] !== []) {
                $found[] = ['path' => $source['path'], 'declarations' => $source['declarations']];
            }
        }

        return $found;
    }

    /**
     * Every candidate path, decoded and judged, whether or not it enforces — so a
     * failure message can say what it found instead of only what it did not. A file
     * that merely exists contributes nothing; so does one that switches protection
     * on without naming a check. Both are still described, because "not found" has
     * already sent one reviewer down the wrong path.
     *
     * @return list<array{path: string, exists: bool, declarations: list<string>, unprotected: list<string>, note: string}>
     */
    protected function enforcementSources(): array
    {
        $sources = [];

        foreach (static::ENFORCEMENT_SOURCES as $relative) {
            $path = base_path($relative);

            if (! is_file($path)) {
                $sources[] = [
                    'path' => $relative, 'exists' => false, 'declarations' => [],
                    'unprotected' => [], 'note' => '',
                ];

                continue;
            }

            $decoded = $this->decodeEnforcementSource($relative, (string) file_get_contents($path));

            if ($decoded === null) {
                $sources[] = [
                    'path' => $relative,
                    'exists' => true,
                    'declarations' => [],
                    'unprotected' => [],
                    'note' => 'it is present but is not a readable mapping, so nothing can be credited from it',
                ];

                continue;
            }

            $read = $this->readEnforcementDocument($decoded);

            $sources[] = [
                'path' => $relative,
                'exists' => true,
                'declarations' => $read['credited'],
                'unprotected' => $read['unprotected'],
                'note' => match (true) {
                    $read['credited'] !== [] => '',
                    $read['unprotected'] !== [] => 'it switches protection on without naming a check a merge waits '
                        .'for, so a red test would still merge; name the check (e.g. required_status_checks: '
                        .'{contexts: [<job name>]}) if a failing test is meant to block a merge',
                    default => 'it is present but requires no status check, so it cannot block a merge',
                },
            ];
        }

        return $sources;
    }

    /**
     * Parse one candidate file. JSON for `.json`, YAML otherwise; anything that
     * does not parse into a mapping declares nothing (and no tool would apply it
     * either), so it is reported rather than credited.
     *
     * @return array<array-key, mixed>|null
     */
    protected function decodeEnforcementSource(string $relative, string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }

        try {
            $decoded = str_ends_with(strtolower($relative), '.json')
                ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR)
                : Yaml::parse($raw);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Walk a decoded settings document and split it into what it CREDITS and what it
     * only SWITCHES ON. Comments cannot reach here — this walks parsed structure,
     * never raw text — and a `protection: false` or an empty
     * `required_status_checks` contributes nothing to either list.
     *
     * Credited = a path that NAMES at least one check a merge waits for. That is the
     * only thing that can make "a failing test blocks the merge" true, so it is the
     * only thing join 1 may demand a sentence about.
     *
     * Switched on = protection exists but names no check (a bare `true`, or a block
     * requiring only reviews/signatures/up-to-date branches). Reported, never
     * credited: crediting it would manufacture the false guarantee this card files.
     *
     * @param  array<array-key, mixed>  $node
     * @return array{credited: list<string>, unprotected: list<string>}
     */
    protected function readEnforcementDocument(array $node, string $trail = ''): array
    {
        $credited = [];
        $unprotected = [];

        foreach ($node as $key => $value) {
            $path = is_string($key)
                ? ($trail === '' ? $key : $trail.'.'.$key)
                : $trail.'['.$key.']';

            if (is_string($key) && in_array(strtolower($key), static::ENFORCEMENT_KEYS, true)) {
                $contexts = $this->requiredStatusChecks($value);

                if ($contexts !== null && $contexts !== []) {
                    $credited[] = $path.' requires '.implode(', ', array_map(static fn (string $c): string => '"'.$c.'"', $contexts));
                } elseif ($this->switchesProtectionOn($value)) {
                    $unprotected[] = $path.' is switched on without naming a check';
                }
            }

            if (is_array($value)) {
                $deeper = $this->readEnforcementDocument($value, $path);
                $credited = array_merge($credited, $deeper['credited']);
                $unprotected = array_merge($unprotected, $deeper['unprotected']);
            }
        }

        return ['credited' => $credited, 'unprotected' => $unprotected];
    }

    /**
     * The key paths that require a status check, in words a reader can act on.
     *
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    protected function enforcementDeclarations(array $node): array
    {
        return $this->readEnforcementDocument($node)['credited'];
    }

    /**
     * Protection the repo switched on without naming a check — reported in failure
     * messages so a maintainer can see what to write, never credited as enforcement.
     *
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    protected function protectionWithoutChecks(array $node): array
    {
        return $this->readEnforcementDocument($node)['unprotected'];
    }

    /**
     * Does this value NAME a check a merge has to wait for? Non-null and non-empty
     * means yes, and the names are what join 1 credits.
     *
     * A bare `true` returns null, not an empty list: "protection: true" says a
     * switch is on and nothing about which check gates the merge, so it cannot make
     * "a failing test blocks the merge" true. It is reported instead — see
     * ENFORCEMENT_AMBIGUOUS and ::protectionWithoutChecks().
     *
     * @return list<string>|null  null = names no required check
     */
    protected function requiredStatusChecks(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        if (array_is_list($value)) {
            return $this->contextNames($value);
        }

        foreach (static::STATUS_CHECK_LIST_KEYS as $listKey) {
            if (array_key_exists($listKey, $value)) {
                return $this->contextNames($value[$listKey]);
            }
        }

        // A protection block that lists no check requires no check: a required
        // review, a signature or a linear history still lets a red test merge.
        return null;
    }

    /**
     * Is protection switched on here at all? Used only for the report, never to
     * credit — an on-switch with no named check must not force a hard-enforcement
     * sentence out of AGENTS.md.
     */
    protected function switchesProtectionOn(mixed $value): bool
    {
        return $value === true || (is_array($value) && $value !== []);
    }

    /**
     * Check names from either a YAML list (`- PHP test suite`, or ruleset objects
     * with a `context` key) or a mapping keyed by name (`PHP test suite: true`).
     *
     * @return list<string>|null
     */
    protected function contextNames(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        $names = [];

        foreach ($value as $key => $item) {
            if (is_string($item) && trim($item) !== '') {
                $names[] = trim($item);
            } elseif (is_array($item)) {
                foreach (['context', 'check_name', 'name'] as $nameKey) {
                    if (isset($item[$nameKey]) && is_string($item[$nameKey]) && trim($item[$nameKey]) !== '') {
                        $names[] = trim($item[$nameKey]);
                    }
                }
            } elseif (is_string($key) && trim($key) !== '' && $item !== false && $item !== null) {
                $names[] = trim($key);
            }
        }

        return $names === [] ? null : array_values(array_unique($names));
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
     * Is this sentence about the gate at all? Either it names the system that
     * provides the gate, or it uses the word that only makes sense if a gate
     * exists. See CI_REFERENT and GATING_ADJECTIVE for how each list was chosen.
     */
    protected function ciScoped(string $sentence): bool
    {
        return preg_match(static::CI_REFERENT, $sentence) === 1
            || preg_match(static::GATING_ADJECTIVE, $sentence) === 1;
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
            if (! $this->ciScoped($sentence)) {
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
