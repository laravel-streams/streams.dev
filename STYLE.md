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

Package reference is written in the package repository and published here. Which side owns which field follows one question: who can say it is false.

- **The package** owns page prose and the seven descriptive keys — `title`, `nav_title`, `description`, `section`, `package`, `order`, `tags`. Their truth-maker is the package's own code, so they travel with the prose.
- **This site** owns `status`, `tracking_task` and `editorial_status`. They record what the registry audit in `docs/REGISTRY.md` has verified, so a page arriving from a package is not evidence about them and a sync neither demands nor honours them.

`php artisan docs:sync pull {name}` copies prose in and puts this site's three lines back at the positions this site had them; `docs:sync push {name}` removes those three lines before prose lands in the package. Nothing else is rewritten: quoting, key order, comments and body prose move byte for byte. Where this site holds no value to restore — a page it has never published — the sync refuses and names the page, because inventing a `status` there is the failure this split exists to prevent.

A sync also refuses before it writes anything, rather than after:

- the package checkout is not exactly its branch's upstream. A pull reads the working tree, so a checkout sitting behind its branch copies older prose over newer site pages and reports nothing odd. `git pull --ff-only` first.
- the destination tree is dirty.
- an incoming page is missing any of the seven descriptive keys. Every offender is named in one pass; `--force` copies them anyway and affects nothing else.
- the docs checks disagree with what was written. A pull runs `DocsContentTest` and `DocsRegistryTest` after writing and before `--commit`, and puts each file back exactly as it was if they fail. A check that times out or dies counts as failing, not passing. `--skip-lint` skips them and says so in the output.

A sync never deletes a page in either direction. A page present on one side and missing from the other means nobody wrote it there, which is not evidence that anyone meant to remove it. `push` names one package; a bare `docs:sync push` writes nowhere, because it would otherwise commit into six repositories that other people release from.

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
