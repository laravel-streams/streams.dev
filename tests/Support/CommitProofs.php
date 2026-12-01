<?php

namespace Tests\Support;

/**
 * The commit-pinned proofs `docs/registry.json` cites, and the branch each one
 * is claimed to sit on.
 *
 * A proof is written `<repository>@<commit>:<file>` — "read this file at this
 * commit". That is checkable from recorded git evidence, which is what makes a
 * docs page's `implemented` status more than an assertion. A proof naming `...`
 * where a commit belongs pins nothing, so the status it backs rests on nothing.
 *
 * What a proof does *not* carry is the branch. `docs/registry.json` names
 * branches in prose ("API on branch 1.0 declares php ^8.2"), so a branch claim
 * exists only where a test states one. `claims()` is that statement, and
 * `scripts/record-branch-ancestry.php` records the evidence for exactly those
 * claims: what gets recorded and what gets checked cannot then drift apart.
 */
final class CommitProofs
{
    /**
     * Branches the docs name for packages this application does not install, so
     * no `composer.json` requirement names a branch for them.
     */
    private const DOC_BRANCHES = [
        'streams-api' => '1.0',
    ];

    /**
     * Proofs a test resolves while running, so the branch they are read on has
     * to be provable offline.
     *
     * @var list<array{page: string, repository: string}>
     */
    private const RESOLVED = [
        ['page' => 'streams/data/docs/changelog.md', 'repository' => 'streams-api'],
    ];

    /**
     * @return list<array{repository: string, commit: string, file: string, page: string}>
     */
    public static function all(string $root): array
    {
        $proofs = [];

        foreach (self::rows($root) as $row) {
            foreach (self::proofs($row) as $proof) {
                if (! isset($proof['commit'])) {
                    continue;
                }

                $proof['page'] = $row['page'];
                $proofs[] = $proof;
            }
        }

        return $proofs;
    }

    /**
     * @return list<array{repository: string, commit: string, file: string, page: string}>
     */
    public static function for(string $root, string $repository): array
    {
        return array_values(array_filter(
            self::all($root),
            fn (array $proof): bool => $proof['repository'] === $repository
        ));
    }

    /**
     * The proof a page cites for a repository, which is how a test finds the
     * commit it is reading rather than carrying a copy of it.
     *
     * @return array{repository: string, commit: string, file: string, page: string}|null
     */
    public static function cited(string $root, string $page, string $repository): ?array
    {
        foreach (self::all($root) as $proof) {
            if ($proof['page'] === $page && $proof['repository'] === $repository) {
                return $proof;
            }
        }

        return null;
    }

    /**
     * A branch claim a test makes, with the commit that must be on it and the
     * file whose bytes at that commit the test reads.
     *
     * @return list<array{repository: string, branch: string, commits: list<string>, files: list<string>, why: string}>
     */
    public static function claims(string $root): array
    {
        $claims = [
            [
                'repository' => 'streams-core',
                'branch' => self::branch($root, 'streams-core'),
                'commits' => array_values(array_filter([self::lockedReference($root, 'streams/core')])),
                // The changelog test reads Core's manifest out of vendor/ and the
                // versions test reads the recorded snapshot; both are only worth
                // their claim if they are the bytes at the locked commit.
                'files' => ['composer.json'],
                'why' => 'composer.lock pins streams/core, and the changelog and versions pages both claim that commit is on this branch',
            ],
        ];

        foreach (self::RESOLVED as $resolved) {
            $proof = self::cited($root, $resolved['page'], $resolved['repository']);

            if ($proof === null) {
                throw new RuntimeException(
                    $resolved['page'].' no longer cites a commit in '.$resolved['repository'].', '.
                    'so the test that resolves it has nothing to read and the claim needs restating.'
                );
            }

            $claims[] = [
                'repository' => $resolved['repository'],
                'branch' => self::branch($root, $resolved['repository']),
                'commits' => [$proof['commit']],
                'files' => [$proof['file']],
                'why' => $resolved['page'].' reads this proof on that branch',
            ];
        }

        return $claims;
    }

    /**
     * The branch a package's docs live on: the one `composer.json` installs from
     * when it requires the package, and otherwise the one the docs name.
     *
     * `"streams/core": "2.0.x-dev"` is branch 2.0 — a moving branch, which is
     * what makes "locked to a commit on 2.0" a claim worth proving.
     */
    public static function branch(string $root, string $repository): string
    {
        $site = json_decode(file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $requirement = $site['require']['streams/'.self::package($repository)] ?? null;

        if ($requirement === null) {
            if (! isset(self::DOC_BRANCHES[$repository])) {
                throw new RuntimeException(
                    'Nothing states which branch '.$repository.' is on: composer.json does not require it '.
                    'and it is not in CommitProofs::DOC_BRANCHES.'
                );
            }

            return self::DOC_BRANCHES[$repository];
        }

        if (preg_match('/^(\d+\.\d+)\.x-dev$/', $requirement, $match) !== 1) {
            throw new RuntimeException(
                'streams/'.self::package($repository).' is required as '.$requirement.
                ', which names no branch that could be proved.'
            );
        }

        return $match[1];
    }

    /**
     * The commit composer.lock resolved a package to, or null when the lock
     * carries no source for it.
     */
    public static function lockedReference(string $root, string $package): ?string
    {
        $lock = json_decode(file_get_contents($root.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $entry) {
            if (($entry['name'] ?? null) === $package) {
                return $entry['source']['reference'] ?? null;
            }
        }

        return null;
    }

    /**
     * Proofs that name `...` where a commit belongs: they cite nothing, so the
     * status they back cannot rest on them.
     *
     * @return list<string> "<page>: <proof>"
     */
    public static function unpinned(string $root): array
    {
        $found = [];

        foreach (self::rows($root) as $row) {
            foreach ($row['proof'] ?? [] as $proof) {
                if (str_contains((string) $proof, '@...:')) {
                    $found[] = $row['page'].': '.$proof;
                }
            }
        }

        return $found;
    }

    /**
     * `streams-core` is the repository, `streams/core` the Composer package.
     */
    public static function package(string $repository): string
    {
        return match ($repository) {
            'streams-core' => 'core',
            'streams-api' => 'api',
            'streams-sdk' => 'sdk',
            'streams-ui' => 'ui',
            'streams-testing' => 'testing',
            'streams' => 'streams',
            default => $repository,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(string $root): array
    {
        $registry = json_decode(file_get_contents($root.'/docs/registry.json'), true, 512, JSON_THROW_ON_ERROR);

        return is_array($registry) ? $registry : [];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, string|null>> unpinned proofs carry no commit
     */
    private static function proofs(array $row): array
    {
        $parsed = [];

        foreach ($row['proof'] ?? [] as $proof) {
            $proof = trim((string) $proof);

            if (preg_match('#^([a-z0-9._-]+)@([0-9a-f]{40}):(.+)$#', $proof, $match) === 1) {
                $parsed[] = ['repository' => $match[1], 'commit' => $match[2], 'file' => trim($match[3])];

                continue;
            }

            $parsed[] = ['repository' => explode('@', explode(':', $proof)[0])[0], 'commit' => null];
        }

        return $parsed;
    }
}
