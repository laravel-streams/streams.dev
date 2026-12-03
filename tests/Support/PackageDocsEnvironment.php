<?php

namespace Tests\Support;

use App\Support\PackageDocs;

/**
 * Gives the environment back after a docs:sync fixture has taken it over.
 *
 * A fixture redirects the site's docs root and every package checkout path into
 * its own temp tree, so the class that redirected owes the process the original
 * values. A value found on entry comes back whole through `putenv` AND `$_ENV`,
 * because `env()` reads through either. A variable found unset stays unset: the
 * shape this replaces was `putenv($variable)` with no `=`, which UNSETS, so as a
 * restore it deleted whatever the developer had exported — and every later class
 * in the same process then read an environment that looked clean because this one
 * had destroyed the evidence (t_953ca14d, t_6bb2c8e5).
 *
 * Two classes use it: `DocsSyncTest` and `DocsSyncGuardsTest`. Each keeps its own
 * `setUp()` and `tearDown()`, because each also removes its own fixture trees;
 * this supplies the one snapshot line and the one restore line inside them.
 */
trait PackageDocsEnvironment
{
    /**
     * What each redirected variable held when the process came in, captured
     * before a test or the fixture can change it. `false` means it was unset, and
     * "unset" is itself something to put back.
     *
     * @var array<string, string|false>
     */
    protected array $ambient = [];

    /**
     * Every environment variable a docs fixture takes over: the site's docs root,
     * and one package checkout path per documented package.
     *
     * @return list<string>
     */
    protected function redirected(): array
    {
        $variables = ['STREAMS_DOCS_ROOT'];

        foreach (PackageDocs::names() as $name) {
            $variables[] = 'STREAMS_'.strtoupper($name).'_PATH';
        }

        return $variables;
    }

    /**
     * The environment as it stands right now, keyed by every variable a fixture
     * of this kind will redirect. Call it from `setUp()` — see the note there.
     *
     * @return array<string, string|false>
     */
    protected function snapshotPackageDocsEnvironment(): array
    {
        $found = [];

        foreach ($this->redirected() as $variable) {
            $found[$variable] = getenv($variable);
        }

        return $found;
    }

    /**
     * Put back exactly what the snapshot found: an unset stays unset, a value
     * returns whole, and a write reaches both `putenv` and `$_ENV` so `env()`
     * sees it whichever way it resolves.
     *
     * @param  array<string, string|false>  $found
     */
    protected function restorePackageDocsEnvironment(array $found): void
    {
        foreach ($found as $variable => $value) {
            if ($value === false) {
                putenv($variable);
                unset($_ENV[$variable]);

                continue;
            }

            putenv($variable.'='.$value);
            $_ENV[$variable] = $value;
        }
    }
}
