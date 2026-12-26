# Newspack end-to-end testing

## Setup

### Local setup & testing

Will need a local test site – set it up with [`newspack-docker`](https://github.com/Automattic/newspack-docker) by running `n sites-add e2e`. This will create a local `https://e2e.local` site. The provisioning script (`site-setup.sh`) ships in this repo, but the site must have the Newspack plugins the suite activates installed (`newspack-plugin`, `newspack-content-blocks`, `newspack-popups`, `newspack-ads`, `newspack-newsletters`, `newspack-manager`) and, for the `@with-woo` tests, the WooCommerce stack (`woocommerce`, `woocommerce-subscriptions`, `woocommerce-gateway-stripe`, `woocommerce-memberships`, `woocommerce-name-your-price`).

1. One-time setup (unless the files mentioned below are updated)
   - create an `.env` file (see `.env-sample`).
   - set up payments - see "Payments" section below

   Provisioning deploys `e2e-plugin.php` onto the site from this repo on every run,
   so there is no separate step to install it (and no stale copy to keep in sync).
2. Testing
   - run `npm run test:setup` for a full run that provisions the site before each phase
   - run `npm t` to run the specs against the site's current state (no provisioning)
   - run `npm run test:ui` for a test run with UI
   - run `npm run codegen -- <site-url>` for a test code generation UI

### CI testing

The suite runs nightly (~07:00 UTC) on TeamCity, project `Newspack_E2ETests`,
against Atomic staging sites. The build definitions live in TeamCity settings, not
in this repo; each config's steps are: install dependencies, write a `.env`, then
run its slice script (the setup projects provision the site over SSH).

The full suite (every phase, both viewports) runs well over TeamCity's 20-minute
per-build execution timeout, so it is split into parallel build configs, one per
phase/viewport slice (`npm run test:vanilla:desktop` / `:vanilla:mobile` /
`:woo:desktop` / `:woo:mobile` / `:ac:desktop` / `:ac:mobile`). Each provisions its
own site from scratch, so they must each target a **different** site (a shared
site's reset would clobber a parallel slice). The Access-Control specs run in their
own `ac` phase (tagged `@access-control`, not `@vanilla`/`@with-woo`), so an AC
regression can't fail a base or woo build. See `AGENTS.md` → "Sliced into parallel
build configs".

That staging site is pinned to the **stable release** channel, and provisioning
rebuilds against the plugin version installed there – not the version the specs
were merged with. Write specs against the release-channel UI: a spec that drives
UI which only exists in `alpha`/`main` will fail nightly until that feature ships
to stable. Don't work around that with channel branching or skips – hold coverage
for alpha-only UI until it reaches release. See `AGENTS.md` → "Site setup model"
for details.

[Credentials for the Atomic site used for the e2e testing.](https://mc.a8c.com/secret-store/?secret_id=12168)

The build is parameterised by these variables (set in TeamCity, not committed):

1. `E2E_SITE_URL`, `E2E_WP_USERNAME`, `E2E_WP_PASSWORD` – the target site and its
   admin login. These are written into `.env` as `SITE_URL`, `ADMIN_USER` and
   `ADMIN_PASSWORD`. Provisioning reinstalls WordPress with these credentials, so
   they define the admin login (there is no captured password to match).
2. `E2E_SSH_HOST`, `E2E_SSH_USER`, `E2E_SSH_USER_PASS` – SSH
   access to the site, read by `setupSite` (`tests/site-setup.ts`) to run the
   provisioning script remotely. Optionally `E2E_REMOTE_WP_PATH` (defaults to
   `htdocs`). Password auth uses `sshpass`, which must be on the agent's PATH.
3. `STRIPE_PUB_KEY`, `STRIPE_SECRET_KEY` – Stripe test-mode keys (TeamCity env
   variables). `setupSite` forwards them to the remote provisioning, which applies
   them to the WooCommerce Stripe gateway so the `@with-woo` donation test can
   complete. See also the "Payments" section below.
4. `E2E_EMAIL_SENDBOX_SECRET` – shared secret gating the `/_email` sendbox, which
   exposes captured reader emails (password-reset and verification links).
   **Required for any non-local target**: provisioning hard-errors as a precondition
   (before rebuilding the site) rather than serve the sendbox with a guessable
   default. `setupSite` forwards it to the remote provisioning, which writes the
   `NEWSPACK_E2E_SENDBOX_SECRET` wp-config constant, and the suite sends it as a
   request header when reading the sendbox. Local runs fall back to a committed dev
   default, so this is unset for local development. Generate a strong value
   (`openssl rand -hex 32`) and treat it as a credential.

### Payments

1. Configure the Stripe gateway to use the WC Connect Stripe gateway version (*not* the "Legacy checkout experience").
1. Make sure Stripe "Link by Stripe" express checkout (in "Payment Methods") is disabled

## How provisioning works

With `npm run test:setup` (`USE_SETUP=true`) the runner rebuilds the site from
scratch before each phase instead of restoring a saved fixture: a **vanilla**
Newspack site for the `@vanilla` tests, then the same site re-provisioned **with
WooCommerce** for the `@with-woo` tests. Because the site is rebuilt against the
currently installed plugin code every run, there is no fixture to drift out of date.

The provisioning entry point is `e2e-setup.sh`, which runs the generic
`site-setup.sh` bootstrap (both ship in this repo) and layers e2e-specific config.
`setupSite` (`tests/site-setup.ts`) copies `site-setup.sh` onto the target and runs
`e2e-setup.sh` against it (local `docker exec`, or SSH on CI). See `AGENTS.md` for
the full model.

Because both states run in one pass, the tests run in a fixed order. The
dependency chain in `playwright.config.ts` is a bit involved, but the order is:
```
USE_SETUP is TRUE (with workers: 1):

🔧 SETUP PHASE
┌─────────────────┐
│  setup-vanilla  │  (provisions a vanilla site)
└─────────┬───────┘
          │
🧪 VANILLA TESTS PHASE
          ▼
┌─────────────────┐
│ Vanilla Desktop │  (@vanilla tests)
│     Chrome      │
└─────────┬───────┘
          │
          ▼
┌─────────────────┐
│ Vanilla Mobile  │  (@vanilla tests)
│     Chrome      │  ← LAST @vanilla test
└─────────┬───────┘
          │
🔧 WOO SETUP PHASE
          ▼
┌─────────────────┐
│ setup-with-woo  │  (re-provisions with WooCommerce)
└─────────┬───────┘
          │
🧪 WOO TESTS PHASE
          ▼
┌─────────────────┐
│ With Woo Desktop│  (@with-woo tests. Depends on setup-with-woo that in turn depends on Vanilla in Mobile Chrome to finish)
│     Chrome      │
└─────────┬───────┘
          │
          ▼
┌─────────────────┐
│ With Woo Mobile │  (@with-woo tests)
│     Chrome      │  ← LAST @with-woo test
└─────────┬───────┘
          │
🔒 ACCESS-CONTROL TESTS PHASE
          ▼           (reuses the woo-provisioned site; gates need WooCommerce)
┌─────────────────┐
│  Access Control │  (@access-control tests: content gates, paywalls,
│  Desktop → Mob. │   premium newsletters)
└─────────────────┘
```

A sliced `ac` build instead provisions its own site with `setup-with-woo` first,
then runs the `@access-control` specs against it.

## Writing tests

Tests can be written by hand in the `tests` directory, or with the help of Playwright codegen. To use the latter option, run `npm run codegen -- <site-url>`. When you're done, copy and paste the code to `tests/<test-name>.spec.js`, adjust, and submit the changes in a PR.

Tag tests `@vanilla` or `@with-woo` so they run in the matching phase. If a test
needs a particular fixture (a page, product, user, …), have `e2e-setup.sh` (or the
underlying `site-setup.sh`) create it, so it's rebuilt on every run.

### Content gating (Access Control)

Provisioning defines `NEWSPACK_CONTENT_GATES` in wp-config, enabling the
Audience > Access control wizard and its front-end enforcement, which
`content-gating.spec.ts` and `premium-newsletters.spec.ts` cover. In the
`--woo` phase, `e2e-setup.sh` deactivates `woocommerce-memberships` after the
generic bootstrap: Access Control defers to Memberships whenever that plugin
is active, so leaving it on would make the first-party gating inert (this also
matches the target state of migrated Newspack sites).

## Provisioning the test site manually

`e2e-setup.sh` and `site-setup.sh` can be run by hand. Copy them, plus
`e2e-plugin.php`, into the site's WordPress root (they must sit together so
`e2e-setup.sh` finds `site-setup.sh` and `e2e-plugin.php` next to it), then,
inside the local Docker container:
```
docker cp site-setup.sh  <container>:/var/www/html/
docker cp e2e-setup.sh   <container>:/var/www/html/
docker cp e2e-plugin.php <container>:/var/www/html/
docker exec -i <container> bash /var/www/html/e2e-setup.sh --woo --allow-root \
  --url <site-url> --admin-user admin --admin-password password
```
Use `--no-woo` for the vanilla state. For the Stripe gateway (needed by
`@with-woo` checkout tests such as `donations.spec.ts`) provide the test keys via
`.env` or the environment:
```
STRIPE_PUB_KEY=<the-pub-key>
STRIPE_SECRET_KEY=<the-secret-key>
```
Without them the Stripe gateway is left unconfigured. Tests that only exercise the
reader/account flow (e.g. `reader-registration.spec.ts`) do not need them.
