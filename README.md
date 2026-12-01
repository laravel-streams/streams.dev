## Streams.dev

Streams is a modular ecosystem of Laravel packages (Core, UI, API, SDK) for building configurable, data-driven web applications and control panels.

This repository is the **Streams developer platform** and the **canonical documentation site** for the ecosystem.

### Get started

Requirements:

- PHP 8.2 or newer (production runs 8.2.4; day-to-day development is on 8.4), with the extensions [Laravel 12 needs](https://laravel.com/docs/12.x/deployment#server-requirements)
- Composer 2
- Node.js 20.19+ or 22.12+ with npm
- Git (Composer clones the Streams packages from GitHub)

No database is needed to run the site. The content lives in flat files.

```bash
git clone https://github.com/laravel-streams/streams.dev.git
cd streams.dev
composer install
cp .env.example .env
php artisan key:generate
npm install
composer dev
```

Then open http://127.0.0.1:8427.

`composer dev` runs three processes through `concurrently`: `php artisan serve` on 127.0.0.1:8427, `php artisan pail` (a live tail of the application log), and the Vite dev server (with HMR) on 127.0.0.1:5427. Both ports are strict, so a clash fails loudly instead of drifting to another port. For a production-style build, run `npm run build`; the built assets in `public/build` are committed.

Run the tests with `php artisan test` (PHP) and `npm run test:js` (JavaScript).

Working in Cursor or another coding agent? Start with [AGENTS.md](AGENTS.md). It has the repository map, the commands, and a guided tour you can ask the agent to walk you through.

#### Where the Streams packages come from

`composer.json` installs `streams/core`, `streams/ui`, and `streams/sdk` straight from their GitHub repositories (`vcs` repositories with `no-api`, so no GitHub token is needed):

| Package | Branch | Constraint |
|---------|--------|------------|
| `streams/core` | `rc/prep` | `dev-rc/prep as 2.0.x-dev` |
| `streams/ui` | `1.0` | `1.0.x-dev` |
| `streams/sdk` (dev) | `sdk/rc` | `dev-sdk/rc as 1.0.x-dev` |

They install as git clones under `vendor/streams/`, so you can read their history. `config.platform.php` is pinned to 8.2.4 (the production PHP) so the lock only holds versions that run there.

#### Working on the packages locally

If you keep package checkouts next to this repository, symlink them in without touching `composer.json`:

```bash
composer local                       # symlink ../_packages/streams-* and update streams/*
composer local -- --rc=core,sdk      # link those packages from ../_rc/streams-* instead
```

`composer local` runs `scripts/composer-local.php --update`. The script looks for `../_packages/streams-<name>`, then `../streams-<name>`, or a path in `STREAMS_<NAME>_PATH` (for example `STREAMS_CORE_PATH=../streams-core`). `../_rc/streams-<name>` is used only with `--rc` / `--rc=<names>` or `STREAMS_LOCAL_RC`, and the script warns when a checkout lacks the branch `composer.json` asks for. It puts those checkouts in front of the GitHub repositories as symlinked path repositories and writes its own `composer.local.lock`, so `composer.lock` stays as committed. Run a plain `composer install` to go back to the GitHub packages.

### Packages

- **Streams Core** — domain-driven, JSON-configured streams and field types
- **Streams UI** — control panel, forms, tables, and pages
- **Streams API** — REST layer for stream data
- **Streams SDK** — development workflow and automation
- **Streams Testing** — test helpers for Streams packages

### Documentation

All public docs live as flat files under `streams/data/` and are served by URL:

| Section | Path |
|---------|------|
| Hub guides | `/docs/{slug}` → `streams/data/docs/` |
| Package reference | `/docs/{package}/{slug}` → `docs/packages/{package}/` |

Package pages (Core, UI, API, SDK, Testing, Client) are the same kind of folder, and their prose belongs to the package: `php artisan docs:sync pull {name}` copies it into `docs/packages/{name}/`, and `docs:sync push {name}` sends it back when this site is the one that edited it. A sync names one package, refuses a checkout that is not exactly its branch's upstream, never deletes a page, and runs the docs checks after a pull before it will commit. Headings in the sidebar are `docs/nav.json`.

See [STYLE.md](STYLE.md) for voice, frontmatter, and content boundaries.

### Branches and deploys

Work happens on short-lived feature branches off `master`; open a pull request into `master` and merge it when it is ready. `master` is what runs on streams.dev and is GitHub's default branch. Deploy with `envoy run deploy` (see [AGENTS.md](AGENTS.md#deploying)), which fast-forwards the server to `master`. There are no other long-lived branches.

Keep deployment settings in the deploying checkout's **gitignored `.env`**. This is the permanent home for `DEPLOY_*`; no separate deployment env file is needed. Add the deployment section from `.env.example` to an existing `.env` without replacing the application's settings, then fill in `DEPLOY_SERVER` (SSH target), `DEPLOY_REPOSITORY` (Git URL), and `DEPLOY_PATH` (absolute remote application path). Set `DEPLOY_HEALTH_CHECK` to the site's health URL to verify the deployment. Optional binary and branch overrides are described in `.env.example`.

From that checkout, run `envoy run deploy` after the maintainer authorizes deployment. Envoy loads `.env` relative to `Envoy.blade.php` automatically, so there is no need to export or pass `DEPLOY_*` by hand. It stops before connecting if a required setting is missing or empty. Process environment settings take precedence over the file; remove stale exports if they override your saved settings. `envoy run rollback` reads the same settings and restores the previous remote checkout.

Keep real values local, including webhook URLs; commit only empty placeholders or public defaults in `.env.example`. A new deploying checkout needs its own populated `.env` and SSH access. The production application's `.env` is a separate file and does not configure Envoy on your machine.

### Contributing to docs

1. Edit hub guides in `streams/data/docs/`. Edit package reference in `docs/packages/{name}/`, then `php artisan docs:sync push {name}` to copy it into that package's checkout.
2. Follow frontmatter conventions in `STYLE.md`. Package sidebar headings live in `docs/nav.json`.
3. Hub pages link to package docs; avoid duplicating reference material.

Browse `/docs` for documentation and `/addons` for the package catalog.
