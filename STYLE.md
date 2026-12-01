# Streams.dev Style Guide

Hub guides live in this repository. Package reference is copied into `docs/packages/{name}/` and synced with the package repository that owns it (`php artisan docs:sync pull {name}`, `docs:sync push {name}`). Installed and not-installed packages use that same folder. [Documentation ownership](#documentation-ownership) covers which frontmatter keys each side owns and what a sync refuses to do.

## Documentation locations

| URL path | Filesystem | Purpose |
|----------|------------|---------|
| `/docs/{id}` | `streams/data/docs/{id}.md` | Hub guides, architecture, use cases |
| `/docs/{package}/{id}` | `docs/packages/{package}/{id}.md` | Package reference (core, ui, api, sdk, testing, client) |

Sidebar headings for a package are pointers in `docs/nav.json`. They are not frontmatter, and `docs:sync` does not copy that file. `order` in frontmatter still sorts search and `/llms.txt`. The sidebar follows the nav map.

## Frontmatter

Every doc page uses YAML frontmatter:

```yaml
---
title: 'Core: Installation'      # required; unique across the site (the page H1)
nav_title: Installation          # short sidebar and browser-tab label
description: One sentence, plain text, for indexes and meta.
section: packages                # get-started | guides | concepts | reference | packages | contributing
category: getting-started        # hub docs only: a key in streams/docs_categories.json
package: core                    # core | ui | api | sdk | testing | client | site | all
order: 20                        # hub sidebar and search order; package sidebar is docs/nav.json
tags: [core, installation]
editorial_status: ready          # draft | review | ready | deprecated
status: implemented              # implemented | partial | planned
tracking_task: null              # pending, or an id, when status is partial or planned
---
```

Entry `id` is the filename without `.md`. `tests/Feature/DocsContentTest.php` enforces these keys, the enums, unique titles, a language on every code fence, root-relative links, parseable `json` blocks, and no `# H1` in the body (the layout renders `title` as the H1).

## Documentation ownership

A package reference page is written in the package repository that owns the code it describes, and published from here. The split follows one question: who can say what would make this field false?

| Owner | Fields |
|-------|--------|
| Package repository | body prose, `title`, `nav_title`, `description`, `section`, `package`, `order`, `tags` |
| streams.dev | `status`, `tracking_task`, `editorial_status`, `docs/nav.json`, `docs/registry.json`, publishing |

The governance fields state what this site has **verified**, not how the prose reads. `status` is pinned to that audit: every audited page has a row in `docs/registry.json` whose `proof` cites a `package@sha` and a finding, and `tests/Feature/DocsRegistryTest.php` asserts the row's `status` equals the page's. A package cannot certify a claim about this site's verification, so a package `docs/` file carries the seven keys in the first row and never carries `status`, `tracking_task`, or `editorial_status`.

`status` accepts only `implemented`, `partial`, and `planned`. A package's own readiness marker is not a status, and it cannot reach a published page: on a pull `docs:sync` writes this site's own `status` line back over whatever arrived, and refuses the page outright where this site has no such line to put back. A package page whose prose arrives here sheds that line instead of having it aliased into `status`, because a derived value is an unverified claim wearing an audited field's name. A page arriving from a package with no page on this site to pair it with is a refusal, not a default: someone who has checked the feature sets `status` and `tracking_task` by hand, and adds the `docs/nav.json` entry and the `docs/registry.json` row in the same commit.

The tool copies markdown byte for byte in both directions. It translates no field and renames nothing: it reads the frontmatter block to lift the three governance lines out on push and set each one back at the position this site had written it, which is what lets prose travel both ways while governance travels neither. A destination page the source lacks is reported as `keep` and stays exactly where it is, so an incremental sync is safe without `--page`; `--page` narrows what is copied, not what is protected.

Neither direction deletes a page as a matter of policy. A page is absent from a package because nobody wrote it there, which is not evidence that anyone deleted it — `docs/packages/core/authorization.md`, `docs/packages/sdk/onboard.md`, `docs/packages/sdk/tap.md`, and the six pages under `docs/packages/testing/` are authored on this site and are canonical here. Removing any page from `docs/packages/**` is a deliberate, separately committed, human decision.

This site owns a page's **identity** — that it exists, its slug, its place in `docs/nav.json`, and whether two overlapping pages merge. The package owns its **content**. Fixing prose is a package-repo change; splitting, merging, or renaming a page is a change here.

The frontmatter block is read on the way in for one more reason, and it is a refusal rather than a rewrite: an incoming page with no frontmatter, or missing any of the seven keys in the table above, is named and not copied. `--force` overrides that check and nothing else. A sync refuses before the byte it concerns for three other reasons too:

- the package checkout is not exactly its branch's upstream. A pull reads the working tree, so a checkout sitting behind its branch copies older prose over newer site pages and reports nothing odd. `git pull --ff-only` first.
- the destination tree is dirty, so a sync never buries uncommitted work of somebody else's.
- the docs checks disagree with what was written. A pull runs `DocsContentTest` and `DocsRegistryTest` after writing and before `--commit`, and puts each file back exactly as it was if they fail; a check that times out or dies counts as failing, not passing. `--skip-lint` skips them and says so in the output.

`push` names one package. A bare `docs:sync push` writes nowhere, because it would otherwise commit into six repositories that other people release from.

A pull across all six packages is not one transaction. Packages are applied in order, so a run that writes `core` and then refuses on `ui` leaves `core` applied — the error names what it already applied, and that is the whole record of it. Re-running after fixing the refused package re-applies nothing that already landed: a page that now matches its source is reported as kept, not copied again.

## Hub vs section content

- **Hub docs** explain workflows, architecture, and when to use a feature. Link to section docs for API reference.
- **Section docs** hold package-specific depth: configuration, methods, examples.
- Do not duplicate long reference material in both places.

## Voice

Write for **Laravel developers and teams** building production applications.

- **Clean** — short sentences, scannable headings
- **Confident** — state what Streams does directly
- **Smart** — assume Laravel competence; explain why patterns fit team workflows
- **Human** — plain language; address the reader as "you" or "your team"
- **Laravel-native** — link to Laravel docs for generic config/routing unless Streams adds something specific

Avoid: emoji in body copy, CMS-only positioning, feature lists without a concrete example, re-documenting Laravel basics.

## Messaging pillars

1. **For Laravel developers** — Composer, Artisan, config, optional Eloquent. Streams extends Laravel.
2. **For teams** — Stream JSON in `streams/` is reviewable configuration in git.
3. **Unified, not monolithic** — Require Core alone or compose Core + UI + API.
4. **Data-source agnostic** — Model once; store in files, databases, or APIs.
5. **Ship real products** — Admin panels, SaaS backends, CMS content, product dashboards.

## Visual (site)

- Black, white, and subtle grays only — no color accent
- CSS tokens in `resources/scss/_tokens.scss` (`--color-page`, `--color-text`, etc.)
- System font stack; documentation body ~65ch (`max-w-[42rem]`)
- Generous whitespace, minimal chrome
- Code blocks use monochrome Prism theme (`resources/scss/_prism.scss`)

## Documentation layout

- Shared shell: `resources/views/layouts/docs.blade.php` (left nav, article, sticky right TOC on `xl+`)
- Hub index: `layout: docs-hub` on `streams/data/pages/docs.html`
- Markdown articles: `resources/views/docs.blade.php` via `DocumentationMarkdown` helper
- Search: `⌘K` / `Ctrl+K` and topbar trigger; index at `/search/docs.json` (`DocsSearchIndex`)
- Sidebar IA: **Reference** (packages) first; **New here?** and **Guides** collapsed by default
