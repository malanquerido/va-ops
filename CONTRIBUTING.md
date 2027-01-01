# Contributing to ACARS & OPS

Agree on the scope of substantial changes in an issue or directly with the repository owner before implementation. Describe the affected feature, the expected behavior and any relevant airline configuration using fictional data. Keep each contribution focused and coordinate overlapping work before changing the same files or interfaces.

## Local setup

1. Install PHP 8.2 or newer with the `curl`, `sqlite3` and `sodium` extensions, and a Node.js version that supports `node --test`.
2. Follow the [Quick Setup Guide](docs/quick-setup.md) for a local installation. Use separate credentials and test stations when exercising live integrations.
3. Keep `.env`, runtime files in `data/` and `sessions/`, and ACME challenge files out of commits. The two runtime directories contain only `.gitkeep` in Git. Use fictional callsigns and message content in examples and tests.

## Checks

Run `python3 .github/quality/check-doc-links.py` after documentation edits. The check validates repository-relative Markdown paths, images and heading fragments. Use descriptive, short headings, and update links when changing a heading.

```sh
php tests/regression.php
node --test tests/ops-actions.test.js
php cli.php check
```

Run `bash tests/web.sh` to check request handling, sessions, response headers and rate limits. With Apache 2.4 and OpenSSL installed, run `bash tests/apache.sh` to check both document roots. These tests use temporary directories and loopback ports 18481–18484.

The regression suites run offline. The configuration check reads your local `.env` and initializes SQLite. Run `php cli.php smoke` against a configured environment when you need to verify provider connectivity.

### Static analysis

Use PHPStan 2.1.33 on your PATH and Node.js 24 with npm. From the repository root, run

```sh
npm ci --prefix .github/quality --ignore-scripts
bash .github/quality/check.sh
```

PHPStan targets PHP 8.2. ESLint checks the browser scripts and Node tests. The baselines in `.github/quality/` record existing findings. Fix new findings and remove obsolete exceptions when touching affected code. Avoid regenerating the baselines to make CI pass.

## Working on OPS

Keep `httpdocs/index.php` as the entry point. Register new PHP modules in `src/Runtime.php`. The lightweight `ops-bootstrap` group must render maintenance responses without the database or integrations.

Keep session and CSRF checks in `OpsAuthorization.php`. Route requests through `OpsRequest.php` or `OpsSettingsRequest.php`. Put view-specific HTML in the corresponding `Ops*View.php` file and shared dashboard controls in `OpsDashboard.php`. Preserve the linked footer credit in `OpsPage.php`.

## Adding pilot commands

Register commands in `Settings::TELEX_REPLIES` and handle them through `Requests::receive()`, `reply()` and `sendReplies()`. This applies the shared message limits and a 120-second cooldown per command and callsign. Keep provider lookups after the limit checks. [Message limits](docs/technical-documentation.md#incoming-message-limits)

Normalize aliases and arguments before claiming a command. Only vary the cooldown by a validated argument when distinct requests need independent replies. Keep message text out of cache keys and logs. Cover duplicates, legitimate changes and expiry in `tests/security.php`.

## Adding a migration

- Increment the affected target in `src/Schema.php` by one. App build numbers and SQLite versions advance independently.
- Add a single numbered PHP file such as `migrations/acars/003_example.php`. Leave released files unchanged. Each file returns a static closure taking a SQLite3 connection.
- Only change data and schema through that connection. The runner owns transactions and `PRAGMA user_version`. Avoid external side effects. Checks also build a pristine reference schema in memory to validate required columns.
- Keep upgrades compatible with older data, including installations that skip app releases. Add a regression fixture for data preservation, failure and retry. Test fresh installation and upgrades on supported PHP versions.

## Pull requests

Create a feature branch from `develop` and open a pull request into `develop` with a short summary and the checks you ran. Include screenshots for layout changes where useful. Discuss changes to the settings database schema with the repository owner before implementation. Update the relevant pilot, dispatcher, automation, admin, setup or technical guide and keep the README overview current. Keep website-only tutorials in `knowledge-base/`. Reuse shared code and document constraints in the code where they matter.

You retain ownership of your contribution. The [Contributor Agreement](CONTRIBUTOR_AGREEMENT.md) allows the maintainer to sublicense it under different terms, including commercial terms. Each contributor must accept version 1.0 on the pull request. The author can check the agreement box. Additional contributors should post their own acceptance in a comment. Bug reports and feature suggestions that provide no material for inclusion can be submitted without this step.

Run the local checks before publishing your changes. The GitHub **Merge checks** job must pass. The repository owner gives final approval for merging each pull request. Use `develop` for integration testing. After testing, propose a release from `develop` to `main` by pull request. Keep `main` stable. Direct pushes to `main` require explicit approval for that change.

## Releases

Record user-facing changes under the upcoming release heading in [CHANGELOG.md](CHANGELOG.md), marked `(Unreleased)`, for example `## v1.0.2 (Unreleased)`. Use **New**, **Changed**, **Removed** and **Fixed** as applicable. Contributors can propose a release type in their pull request. The repository owner decides the final classification and which release includes the change.

| Release type | Example | Scope |
| --- | --- | --- |
| Initial | `v1.0.0` | First public release. |
| Hotfix | `v1.0.0-1` | Urgent fix for an existing release. Increment the suffix for further fixes to that version. |
| Dot | `v1.0.1` | Smaller fixes or improvements. |
| Minor | `v1.1.0` | New features or functions. |
| Major | `v2.0.0` | A substantial UI redesign or rewrite. |

Hotfixes are stable releases in this project. Tools that apply Semantic Versioning can interpret the hyphen suffix as a prerelease and sort it before the base version.

For a release, finalize the changelog entries and remove `(Unreleased)` from the heading so it matches the tag, for example `## v1.0.2`. Set the same version in `VERSION` and in the first comment of `httpdocs/widgets/events.js` and `httpdocs/widgets/flights.js`. After **Merge checks** pass on `main`, the repository owner runs **Actions → Publish Release** on `main`. Clear **Latest** when publishing a fix for an older release. The workflow reads the tag from `VERSION`, verifies the archive, creates the tag on the checked commit if needed, and publishes the matching changelog section with the ZIP. An existing tag must point to the same commit; never move published tags. Use a new version for follow-up changes. Only the repository owner can execute the release jobs, including reruns; restrict repository write access to prevent others modifying the workflow or publishing outside it.
