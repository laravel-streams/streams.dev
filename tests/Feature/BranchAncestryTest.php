<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BranchAncestry;
use Tests\Support\CommitProofs;
use Tests\TestCase;

/**
 * The git evidence the docs gate reasons over.
 *
 * `DocsContentTest` proves two claims about upstream branches from these fixtures,
 * so this file is what keeps that proof from quietly stopping to mean anything. A
 * committed fixture is only evidence while every object in it still reproduces its
 * own git id, and it is only evidence about a *branch* while the recorded parent
 * walk still reaches from the tip to the commit a test names. Both are asserted
 * here, along with the negative side: a check that cannot fail is not a check.
 */
class BranchAncestryTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function recordedBranches(): array
    {
        return [
            'streams-core 2.0' => ['streams-core', '2.0'],
            'streams-api 1.0' => ['streams-api', '1.0'],
        ];
    }

    /**
     * Every recorded object is re-hashed by git and must reproduce its own id.
     * That is the difference between recorded git and a description of git.
     */
    #[DataProvider('recordedBranches')]
    public function test_recorded_objects_re_hash_to_their_own_ids(string $repository, string $branch): void
    {
        $evidence = BranchAncestry::load($repository, $branch);

        $this->assertSame($repository.'-'.$branch, $evidence->branch());
        $this->assertNotEmpty($evidence->provesMembershipOf());
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $evidence->capturedAt());

        $evidence->verifyIntegrity();

        // The fixture's own claim, held to its own walk: a membership it cannot
        // reach from the recorded tip would be a claim it does not support.
        foreach ($evidence->provesMembershipOf() as $commit) {
            $this->assertTrue($evidence->isAncestor($commit), $evidence->branch().' claims '.$commit.' without a path to it');
        }

        $this->assertTrue(true, 'no object in '.$repository.'-'.$branch.'.json contradicted its own id');
    }

    /**
     * The tests assert exactly the claims the fixtures claim. Without this, a new
     * branch assertion could read an old fixture and pass on data that was never
     * about that commit.
     */
    public function test_each_recorded_branch_proves_the_membership_the_tests_rely_on(): void
    {
        $claims = CommitProofs::claims(base_path());
        $this->assertCount(2, $claims, 'the docs gate is meant to rest on two branch claims');

        foreach ($claims as $claim) {
            $evidence = BranchAncestry::load($claim['repository'], $claim['branch']);

            $this->assertEqualsCanonicalizing(
                $claim['commits'],
                $evidence->provesMembershipOf(),
                $evidence->branch().' proves membership of other commits than the tests rely on; '.
                're-record with: php scripts/record-branch-ancestry.php'
            );

            foreach ($claim['commits'] as $commit) {
                $this->assertTrue(
                    $evidence->isAncestor($commit),
                    $claim['repository'].'@'.$commit.' is named by a test but not provably on '.
                    $claim['branch'].': '.$evidence->describe()
                );

                foreach ($claim['files'] as $file) {
                    $this->assertNotNull(
                        $evidence->blobAt($commit, $file),
                        $evidence->branch().' records no '.$file.' at '.$commit
                    );
                }
            }
        }
    }

    /**
     * The snapshot behind the changelog's PHP claim has to be the file the cited
     * commit actually holds — not a file that merely says the same thing.
     */
    public function test_a_committed_snapshot_is_bound_to_the_recorded_blob(): void
    {
        $proof = CommitProofs::cited(base_path(), 'streams/data/docs/changelog.md', 'streams-api');
        $this->assertNotNull($proof, 'changelog.md no longer cites a streams-api commit');

        $evidence = BranchAncestry::load(
            $proof['repository'],
            CommitProofs::branch(base_path(), $proof['repository'])
        );
        $snapshot = base_path('tests/fixtures/registry/'.$proof['repository'].'-'.$proof['commit'].'.json');

        $this->assertFileExists($snapshot);
        $this->assertSame(
            $evidence->blobAt($proof['commit'], $proof['file']),
            BranchAncestry::hashFile($snapshot),
            $snapshot.' is not the '.$proof['file'].' recorded at '.$proof['commit']
        );

        // A snapshot edited to say something else has to stop matching, or the
        // comparison above is decoration.
        $edited = $this->scratchFile(basename($snapshot), file_get_contents($snapshot)."\n");

        try {
            $this->assertNotSame(
                $evidence->blobAt($proof['commit'], $proof['file']),
                BranchAncestry::hashFile($edited),
                'an edited snapshot still matched the recorded blob'
            );
        } finally {
            unlink($edited);
        }
    }

    /**
     * A commit the recorded walk does not reach is not on the branch as far as this
     * repository can say — the case that turns the gate red when composer.lock
     * moves off the branch the docs name.
     */
    public function test_a_commit_the_recorded_walk_does_not_reach_is_not_claimed(): void
    {
        $evidence = BranchAncestry::load('streams-core', '2.0');

        // A real commit in this repository's history, reachable from other refs.
        $this->assertFalse(
            $evidence->isAncestor('9291456367b85482f83504046a37ec6f7dd59dd9'),
            'a commit outside the recorded window was reported as on branch 2.0'
        );

        $this->assertStringContainsString('reachable from the tip', $evidence->describe());
    }

    public function test_a_missing_fixture_is_an_error_that_names_the_recorder(): void
    {
        try {
            BranchAncestry::load('streams-nothing-records-this', '9.9');
            $this->fail('a missing fixture was accepted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('record-branch-ancestry.php', $e->getMessage());
        }
    }

    /**
     * Objects are stored base64. One changed byte means the object no longer hashes
     * to the id it is filed under, and reading it has to say so instead of reasoning
     * on from it.
     */
    public function test_a_recorded_object_that_does_not_match_its_id_is_rejected(): void
    {
        $path = BranchAncestry::fixturePath('streams-api', '1.0');
        $fixture = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        // A tree, and inside a file name: the object has to stay a tree git will
        // parse, so what is left to catch is that it no longer hashes to its id.
        $tree = array_key_first($fixture['trees']);
        $object = base64_decode($fixture['trees'][$tree], true);
        $name = strpos($object, "\0") - 1;   // last byte of the first entry's name
        $object[$name] = $object[$name] === 'X' ? 'Y' : 'X';
        $fixture['trees'][$tree] = base64_encode($object);

        // The filename carries part of the claim, so a tampered copy keeps it.
        $copy = $this->scratchFile(basename($path), json_encode($fixture, JSON_PRETTY_PRINT));

        try {
            BranchAncestry::read($copy)->verifyIntegrity();
            $this->fail('a tree object that did not match its id was accepted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('changed after it was recorded', $e->getMessage());
        } finally {
            unlink($copy);
        }
    }

    /**
     * A file in a directory named like the fixtures directory, so a copied fixture
     * still passes the check that its name says what it records.
     */
    private function scratchFile(string $name, string $contents): string
    {
        $directory = sys_get_temp_dir().'/branch-ancestry-'.bin2hex(random_bytes(6)).'/ancestry';
        mkdir($directory, 0777, true);
        $path = $directory.'/'.$name;
        file_put_contents($path, $contents);

        return $path;
    }
}
