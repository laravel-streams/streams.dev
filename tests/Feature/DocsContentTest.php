<?php

namespace Tests\Feature;

use App\Support\DocsNav;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Streams\Core\Support\Facades\Streams;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\BranchAncestry;
use Tests\Support\CommitProofs;
use Tests\TestCase;

/**
 * Lints hub guides and package reference against the frontmatter schema
 * in STYLE.md. Agents copy these pages verbatim, so they must stay
 * machine-readable.
 */
class DocsContentTest extends TestCase
{
    protected const SECTIONS = ['get-started', 'guides', 'concepts', 'reference', 'packages', 'contributing'];

    protected const PACKAGES = ['core', 'ui', 'api', 'sdk', 'testing', 'client', 'site', 'all'];

    protected const STATUSES = ['implemented', 'partial', 'planned'];

    /**
     * @return array<string, array{frontmatter: array, body: string}>
     */
    protected function pages(): array
    {
        $pages = [];
        $files = glob(base_path('streams/data/docs/*.md')) ?: [];

        foreach (DocsNav::packages() as $package => $ignored) {
            $files = array_merge($files, glob(DocsNav::directory($package).'/*.md') ?: []);
        }

        foreach ($files as $file) {
            $text = file_get_contents($file);

            $this->assertMatchesRegularExpression('/^---\n.*?\n---\n/s', $text, "{$file} has no frontmatter.");

            preg_match('/^---\n(.*?)\n---\n/s', $text, $match);

            $relative = ltrim(str_replace(base_path(), '', $file), '/');

            $pages[substr($relative, 0, -3)] = [
                'frontmatter' => Yaml::parse($match[1]),
                'body' => substr($text, strlen($match[0])),
            ];
        }

        $this->assertNotEmpty($pages);

        return $pages;
    }

    public function test_frontmatter_matches_the_schema()
    {
        $categories = array_keys(json_decode(file_get_contents(base_path('streams/docs_categories.json')), true)['data']);

        foreach ($this->pages() as $page => ['frontmatter' => $frontmatter]) {
            foreach (['title', 'nav_title', 'description', 'section', 'package', 'order', 'tags', 'status'] as $key) {
                $this->assertArrayHasKey($key, $frontmatter, "{$page} is missing \"{$key}\".");
            }

            $this->assertIsString($frontmatter['title'], $page);
            $this->assertNotSame('', trim($frontmatter['description']), "{$page} has an empty description.");
            $this->assertContains($frontmatter['section'], static::SECTIONS, "{$page} section");
            $this->assertContains($frontmatter['package'], static::PACKAGES, "{$page} package");
            $this->assertContains($frontmatter['status'], static::STATUSES, "{$page} status");
            if (in_array($frontmatter['status'], ['implemented', 'partial', 'planned'], true)) {
                $this->assertArrayHasKey('tracking_task', $frontmatter, "{$page} tracking_task");
                if ($frontmatter['status'] !== 'implemented') {
                    $tracking = $frontmatter['tracking_task'];
                    $this->assertTrue($tracking === 'pending' || (is_int($tracking) && $tracking > 0), "{$page} needs a tracking task id or pending placeholder.");
                }
            }
            $this->assertIsInt($frontmatter['order'], "{$page} order");
            $this->assertIsArray($frontmatter['tags'], "{$page} tags");
            $this->assertArrayNotHasKey('sort_order', $frontmatter, "{$page} uses sort_order; use order.");

            if (str_starts_with($page, 'streams/data/docs/')) {
                $this->assertContains($frontmatter['category'] ?? null, $categories, "{$page} category");
            } else {
                $this->assertArrayNotHasKey('category', $frontmatter, "{$page}: package pages have no category.");
                $this->assertArrayNotHasKey('group', $frontmatter, "{$page}: package headings live in docs/nav.json.");
                $this->assertSame('packages', $frontmatter['section'], "{$page} section");
            }
        }
    }

    public function test_titles_are_unique()
    {
        $titles = array_map(fn ($page) => $page['frontmatter']['title'], $this->pages());

        $duplicates = array_keys(array_filter(array_count_values($titles), fn ($count) => $count > 1));

        $this->assertSame([], $duplicates, 'Duplicate titles: '.implode(', ', $duplicates));
    }

    public function test_bodies_have_no_h1_fenced_code_has_a_language_and_links_are_root_relative()
    {
        foreach ($this->pages() as $page => ['body' => $body]) {
            $inFence = false;

            foreach (explode("\n", $body) as $number => $line) {
                $where = "{$page} body line ".($number + 1);

                if (preg_match('/^\s*(```|~~~)(.*)$/', $line, $fence)) {
                    if (! $inFence) {
                        $this->assertNotSame('', trim($fence[2]), "{$where}: give the code fence a language (text for plain output).");
                    }

                    $inFence = ! $inFence;

                    continue;
                }

                if ($inFence) {
                    continue;
                }

                $this->assertDoesNotMatchRegularExpression('/^# /', $line, "{$where}: the layout renders the title as the H1.");

                preg_match_all('/\]\(([^)\s]+)/', $line, $links);

                foreach ($links[1] as $url) {
                    $this->assertMatchesRegularExpression('~^(https?:|/|#|mailto:)~', $url, "{$where}: use a root-relative link, not [{$url}].");
                }
            }

            $this->assertFalse($inFence, "{$page} has an unclosed code fence.");
        }
    }

    public function test_every_json_block_parses_and_uses_registered_field_types()
    {
        $count = 0;

        foreach ($this->pages() as $page => ['body' => $body]) {
            preg_match_all('/^```json[^\n]*\n(.*?)^```/ms', $body, $blocks);

            foreach ($blocks[1] as $index => $json) {
                $count++;
                $where = "{$page} json block ".($index + 1);

                $decoded = json_decode($json, true);

                $this->assertSame(JSON_ERROR_NONE, json_last_error(), "{$where}: ".json_last_error_msg()."\n{$json}");

                foreach ($this->fieldTypes($decoded) as $type) {
                    $this->assertTrue(App::has("streams.core.field_type.{$type}"), "{$where}: field type [{$type}] is not registered by Core.");
                }
            }
        }

        $this->assertGreaterThan(100, $count);
    }

    /**
     * Field types used in any "fields" definition inside a decoded block. A
     * list of strings is output (streams:list), not a definition, so it is skipped.
     */
    protected function fieldTypes(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $types = [];

        foreach ($value as $key => $child) {
            if ($key === 'fields' && is_array($child)) {
                foreach ($child as $field) {
                    $type = is_array($field) ? ($field['type'] ?? null) : (array_is_list($child) ? null : $field);

                    if (is_string($type) && ! str_starts_with($type, '@')) {
                        $types[] = $type;
                    }
                }
            }

            $types = array_merge($types, $this->fieldTypes($child));
        }

        return $types;
    }

    public function test_package_catalog_data_is_an_object_keyed_by_id(): void
    {
        $page = $this->pages()['streams/data/docs/package-catalog'];
        $body = $page['body'];

        $this->assertStringContainsString('object keyed by entry id', $body);
        $this->assertStringNotContainsString('the `data` array', $body);
        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(267, $page['frontmatter']['tracking_task']);

        $packages = json_decode(file_get_contents(base_path('streams/packages.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('self', $packages['config']['source']['type']);
        $this->assertIsArray($packages['data']);
        $this->assertNotEmpty($packages['data']);
        $this->assertFalse(array_is_list($packages['data']), 'packages.json data is a list; self source stores an object keyed by id.');

        foreach ($packages['data'] as $key => $entry) {
            $this->assertSame($key, $entry['id']);
        }

        $this->get('/docs/package-catalog')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('the `data` array', false)
            ->assertSee('object keyed by entry id', false);
    }

    public function test_project_structure_composer_json_uses_vcs_repositories(): void
    {
        $page = $this->pages()['streams/data/docs/project-structure'];
        $body = $page['body'];

        $this->assertMatchesRegularExpression('/composer\.json\s+# Core, UI, vcs GitHub repositories/', $body);
        $this->assertDoesNotMatchRegularExpression('/composer\.json\s+#.*path repos/', $body);
        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(267, $page['frontmatter']['tracking_task']);
        $this->assertStringContainsString('composer.local.json', $body);
        $this->assertStringContainsString('symlinked path repositories', $body);

        $composer = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($composer['repositories']);

        foreach ($composer['repositories'] as $repository) {
            $this->assertSame('vcs', $repository['type']);
            $this->assertStringContainsString('github.com', $repository['url']);
        }

        $this->assertStringContainsString('/composer.local.json', file_get_contents(base_path('.gitignore')));

        $script = file_get_contents(base_path('scripts/composer-local.php'));
        $this->assertStringContainsString("'type' => 'path'", $script);
        $this->assertStringContainsString("'symlink' => true", $script);
        $this->assertStringContainsString('composer.local.json', $script);

        $provider = file_get_contents(base_path('app/Providers/AppServiceProvider.php'));
        $this->assertStringContainsString("Panel::make('admin')", $provider);
        $this->assertStringContainsString("->path('admin')", $provider);

        $this->get('/docs/project-structure')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('Core, UI, path repos', false)
            ->assertSee('vcs GitHub repositories', false);
    }

    public function test_site_pages_homepage_uses_layout_page(): void
    {
        $page = $this->pages()['streams/data/docs/site-pages'];
        $body = $page['body'];

        $this->assertStringContainsString('The homepage (`welcome.html`) uses `uri: /` and `layout: page`.', $body);
        $this->assertStringNotContainsString('The homepage (`welcome.html`) uses `uri: /` and `layout: blank`.', $body);
        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(267, $page['frontmatter']['tracking_task']);
        $this->assertStringContainsString('`parse: true`', $body);
        $this->assertStringContainsString('"{uri}"', $body);

        preg_match('/^---\n(.*?)\n---\n/s', file_get_contents(base_path('streams/data/pages/welcome.html')), $welcome);
        $welcomeFrontmatter = Yaml::parse($welcome[1]);

        $this->assertSame('/', $welcomeFrontmatter['uri']);
        $this->assertSame('page', $welcomeFrontmatter['layout']);

        $pages = json_decode(file_get_contents(base_path('streams/pages.json')), true, 512, JSON_THROW_ON_ERROR);
        $route = $pages['routes'][0];

        $this->assertSame('view', $route['handle']);
        $this->assertSame('{uri}', $route['uri']);
        $this->assertTrue($route['parse']);
        $this->assertSame('{layout}', $route['view']);

        $this->get('/docs/site-pages')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('layout: blank', false)
            ->assertSee('layout: page', false);
    }

    public function test_local_development_uses_master_and_the_dev_ports(): void
    {
        $page = $this->pages()['streams/data/docs/local-development'];
        $body = $page['body'];

        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(191, $page['frontmatter']['tracking_task']);

        $this->assertStringContainsString(
            'git clone https://github.com/laravel-streams/streams.dev.git --branch master',
            $body
        );
        $this->assertStringNotContainsString('--branch develop', $body);
        $this->assertStringNotContainsString('branch `develop`', $body);
        $this->assertStringNotContainsString('Work on `develop`', $body);
        $this->assertStringContainsString('branch `master`', $body);
        $this->assertStringContainsString('http://127.0.0.1:8427', $body);
        $this->assertStringContainsString('port 5427', $body);
        $this->assertStringContainsString('git switch -c feature/your-change', $body);
        $this->assertStringContainsString('The old `develop`, `next`, `integration/rc` and `production` branches no longer exist.', $body);

        $blade = file_get_contents(base_path('resources/views/docs.blade.php'));
        $this->assertStringContainsString('https://github.com/laravel-streams/streams.dev/blob/master/', $blade);
        $this->assertStringNotContainsString('/blob/develop/', $blade);

        $this->get('/docs/local-development')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('--branch develop', false)
            ->assertSee('--branch master', false)
            ->assertSee('127.0.0.1:8427', false)
            ->assertSee('5427', false);
    }

    public function test_installation_working_branches_declare_php_82(): void
    {
        Http::preventStrayRequests();

        $page = $this->pages()['streams/data/docs/installation'];
        $body = $page['body'];

        $this->assertStringContainsString(
            'On its `1.0` branch, API declares `php: ^8.2`, and so does the SDK on its `1.0` branch.',
            $body
        );
        $this->assertStringNotContainsString('Core, API, and SDK declare `php: ^8.2`', $body);
        $this->assertStringContainsString('Declares `^10\|^11\|^12`', $body);
        $this->assertStringContainsString('Requires `orchestra/testbench ^8.36`', $body);
        $this->assertStringContainsString('Pins `laravel/framework ^10.0`', $body);
        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(269, $page['frontmatter']['tracking_task']);

        $site = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('^8.2', $site['require']['php']);
        $this->assertSame('^12.0', $site['require']['laravel/framework']);
        $this->assertSame('2.0.x-dev', $site['require']['streams/core']);
        $this->assertSame('1.0.x-dev', $site['require-dev']['streams/sdk']);

        $locked = [];
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true, 512, JSON_THROW_ON_ERROR);

        foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
            $locked[$package['name']] = $package;
        }

        $this->assertSame('^8.2', $locked['streams/core']['require']['php']);
        $this->assertSame('^10|^11|^12', $locked['streams/core']['require']['laravel/framework']);
        $this->assertSame('^8.2', $locked['streams/sdk']['require']['php']);

        $row = null;
        $registry = json_decode(file_get_contents(base_path('docs/registry.json')), true, 512, JSON_THROW_ON_ERROR);

        foreach ($registry as $candidate) {
            if ($candidate['page'] === 'streams/data/docs/installation.md') {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row);
        $this->assertSame('implemented', $row['status']);
        $this->assertContains('streams-core@9291456367b85482f83504046a37ec6f7dd59dd9:composer.json', $row['proof']);
        $this->assertContains('streams-api@0d3ba86d22473114553779420d3c1e15bb096f20:composer.json', $row['proof']);
        $this->assertContains('streams-sdk@2aff9ebe3a0a58b4e48cb244af0ee683e17ef7b9:composer.json', $row['proof']);
        $this->assertContains('streams-testing@ec5dd5f41b814a2b15b5dc1aa8a9f5911281781c:composer.json', $row['proof']);
        $this->assertContains('streams@06fde618b8f8f8a12680f9d98314728de34c03dd:composer.json', $row['proof']);

        $this->get('/docs/installation.md')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertSee('On its `1.0` branch, API declares `php: ^8.2`, and so does the SDK on its `1.0` branch.', false)
            ->assertDontSee('Core, API, and SDK declare `php: ^8.2`', false);

        $this->get('/docs/installation')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('data-docs-status="planned"', false)
            ->assertDontSee('This feature is partially implemented.', false);
        Http::assertNothingSent();
    }

    public function test_changelog_working_branches_require_php_82(): void
    {
        Http::preventStrayRequests();
        $page = $this->pages()['streams/data/docs/changelog'];
        $body = $page['body'];

        $this->assertStringContainsString(
            'Their `1.0` branches require PHP 8.2 (`php: ^8.2`).',
            $body
        );
        $this->assertStringNotContainsString(
            '**Core, API (release candidates):** Require PHP 8.2.',
            $body
        );
        $this->assertStringContainsString('The SDK now requires PHP 8.2.', $body);
        $this->assertStringContainsString('Core supports the Laravel 11 and 12 filesystem contract and Carbon 3.', $body);
        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(268, $page['frontmatter']['tracking_task']);

        $core = json_decode(file_get_contents(base_path('vendor/streams/core/composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $sdk = json_decode(file_get_contents(base_path('vendor/streams/sdk/composer.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('^8.2', $core['require']['php'] ?? null);
        $this->assertSame('^8.2', $sdk['require']['php'] ?? null);

        $registry = json_decode(file_get_contents(base_path('docs/registry.json')), true, 512, JSON_THROW_ON_ERROR);
        $changelogProof = [];
        foreach ($registry as $row) {
            if ($row['page'] === 'streams/data/docs/changelog.md') {
                $changelogProof = $row['proof'];
            }
        }
        $apiCommit = '0d3ba86d22473114553779420d3c1e15bb096f20';
        $this->assertContains('streams-api@'.$apiCommit.':composer.json', $changelogProof);

        // streams/api is not installed in this app, so the proof is read from the
        // snapshot committed with the tests, against the git evidence recorded for
        // the branch this page names it on.
        $api = $this->registryPackageComposer('streams-api', $apiCommit);
        $this->assertSame('streams/api', $api['name']);
        $this->assertArrayHasKey('php', $api['require']);
        $this->assertSame('^8.2', $api['require']['php']);

        $this->assertStringContainsString(
            'function registerMcpServer(',
            file_get_contents(base_path('vendor/streams/sdk/src/SdkServiceProvider.php'))
        );

        $lock = json_decode(file_get_contents(base_path('composer.lock')), true, 512, JSON_THROW_ON_ERROR);
        $lockedCore = null;

        foreach ($lock['packages'] as $package) {
            if ($package['name'] === 'streams/core') {
                $lockedCore = $package;
            }
        }

        $this->assertNotNull($lockedCore);
        $this->assertLockedCoreIsOnBranch($lockedCore, '2.0', 'changelog.md');
        $this->assertSame('^8.2', $lockedCore['require']['php']);
        $this->assertInstalledCoreManifestMatchesLock($lockedCore);

        $this->get('/docs/changelog.md')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertSee('Their `1.0` branches require PHP 8.2 (`php: ^8.2`).', false)
            ->assertDontSee('**Core, API (release candidates):** Require PHP 8.2.', false);

        $this->get('/docs/changelog')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('data-docs-status="planned"', false)
            ->assertDontSee('This feature is partially implemented.', false);

        // The page's claims about other repositories are proved from files in this
        // repository. Nothing here may ask a service that can answer differently
        // twice, or answer differently depending on who is asking.
        Http::assertNothingSent();
    }

    public function test_use_cases_starter_requires_core_ui_and_api(): void
    {
        $page = $this->pages()['streams/data/docs/use-cases'];
        $body = $page['body'];

        $this->assertStringContainsString(
            '**Packages:** [SALLT](/docs/sallt) via `composer create-project` (Core and SDK), then `streams:onboard`',
            $body
        );
        $this->assertStringContainsString(
            'full starter via `composer create-project` (Core, UI, and API)',
            $body
        );
        $this->assertStringNotContainsString('(Core, UI, API, SDK)', $body);
        $this->assertStringContainsString('It does not require `streams/sdk`.', $body);
        $this->assertStringContainsString('**Packages:** `streams/core`, `streams/ui`', $body);
        $this->assertStringContainsString('**Packages:** `streams/core`, `streams/ui`, `streams/api`', $body);
        $this->assertStringContainsString('**Packages:** `streams/core`, `streams/api`', $body);
        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(268, $page['frontmatter']['tracking_task']);

        $this->get('/docs/use-cases.md')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertSee('**Packages:** [SALLT](/docs/sallt) via `composer create-project` (Core and SDK), then `streams:onboard`', false)
            ->assertSee('full starter via `composer create-project` (Core, UI, and API)', false)
            ->assertDontSee('(Core, UI, API, SDK)', false)
            ->assertSee('It does not require `streams/sdk`.', false);

        $this->get('/docs/use-cases')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('data-docs-status="planned"', false)
            ->assertDontSee('This feature is partially implemented.', false);
    }

    public function test_versions_page_matches_package_constraints(): void
    {
        Http::preventStrayRequests();

        $page = $this->pages()['streams/data/docs/versions'];
        $body = $page['body'];

        $this->assertSame('implemented', $page['frontmatter']['status']);
        $this->assertSame(270, $page['frontmatter']['tracking_task']);

        $this->assertStringContainsString('Branch-alias is `dev-master` => `2.x-dev`.', $body);
        $this->assertStringContainsString('none on `2.0`', $body);
        $this->assertStringContainsString('none on `1.0`', $body);
        $this->assertStringContainsString('On its `1.0` branch, API declares `php: ^8.2`', $body);
        $this->assertStringContainsString('Branch `1.0` is the working branch and declares `php: ^8.2`.', $body);
        $this->assertStringContainsString('Requires Livewire `^3.0`.', $body);
        $this->assertStringContainsString('`orchestra/testbench ^8.36`', $body);
        $this->assertStringContainsString('`^8.0.2`', $body);
        $this->assertStringContainsString('`^10.0`', $body);
        $this->assertStringContainsString('`^10\|^11\|^12`', $body);
        $this->assertStringContainsString('latest `v1.10.5`', $body);
        $this->assertStringContainsString('**Core 1.10.5**', $body);

        $this->assertStringNotContainsString('Core, API, and SDK declare PHP `^8.2`', $body);
        $this->assertStringNotContainsString('1.10.4', $body);
        $this->assertStringNotContainsString('| `^8.2` | Stable tags exist only', $body);
        $this->assertStringNotContainsString('| via Core | `^8.2` |', $body);

        $core20 = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-core-5fd458f43618f9e744f7c43646242491394508fc.json')), true, 512, JSON_THROW_ON_ERROR);
        $coreRc = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-core-9291456367b85482f83504046a37ec6f7dd59dd9.json')), true, 512, JSON_THROW_ON_ERROR);
        $api10 = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-api-22d2351345631480102aa1377e6a6a73d765c7a5.json')), true, 512, JSON_THROW_ON_ERROR);
        $apiRc = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-api-0d3ba86d22473114553779420d3c1e15bb096f20.json')), true, 512, JSON_THROW_ON_ERROR);
        $ui = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-ui-3a30c8676df7815804a31cf5388b8fee80cdb541.json')), true, 512, JSON_THROW_ON_ERROR);
        $sdk10 = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-sdk-198c74c32e52b7abe0d99e4f74ee13296eee4d63.json')), true, 512, JSON_THROW_ON_ERROR);
        $sdkRc = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-sdk-2aff9ebe3a0a58b4e48cb244af0ee683e17ef7b9.json')), true, 512, JSON_THROW_ON_ERROR);
        $testing = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-testing-ec5dd5f41b814a2b15b5dc1aa8a9f5911281781c.json')), true, 512, JSON_THROW_ON_ERROR);
        $starter = json_decode(file_get_contents(base_path('tests/fixtures/registry/streams-06fde618b8f8f8a12680f9d98314728de34c03dd.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['dev-master' => '2.x-dev'], $core20['extra']['branch-alias']);
        $this->assertArrayNotHasKey('php', $core20['require']);
        $this->assertSame('^10|^11|^12', $core20['require']['laravel/framework']);
        $this->assertSame('^8.2', $coreRc['require']['php']);
        $this->assertSame('^10|^11|^12', $coreRc['require']['laravel/framework']);
        $this->assertArrayNotHasKey('branch-alias', $coreRc['extra'] ?? []);
        $this->assertArrayNotHasKey('php', $api10['require']);
        $this->assertSame('^8.2', $apiRc['require']['php']);
        $this->assertSame('^3.0', $ui['require']['livewire/livewire']);
        $this->assertArrayNotHasKey('php', $sdk10['require']);
        $this->assertSame('^8.2', $sdkRc['require']['php']);
        $this->assertSame('^8.36', $testing['require']['orchestra/testbench']);
        $this->assertSame('^8.0.2', $starter['require']['php']);
        $this->assertSame('^10.0', $starter['require']['laravel/framework']);
        $this->assertSame('^2.0', $starter['require']['streams/core']);
        $this->assertSame('^1.0', $starter['require']['streams/ui']);
        $this->assertSame('^1.0', $starter['require']['streams/api']);

        $site = json_decode(file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2.0.x-dev', $site['require']['streams/core']);
        $this->assertSame('1.0.x-dev', $site['require']['streams/ui']);
        $this->assertSame('1.0.x-dev', $site['require-dev']['streams/sdk']);

        $locked = [];
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true, 512, JSON_THROW_ON_ERROR);

        foreach (array_merge($lock['packages'], $lock['packages-dev']) as $package) {
            $locked[$package['name']] = $package;
        }

        $this->assertLockedCoreIsOnBranch($locked['streams/core'], '2.0', 'versions.md');
        $this->assertSame('^8.2', $locked['streams/core']['require']['php']);
        $this->assertSame('^10|^11|^12', $locked['streams/core']['require']['laravel/framework']);
        $this->assertSame('^3.0', $locked['streams/ui']['require']['livewire/livewire']);
        $this->assertSame('^8.2', $locked['streams/sdk']['require']['php']);

        $row = null;
        $registry = json_decode(file_get_contents(base_path('docs/registry.json')), true, 512, JSON_THROW_ON_ERROR);

        foreach ($registry as $candidate) {
            if ($candidate['page'] === 'streams/data/docs/versions.md') {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row);
        $this->assertSame('implemented', $row['status']);
        $this->assertContains('streams-core@5fd458f43618f9e744f7c43646242491394508fc:composer.json', $row['proof']);
        $this->assertContains('streams-core@9291456367b85482f83504046a37ec6f7dd59dd9:composer.json', $row['proof']);
        $this->assertContains('streams-ui@3a30c8676df7815804a31cf5388b8fee80cdb541:composer.json', $row['proof']);
        $this->assertContains('streams-api@22d2351345631480102aa1377e6a6a73d765c7a5:composer.json', $row['proof']);
        $this->assertContains('streams-api@0d3ba86d22473114553779420d3c1e15bb096f20:composer.json', $row['proof']);
        $this->assertContains('streams-sdk@198c74c32e52b7abe0d99e4f74ee13296eee4d63:composer.json', $row['proof']);
        $this->assertContains('streams-sdk@2aff9ebe3a0a58b4e48cb244af0ee683e17ef7b9:composer.json', $row['proof']);
        $this->assertContains('streams-testing@ec5dd5f41b814a2b15b5dc1aa8a9f5911281781c:composer.json', $row['proof']);
        $this->assertContains('streams@06fde618b8f8f8a12680f9d98314728de34c03dd:composer.json', $row['proof']);

        $this->get('/docs/versions.md')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertSee('Branch-alias is `dev-master` => `2.x-dev`.', false)
            ->assertSee('On its `1.0` branch, API declares `php: ^8.2`', false)
            ->assertDontSee('Core, API, and SDK declare PHP `^8.2`', false)
            ->assertDontSee('1.10.4', false);

        $this->get('/docs/versions')
            ->assertOk()
            ->assertDontSee('data-docs-status="partial"', false)
            ->assertDontSee('data-docs-status="planned"', false)
            ->assertDontSee('This feature is partially implemented.', false)
            ->assertSee('dev-master', false)
            ->assertSee('2.x-dev', false)
            ->assertSee('v1.10.5', false)
            ->assertDontSee('1.10.4', false)
            ->assertDontSee('Core, API, and SDK declare PHP', false);
    }

    public function test_ui_docs_tell_a_fresh_app_to_build_the_assets(): void
    {
        $body = $this->pages()['docs/packages/ui/installation']['body'];

        // The panel layout calls @vite(), so an app that never built a bundle 500s
        // on every panel page. The install page is the first page an onboarding
        // developer reads, so it has to carry the build step.
        $this->assertStringContainsString('## Build the frontend assets', $body);
        $this->assertStringContainsString('npm install && npm run build', $body);
        $this->assertStringContainsString("@vite(['resources/js/app.js'])", $body);
        $this->assertStringContainsString("build: { manifest: 'manifest.json' }", $body);
        $this->assertStringContainsString('not Vite\'s default', $body);
        $this->assertStringContainsString(
            'Publishing is optional, and it is only ever about markup.',
            $body
        );

        $quickStart = $this->pages()['docs/packages/ui/quick-start']['body'];

        $this->assertStringContainsString('## 4. Build the frontend assets', $quickStart);
        $this->assertStringContainsString('npm install && npm run build', $quickStart);

        $this->get('/docs/ui/installation')
            ->assertOk()
            ->assertSee('Build the frontend assets', false)
            ->assertSee('npm install', false)
            ->assertSee('public/build/manifest.json', false)
            ->assertSee('vendor:publish --tag=ui', false);

        $this->get('/docs/ui/quick-start')
            ->assertOk()
            ->assertSee('Build the frontend assets', false);
    }

    public function test_package_nav_points_at_package_files()
    {
        foreach (DocsNav::packages() as $name => $package) {
            $this->assertSame(
                'docs/packages/'.$name,
                Streams::make($package['stream'])->config('source.path'),
                "{$name} stream does not point at its package folder."
            );

            $listed = DocsNav::listed($name);

            $this->assertSame($listed, array_values(array_unique($listed)), "{$name} lists a page more than once.");

            foreach ($listed as $id) {
                $this->assertFileExists(DocsNav::directory($name).'/'.$id.'.md', "{$name} nav points at missing {$id}.md.");
            }

            $this->assertEqualsCanonicalizing(
                DocsNav::files($name),
                array_merge($listed, DocsNav::unlisted($name)),
                "{$name} nav does not account for every markdown file."
            );
        }
    }

    /**
     * The Composer manifest a registry proof points at.
     *
     * Reads the snapshot committed next to the tests, and proves two things about
     * it from git evidence recorded by `scripts/record-branch-ancestry.php`: the
     * snapshot's bytes are the blob that commit holds for that file, and that
     * commit is on the branch the docs name.
     *
     * It used to look for a nearby clone first — `vendor/streams/api`, the Core
     * symlink's sibling, the paths `scripts/composer-local.php` searches — which
     * made a docs assertion depend on how Composer had been installed: a
     * `--prefer-dist` install has no `.git`, and a source clone only knows the
     * refs it has fetched (`composer/2.0` is not `origin/2.0`). Failing that it
     * asked GitHub, which made it depend on the runner's remaining
     * unauthenticated requests. Both are the same mistake: evidence found lying
     * around is not evidence, and an assertion that reads the network is a
     * assertion somebody else's rate limit can fail.
     *
     * @return array<string, mixed>
     */
    protected function registryPackageComposer(string $repository, string $commit): array
    {
        $branch = CommitProofs::branch(base_path(), $repository);
        $snapshot = base_path('tests/fixtures/registry/'.$repository.'-'.$commit.'.json');

        $this->assertFileExists($snapshot, $repository.'@'.$commit.' has no committed snapshot at '.$snapshot.'.');

        $evidence = BranchAncestry::load($repository, $branch);
        $evidence->verifyIntegrity();

        $blob = $evidence->blobAt($commit, 'composer.json');

        $this->assertNotNull(
            $blob,
            $evidence->describe().' holds no composer.json at '.$commit.'; re-record it with: php scripts/record-branch-ancestry.php'
        );

        $this->assertSame(
            $blob,
            BranchAncestry::hashFile($snapshot),
            $snapshot.' is not the composer.json that '.$repository.'@'.$commit.' holds, so the proof this page cites says nothing about the file it names.'
        );

        $this->assertTrue(
            $evidence->isAncestor($commit),
            $repository.'@'.$commit.' is not provably on branch '.$branch.': '.$evidence->describe().
                '. Re-record with: php scripts/record-branch-ancestry.php'
        );

        return json_decode(file_get_contents($snapshot), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The lock must pin Core to a commit on the branch the docs name rather
     * than to a frozen SHA: branch 2.0 keeps moving, and a pinned reference
     * goes stale the first time it does.
     *
     * Proved from git objects recorded in the repository, so it holds whatever
     * Composer installed: a `--prefer-dist` install leaves no `.git` in
     * `vendor/streams/core`, and a source install knows only the refs it
     * fetched, which is why this used to pass or fail by accident.
     */
    protected function assertLockedCoreIsOnBranch(array $lockedCore, string $branch, string $page): void
    {
        $reference = $lockedCore['source']['reference'] ?? null;
        $this->assertNotNull($reference, $page.' records no source reference for streams/core');

        $evidence = BranchAncestry::load('streams-core', $branch);
        $evidence->verifyIntegrity();

        $this->assertTrue(
            $evidence->isAncestor($reference),
            'streams/core '.$reference.' locked for '.$page.' is not provably on branch '.$branch.': '.
            $evidence->describe().'. composer.lock has moved past what was recorded; re-record with: '.
            'php scripts/record-branch-ancestry.php'
        );
    }

    /**
     * The manifest read out of `vendor/` is only evidence about the locked
     * commit if it is that commit's manifest. Composer can install the same
     * commit from a dist archive with no git metadata anywhere, so the bytes are
     * compared against the recorded blob rather than trusted because an install
     * happened to put them there.
     */
    protected function assertInstalledCoreManifestMatchesLock(array $lockedCore): void
    {
        $reference = $lockedCore['source']['reference'] ?? null;
        $evidence = BranchAncestry::load('streams-core', CommitProofs::branch(base_path(), 'streams-core'));

        $blob = $evidence->blobAt((string) $reference, 'composer.json');

        $this->assertNotNull(
            $blob,
            $evidence->describe().' holds no composer.json at '.((string) $reference).
            '; re-record it with: php scripts/record-branch-ancestry.php'
        );

        $this->assertSame(
            $blob,
            BranchAncestry::hashFile(base_path('vendor/streams/core/composer.json')),
            'vendor/streams/core/composer.json is not the manifest at the locked Core commit '.substr((string) $reference, 0, 12).
            ', so what this page says about Core describes a file that is not installed.'
        );
    }
}
