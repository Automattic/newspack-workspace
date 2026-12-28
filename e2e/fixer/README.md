# End-to-end fixer

When the nightly end-to-end build fails, this has Claude work out why and, when the specs are
out of date, fix them and open a draft pull request. A person reviews and merges it.

It runs as its own TeamCity build, since only TeamCity can reach the test site over SSH. It
uses the same site as the nightly, so the two must never run at once.

## What it does

`fixer.sh run --open-pr`, which does nothing while a pull request from the fixer is open:

1. Rebuilds the site and runs the suite, as the nightly does, up to the first phase with a
   failure. If nothing fails, it stops: the failure was a flake or has been fixed.
2. Has Claude diagnose the failures against the `release` branch, which is what the site runs.
   Only a `spec` verdict goes on. A `product` or `environment` verdict fails the build with the
   cause as its result, and changes nothing.
3. Refuses the fix if it touches anything but existing files in `e2e/tests/`, skips a test,
   changes a timeout, removes an assertion or contains a credential.
4. Rebuilds the site and runs the suite again with the fix. Specs that still fail go back to
   Claude, for up to three rounds (`FIXER_ROUNDS`).
5. Opens a draft pull request.

The checks run on a copy only the script can write, after everything of Claude's has been
stopped. The suite and the pull request use that same copy.

The guard cannot tell a corrected assertion from a weakened one. That is what the reviewer is
for.

`fixer.sh check` tests whether a machine can do all this, and changes nothing on the site. Run
it first on a new build agent.

## Credentials

Claude, and every spec it has edited, runs as a separate user (`e2e-agent`) that is given the
site's admin login, the sendbox secret and the AI key. The SSH, Stripe and GitHub credentials
stay with the script. The admin login is enough to run code on the test site, so keep nothing
of value there.

| Variable | For |
| --- | --- |
| `SITE_URL`, `ADMIN_USER`, `ADMIN_PASSWORD`, `E2E_EMAIL_SENDBOX_SECRET` | The test site, as in the nightly |
| `E2E_SSH_HOST`, `E2E_SSH_USER`, `E2E_SSH_USER_PASS`, `STRIPE_PUB_KEY`, `STRIPE_SECRET_KEY` | Provisioning, as in the nightly |
| `ANTHROPIC_API_KEY`, `ANTHROPIC_BASE_URL`, `ANTHROPIC_CUSTOM_HEADERS` | The AI API. The last two are for a proxy |
| `GITHUB_APP_ID`, `GITHUB_APP_PRIVATE_KEY` | Opening the pull request |

Set the last two rows on the fixer's build alone. On the project, the release-gate builds would
inherit them, and those run code from pull requests.

## The TeamCity build

- Source: `main`, never a pull request branch.
- Container: `node:22-bookworm`, as root. The script installs what else it needs.
- Trigger: when `Newspack_E2eTests` finishes on `main` and has failed.
- Limits: one build at a time, never alongside the nightly. Execution timeout 120 minutes.
- Artifacts: `/tmp/e2e-fixer/out`, which holds the summary, Claude's log and the patch.
