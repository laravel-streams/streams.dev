#!/usr/bin/env bash
#
# JS gate for CI. Runs the JS suite exactly the way AGENTS.md tells a worker to
# run it (`npm run test:js`) and then refuses to call the result green unless
# tests actually ran and actually passed.
#
# WHY A GUARD IS NEEDED AT ALL
#
# `test:js` is `node --test tests/js/*.test.mjs`, and npm hands that string to
# `sh`, so the SHELL expands the glob and node only ever receives concrete paths
# -- or, when nothing matches, the literal pattern. Node does not object to that
# either way. Measured on node v26.13.1, in a checkout of this repo:
#
#   tests/js/ emptied      -> "tests 0  pass 0", exit 0, 0 s wall
#   node --test '<literal>' -> "fail 0",                        exit 0
#
# So the command's exit code cannot report "I found nothing", and a CI step that
# cannot fail cannot guard anything: the JS half of the AGENTS.md test sentence
# would go green on an empty suite.
#
# WHY "AT LEAST ONE TEST" IS NOT ENOUGH
#
# A `.test.mjs` file left with no test declarations at all is not zero tests.
# Node runs the file itself as one test: gutting every assertion out of
# docs-filter.test.mjs measures `tests 1 / pass 1`, exit 0. A floor of 1 is
# therefore satisfied by a suite with no assertions in it, so the floor is a
# count of the suite's real tests, and CIjsGateTest asserts that floor against
# the declarations on disk so the two cannot drift apart silently.
#
# WHY THE FLOOR IS ON PASSES, NOT ON TESTS
#
# Rewriting every `test(` to `test.skip(` measures `tests 3 / pass 0 /
# skipped 3`, exit 0. Counting tests would call that green; counting passes
# calls it red. Skipping is not testing.
#
# FAILING CLOSED
#
# If the counts cannot be read from the output, that is a red, not a pass: the
# alternative is that a future node changes its summary format and the gate
# quietly stops asserting anything. The message names the parse so the fix is
# obvious.
#
# WHAT THIS DOES NOT DO
#
# It does not re-read package.json to assert that the script exists or "mentions
# node --test". That check takes the manifest as both its input and its answer,
# so it can never disagree with the thing it is guarding. Everything below
# observes behaviour instead: files found, output produced, exit status.
#
# Called from .github/workflows/ci.yml (job "PHP test suite"). Run it locally
# with: bash scripts/js-gate.sh

set -u

# Lower bound on genuinely passing tests. The suite holds exactly 3 tests today
# (tests/js/docs-filter.test.mjs). Lowering it is a deliberate act: it is what a
# deletion of a test has to pass through, and CIjsGateTest fails the PHP suite if
# this number exceeds the test declarations on disk. Raise it as tests are added
# if you want them guarded too; nothing here goes red when tests are added.
#
# WHY THIS IS A LITERAL AND NOT "${MIN_JS_PASSES:-3}"
#
# An env-readable floor is a floor the workflow can turn off. Measured with the
# indirection in place: adding `env: MIN_JS_PASSES: "0"` to the JS step (at step,
# job or workflow level — all three work) made this gate report
# `tests 3 / pass 0 / skipped 3` and EXIT 0, while tests/Unit/CiJsGateTest.php
# stayed green, because the guard read the *default* literal out of this file and
# never saw the value actually in force. The floor is the one number the gate is
# not allowed to be told, so it is assigned unconditionally: an inherited
# MIN_JS_PASSES is ignored on purpose, and changing the floor means editing this
# line in the open, where the guard can compare it against the suite.
MIN_JS_PASSES=3

echo "node: $(node --version)"

# --- 1. discovery ------------------------------------------------------------
# nullglob makes "no match" an empty array instead of a literal `*` path.
shopt -s nullglob
test_files=(tests/js/*.test.mjs)
shopt -u nullglob

if [ "${#test_files[@]}" -eq 0 ]; then
    echo "::error::No JS test files matched tests/js/*.test.mjs."
    echo "::error::\`npm run test:js\` would exit 0 on that (node was handed the literal"
    echo "::error::glob and reported 'tests 0'), which is how this gate stayed green on an"
    echo "::error::empty suite. Restore a test file or remove the gate deliberately."
    exit 1
fi

echo "discovered ${#test_files[@]} JS test file(s):"
printf '  %s\n' "${test_files[@]}"

# --- 2. run the manifest's own command --------------------------------------
# `|| status=$?` keeps the exit code without needing `set -e`, which would abort
# on the assignment before the counts could be read.
status=0
output="$(npm run test:js 2>&1)" || status=$?
printf '%s\n' "$output"

# --- 3. read the counts the runner reported ---------------------------------
# Anchored at both ends so only node's own summary lines qualify. Matches the
# default non-TTY summary ("ℹ pass 3") and the tap reporter ("# pass 3") alike;
# nothing else in the output has to cooperate.
count_of() {
    printf '%s\n' "$output" \
        | sed -n -E "s/^[^0-9]*$1 ([0-9]+)[[:space:]]*$/\1/p" \
        | tail -1
}

pass="$(count_of pass)"
fail="$(count_of fail)"
tests="$(count_of tests)"

if [ -z "$pass" ] || [ -z "$fail" ] || [ -z "$tests" ]; then
    echo "::error::Could not read the tests/pass/fail counts from \`npm run test:js\` output"
    echo "::error::(exit $status). Failing closed rather than reporting a suite that"
    echo "::error::cannot be counted as green -- check that node still prints its summary"
    echo "::error::block, and update count_of() in scripts/js-gate.sh if the format moved."
    exit 1
fi

echo "gate: tests=$tests pass=$pass fail=$fail exit=$status floor=$MIN_JS_PASSES"

# --- 4. assert ---------------------------------------------------------------
if [ "$status" -ne 0 ]; then
    echo "::error::\`npm run test:js\` exited $status."
    exit "$status"
fi

if [ "$fail" -ne 0 ]; then
    echo "::error::\`npm run test:js\` reported $fail failing test(s) but exited $status."
    exit 1
fi

if [ "$pass" -lt "$MIN_JS_PASSES" ]; then
    echo "::error::Only $pass of the suite's tests passed; this gate requires $MIN_JS_PASSES."
    echo "::error::A zero or shrunken pass count is how an emptied tests/js/ directory, a"
    echo "::error::file with no assertions left in it, or a mass \`test.skip\` all look green."
    echo "::error::If a test was genuinely removed, lower MIN_JS_PASSES in scripts/js-gate.sh"
    echo "::error::in the same commit (CIjsGateTest checks that floor against the declarations)."
    exit 1
fi

echo "JS gate: $pass passing tests, at or above the floor of $MIN_JS_PASSES."
