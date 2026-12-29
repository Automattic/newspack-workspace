# AI Agent Instructions

Guidance for AI coding agents working in this repository, and the single source of truth for conventions shared across Newspack repos. Tool-specific files (`CLAUDE.md`, `.github/copilot-instructions.md`) reference this file.

## Overview

newspack-workspace is the Newspack monorepo: every product plugin, theme and shared package in one repository, plus a Docker-based local dev environment (PHP/Apache/MariaDB).

It is a **pnpm workspace** (`plugins/*`, `themes/*`, `packages/*`) with one lockfile and hoisted dependencies. Because it is one repo, cross-plugin changes are one branch and one PR.

## Workspace layout

| Path | Contents | In-container path |
| --- | --- | --- |
| `plugins/<name>/` | 13 product plugins | `/newspack-plugins/` |
| `themes/<name>/` | `newspack-theme` (classic; style variations nested inside it) and `newspack-block-theme` (FSE) | `/newspack-themes/` |
| `packages/<name>/` | `scripts`, `components`, `colors`, `icons`, `motion`, and the private, never published `playground` and `ui-shadcn` — note the directories are unprefixed, the npm packages are `newspack-<name>` | – |
| `repos/plugins/<name>/`, `repos/themes/<name>/` | Checkouts that live outside the monorepo | `/newspack-repos` |
| `html/` | Main WordPress site | `/var/www/html` |
| `bin/` | Shell scripts | `/var/scripts/` |
| `config/` | Apache, PHP, MySQL config | – |

Each plugin/theme directory is standalone and can be zipped and installed on its own.

**`packages/ui-shadcn` feeds a website that is published by hand.** A pull request that touches that package, newspack-ui (`plugins/newspack-plugin/src/newspack-ui`), `packages/components`, `packages/colors` or `packages/motion` carries a republish note, and the site needs republishing once it merges. A pull request that adds, removes or changes a component in `packages/components` or newspack-ui also needs its page on that site, the Newspack Design System (https://npds.space.fast/), updated if it has one, or added if the site's rules call for one, and the site republished. See `packages/ui-shadcn/AGENTS.md`.

**`repos/`** holds private, customer-specific or licensed checkouts (e.g. `newspack-manager`). Drop a real directory in — no registration needed, `n` commands discover them by path — then `n restart`; `bin/link-repos.sh` symlinks them into the active site. If a name also exists in `plugins/`/`themes/`, the tracked copy wins. Contents are gitignored, and a symlink *inside* `repos/` pointing outside the workspace will dangle in the container.

### Plugins

| Plugin | Purpose |
| --- | --- |
| `newspack-plugin` | **Foundation.** Setup wizard, reader activation, donations, Data Events API, webhooks, content gating, the configuration managers other plugins consume, and the Donate, Checkout Button, Author and Iframe blocks with modal checkout. |
| `newspack-popups` | Campaigns/prompts; uses reader data from newspack-plugin for targeting |
| `newspack-newsletters` | Newsletter authoring and ESP integrations (Mailchimp, ActiveCampaign…) |
| `newspack-ads` | Google Ad Manager integration and ad placements |
| `newspack-network` | Multi-site Hub/Node sync, built on the Data Events API |
| `newspack-multibranded-site` | Multiple brands within one site |
| `newspack-listings` | Directories and listings |
| `newspack-sponsors` | Sponsored content and labelling |
| `newspack-story-budget` | Newsroom editorial planning |
| `newspack-content-blocks` | Content Loop and Carousel blocks; standalone, also used on WordPress.com |
| `republication-tracker-tool` | Tracks republished content |
| `super-cool-ad-inserter` | Programmatic ad insertion |
| `botcreds-agent-access` | Scoped application passwords and REST access controls for AI agents |

**`newspack-blocks` was retired after 4.38.x.** Its blocks moved to `newspack-content-blocks` (Content Loop and Carousel) and `newspack-plugin` (everything else). Block names, hooks, REST routes and CSS classes keep the `newspack-blocks` prefix, because published content and custom code depend on them: do not rename them.

**Not in this monorepo** (separate repos): `newspack-manager-admin` (hub UI on newspack.com) and `newspack-manager` (companion plugin on each managed site).

**"Reader Activation" (RAS) in code is "Audience Management" in the product.** They are the same feature. Public identifiers keep the code name, because sites, custom code and other plugins depend on them: `Newspack\Reader_Activation`, the `newspack_reader_activation_*` options and hooks, `window.newspackReaderActivation`, and the `reader-activation` paths. Use "Audience Management" in anything a publisher or reader sees. Code above the feature, such as the Audience wizard, may use the product name. Do not rename an identifier inside `Reader_Activation`, because that mixes the two names in one place. The wp-admin "Audience" menu is wider than the feature: it also holds Campaigns, Donations and Subscriptions.

Most cross-plugin coupling runs through `newspack-plugin`. Before changing something there, find its consumers — `grep -rn "Data_Events" plugins/` and similar. Read the class you intend to call rather than trusting a remembered signature; these APIs move.

## Conventions

**File structure**

```
<plugin-name>/
├── <plugin-name>.php      # Main plugin file with header and bootstrap
├── includes/              # PHP classes: class-<name>.php
├── src/                   # JavaScript/React source
├── dist/ or build/        # Compiled assets (gitignored)
├── composer.json
├── package.json
└── phpunit.xml
```

**Naming** — PHP classes `class-newspack-<feature>.php` holding `Newspack_<Feature>`; hooks and options `newspack_<plugin>_<name>`.

**Standards** — PHP: WordPress-Extra, WordPress-Docs, WordPress-VIP-Go; short array syntax allowed, Yoda conditions not required. JS/TS: ESLint; SCSS: Stylelint; both via `newspack-scripts`. Formatting uses the `wp-prettier` fork (WordPress style needs `parenSpacing`, e.g. `( value )`), pinned workspace-wide via a pnpm override, config at `packages/scripts/config/prettier.config.js`. See [docs/code-formatting.md](docs/code-formatting.md) for the editor settings that keep IDE formatting and CI lint in agreement.

**TypeScript** — every plugin, theme and package has its source in TypeScript, type-checked per unit by `typescript:check` with `allowJs:false`, so a new source file is `.ts`/`.tsx`, not `.js`. Test files stay `.js`. See [docs/typescript.md](docs/typescript.md) for the conventions, the parts deliberately left as JavaScript, and the `.git-blame-ignore-revs` that keeps blame off the conversion commits.

**Commits** — Conventional commits (`<type>(<scope>): <subject>`), enforced by commitlint. Subject on one line, max 72 chars, no body; `Co-Authored-By` trailers after a blank line. `feat` triggers a minor release and `fix` a patch release via semantic-release, so use those only for publisher-visible change; otherwise `chore`, `ci`, `docs`, `test`, `refactor`, `perf`, `build`, `style`, `revert`. Reference issue numbers in commits and PR descriptions.

**Never modify** changelog files, which CI generates. Do not hand-edit translation files either: every release attempts to regenerate all units' `.pot` (and the derived `.po`/`.mo`/`.json` where they exist) via `.github/scripts/update-translations.sh`. A unit that fails to regenerate keeps its committed files and the release continues, so a template can still lag; the failed units are named in the Slack message that stable and alpha releases post, and in the workflow log on every channel. Only a stable release on `release` commits the result, and only for the units it released. The `i18n` workflow (`workflow_dispatch`) runs the same script on demand and opens a PR when anything changed. Do not run the per-package generator that predates it (`republication-tracker-tool`'s `grunt i18n`); it produces different output, and will also rewrite text domains in any `vendor/` or test file carrying a gettext call.

**Lint and auto-fix PHP from the workspace root: `composer phpcs -- <path>` and `composer phpcbf -- <path>`.** This is the one exception to "everything goes through `n`", and it is what per-package CI runs. Do not use a package's own `lint:php` / `fix:php`: most are a bare `./vendor/bin/phpcs` or `phpcbf` with no path argument, and PHPCS walks *up* for its config, so they resolve the root `phpcs.xml`, whose `<file>` list is the whole monorepo. For `phpcs` that means a slow, noisy scan of everything; for **`phpcbf` it means rewriting files across the whole monorepo**. Behavior varies per package (`newspack-multibranded-site` ships a local ruleset that stays inside the package but differs from the one CI uses; `newspack-network` passes `.` and behaves correctly; two plugins have no such script at all), which is why the root command is the only one worth remembering.

The pre-commit hook and CI always use the root ruleset, whatever a package's local config says.

### Pre-commit hook

A husky hook runs `lint-staged` on every `git commit` (installed by `pnpm install` at the root). It **checks** staged files and **blocks the commit** on any linter failure; it does not auto-fix. ESLint warnings are non-blocking, but Stylelint and PHPCS exit non-zero on warnings too. Only `.scss` is linted, not `.css`.

- **Auto-fix** with the package's own script for JS and SCSS: `pnpm --filter <package> run fix:js` / `format:scss`. For PHP use `composer phpcbf -- <path>` from the root instead; the packages' `fix:php` scripts can rewrite files across the whole monorepo (see above).
- **Bypass** with `git commit --no-verify`, or `HUSKY=0` for one command or a whole shell. CI re-lints every PR, so skipping locally never lands unlinted code.
- **Shell scope** is staged `*.sh`, gated at `error` to match CI. ShellCheck is a system package rather than something `pnpm install` provides, so a checkout without it **skips** this check with a notice instead of failing — the only linter here that does. CI runs the same gate on every PR and additionally sweeps tracked extensionless shell scripts (`n`, `bin/newspack-manage-host`), which `lint-staged` cannot glob without matching every file in the repo — its config keys are micromatch patterns, so a path can be matched, but a shebang cannot. Config lives in `.shellcheckrc`, which leaves the local severity at `style` so editors still surface the warning-level findings the gate defers.
- **PHP scope** comes from `phpcs.xml`'s `<file>` elements, for both the hook and CI, so the hook never blocks a commit over a file CI would not lint. `bin/` is deliberately excluded: it is dev tooling, and the VIP standard's assumptions don't hold for CLI scripts.
- **Skipped during a merge.** Completing a merge stages the entire base integration, which no author wrote, so linting it would judge the merge against the base branch's lint debt. Rebase, cherry-pick and revert are not exempt.
- **Personal hooks** go in `.husky/pre-commit.local` — gitignored and per-checkout, so each worktree needs its own. Runs after the lint as a POSIX-`sh` snippet; exit non-zero to block.
- **`pnpm: command not found`** from a GUI git client means `pnpm` is not on its PATH; commit from a terminal.

Direct pushes to `main` are blocked.

## Key commands

Everything goes through the `n` script at the repository root. It is context-aware: run it from inside `plugins/<project>/`, `themes/<project>/`, `additional-sites-html/<site>/` or `manager-html/` and it targets that project or site, otherwise the main site. It works in interactive and non-interactive (CI, agent) contexts. `ncd <name>` jumps between projects (install with `n cd-install`).

```bash
n start                       # Start containers
n stop | n restart

n build [name]                # Build current project, or a named one ('newspack-' optional)
n ci-build [all]              # npm ci + build
n watch [name]                # Rebuild on change

n test-php [project] [--group X | --filter Y | --list-groups]
n test-js [project] [Jest args: a path, -t <name>, --maxWorkers=N…]

n composer [project] <args>   # Composer for the current or named project
n wp <command>                # WP-CLI (--allow-root added automatically)
n sh [env]                    # Shell into a container

n sites-add|sites-list|sites-drop <name>   # Extra sites at <name>.test, sharing the container
```

Run any command with `--help` for its full options.

**The build/test family takes an optional project name** (`newspack-` optional); without one, a command resolves the project from your cwd. For `test-php`, `test-js`, `composer` and `npm` the name must come first and match a project exactly. Anything else is forwarded to the tool, so `n test-php tests/test-foo.php` hands PHPUnit a path.

**`n test-js` runs about 4 Jest workers** unless you pass a worker option (`--maxWorkers`, `-w`, `--runInBand`, `-i`), because all containers share the Docker VM's memory. Pass a path to run only the matching tests.

**First-time setup**

```bash
cp default.env .env
./build-image.sh              # add --no-cache to pick up a PHP patch release
n start && n install
n ci-build all
n setup --yes                 # Bootstrap site with content and plugins
```

`n setup` resets the database and builds a working site: theme, plugins, posts, categories, homepage, users, menus. Add `--woocommerce` for donations/memberships/subscriptions and `--campaigns` for prompts (both off by default), or `--block-theme` for the FSE theme.

**`n wp` cannot take arguments containing spaces** — they get word-split. For SQL or `wp eval`, use `docker exec`:

```bash
docker exec newspack_dev sh -c "wp eval 'echo get_option(\"blogname\");' --allow-root"
```

The main container is `newspack_dev`; an isolated env is `newspack_env_<name>`, dashes replaced by underscores.

**`n test-php`** uses its own database (`wp_tests`, or `wp_tests_<env>` in an isolated env), separate from the site DB. All containers share one MariaDB server, so the per-env name is what stops concurrent test runs truncating each other's tables.

**`n test-php` and `n test-js` refuse to run from a git worktree when the container would read the project under test from a different checkout**, because the result would read as the branch's. The container reads your worktree's copy when an isolated env mounts that project from it, and when the worktree is itself the project's directory under `repos/`. `n` picks an env from your directory, and only for directories under `worktrees/` or `worktrees-repos/`, so run from inside the project's directory, and use the main checkout's `n`, not a worktree's copy. See `n env create --help` for mounting a worktree. `NEWSPACK_TEST_ROOT_OK=1` runs anyway; the summary's `code:` line then names the checkout that ran. `n composer` and `n npm` warn in the same situation instead of refusing, since acting on the main checkout's copy can be what you meant.

**Under a coding agent** (`CLAUDECODE`, `AI_AGENT` or `CODEX_SANDBOX` set), both print a short summary instead of the runner's output (`n test-js` on a `repos/` project keeps its full output): the branch and commit under test, a PASS, FAIL, NO TESTS RAN or NO REPORT verdict, and each failure's message and location. A run whose filter matches no test exits 1, so a mistyped filter cannot pass a chained command. Full output goes to `logs/test-php/` or `logs/test-js/` in the main checkout. PHPUnit's `--list-*`, `--help` and `--version` modes, Jest's `--listTests`, `--showConfig`, `--help` and `--version`, and a run with its own `--log-junit`, always print in full. `NEWSPACK_TEST_OUTPUT=full` restores the normal output, and `=compact` forces the summary.

**`n watch`** from inside a project runs that project's incremental webpack watcher — sub-second rebuilds, and the right choice when iterating on one thing. From the root with no argument it starts a global dispatcher that spawns a watcher lazily the first time you touch a unit, so only units you actually edit get one.

**End-to-end tests** live in [`e2e/`](e2e/), a self-contained npm project deliberately outside the pnpm workspace (it needs a live site, so per-package CI must not run it). It runs nightly on TeamCity against a staging site, and can run against a local env. See [`e2e/AGENTS.md`](e2e/AGENTS.md).

## Local environment

**Services** — `wordpress` (`newspack_dev`, Apache + PHP), `proxy` (`newspack_proxy`, Traefik, the only container that publishes ports 80 and 443), `db` (MariaDB 11.8.6), `mailpit` (http://localhost:8025), `adminer` (http://localhost:8088). Memcached object cache and Batcache page cache are enabled. Xdebug is on port 9003 with IDE key `DOCKERDEBUG`, mapping `/newspack-plugins/<project>` to `plugins/<project>`.

**`custom-redirects.php`**: when present in a site's root it runs before WordPress on every request, as in production. The env wires this via PHP's `auto_prepend_file` (`config/php.ini` → `bin/auto-prepend.php`) for `html/`, additional sites and each env's `html/`, for web requests and for `wp` run from the site root. Baked into the image, so it takes effect after `./build-image.sh`.

To customise the **main** stack without touching the tracked `docker-compose.yml`, create a gitignored `docker-compose.override.yml` at the root; `n start` merges it over the base stack. It does not apply to isolated envs, which layer their own generated files.

### Isolated environments

Each env is its own container, WordPress install and database, so branches run in parallel without interfering. Prefer one over the shared dev site for anything you intend to test or reproduce.

```bash
n env create <name> --worktree <repo>:<branch>   # repeatable; --domain, --up
n env up <name> [--build]     # or --all
n setup --env <name> --yes
n env down|destroy <name>
n env list [--porcelain]
n env which [name] [--porcelain]   # Env serving the current worktree
n env cleanup                 # Interactive bulk cleanup
n env cleanup --stale[=DAYS] [--yes]   # Only stopped envs: worktrees gone, PR merged, or unused; deletes only merged branches
```

- Reachable at `https://<name>.test` (mkcert HTTPS). One proxy container (`newspack_proxy`) listens on ports 80 and 443 for every site and routes by hostname, passing TLS through to the env, so any number of envs run next to the main site. An env needs only an `/etc/hosts` entry pointing at `127.0.0.1`; `./bin/setup-networking.sh` lets `n` add it without a password prompt.
- Own database (`wordpress_<name>`), own `WP_CACHE_KEY_SALT`, own `envs/<name>/html/`.
- Worktrees override individual plugins while the rest are shared. Monorepo worktrees live in `worktrees/<branch>/`; standalone `repos/` worktrees in `worktrees-repos/<name>/<branch>/`, mounted over just that path so other envs keep the base checkout. Destroying a monorepo worktree deletes its branch unless you pass `--keep-branch`; a `repos/` worktree keeps it.
- All env containers share the `newspack_envs` bridge network with their domain as a DNS alias, so they can reach each other (hub/node setups).
- `n env destroy` removes the container, DB, html dir, hosts entry and worktrees.

## Cross-plugin changes

One repository, so a cross-plugin change is one branch and one PR. Before changing shared code in `newspack-plugin`, find its consumers (`grep -rn "<hook or class>" plugins/`) — hooks, filters and direct calls all cross plugin boundaries. Build and test dependencies before dependents: `n build <plugin>`, then `n test-php` in each affected plugin.

## Pull requests

- **Squash merge** (`gh pr merge --squash`). The exception is branch promotions between `main`, `alpha` and `release`, which use merge commits to preserve history.
- **`hotfix/*` and `epic/*` branches don't release.** They remain valid branch names, but pushes to them no longer publish prerelease tags or builds; releases come only from `release` (stable) and `alpha`. To test a branch on a site, use the installable zip CI's `build-zips` job attaches to every commit.
- **Never push, merge, mark a PR ready, or tag a reviewer unless asked.**
- **Self-review before handoff.** A PR stays in draft until a self-review clears its blocking issues. Run as many rounds as that takes, using `/newspack:self-review` where the Newspack devkit is installed. Then post one short PR comment summarizing what the rounds changed and any feedback you declined.
- **Copilot review is optional.** A self-review can replace it, or the two can run together. If you request one, request it once.
- **Ask for a human review on purpose.** Most PRs merge after a clean self-review, plus QA by the reporter when the PR fixes a bug or feature request from Support or Design. Request one for a large, high-impact, or risky change, or when a teammate's opinion would help. Ask in a PR comment that tags the reviewer or `@Automattic/newspack-product`. Say what you want checked that a self-review couldn't cover: the approach, a flow to test, or specific code.
- **PR bodies follow [the repository template](.github/PULL_REQUEST_TEMPLATE.md).** `gh pr create --body`/`--body-file` bypasses GitHub's automatic template application, so compose the body into the template's sections yourself, and follow the template's instruction comments without including them.

## External tools

- **Linear** — use the MCP tools. Creating or updating issues and comments requires explicit user confirmation.
- **GitHub** — use the `gh` CLI.
