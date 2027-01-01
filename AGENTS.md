# Working on ACARS & OPS

ACARS & OPS runs on shared hosting with PHP 8.2, SQLite, plain JavaScript and CSS. Keep it portable across virtual airlines. Reuse existing code and avoid new runtime dependencies.

## Contributing

- Check the branch and working tree first. Preserve existing edits and keep commits focused. Follow [CONTRIBUTING.md](CONTRIBUTING.md#pull-requests) for branches, reviews and approvals.
- Agree on substantial changes before implementation. Verify that Git uses the intended contributor identity. Obtain authorization before pushing, merging, tagging or publishing.
- Write public documentation in concise English. Keep the overview in [README.md](README.md) and route readers to the role-based guides, Quick Setup Guide and Technical Documentation. Keep product guides in `docs/` and website-only tutorials in `knowledge-base/`; use concise, stable Markdown headings and link to the leading description rather than duplicating it. Keep development guidance here or in [CONTRIBUTING.md](CONTRIBUTING.md). Keep personal instructions and deployment-specific details outside the repository.
- Record user-facing changes under the upcoming version marked `(Unreleased)` in [CHANGELOG.md](CHANGELOG.md). Use short bullets with a bold topic and one clear outcome. Put required upgrade steps first and link to detailed instructions.

## Releases

- Follow [the release guide](CONTRIBUTING.md#releases). Test builds with a letter suffix skip tagging and publication.
- Finalize the changelog heading, `VERSION` and both widget headers before the release PR. Prefer one squash commit per release on `main`. Wait for **Merge checks** and owner approval.
- Verify the merged commit and checks before running **Publish Release** on `main`. The owner-only workflow derives the tag from `VERSION` and creates it after package verification. Verify the ZIP, embedded commit ID, notes and Latest status. Keep published tags fixed.
- Compare branch contents and history after a squash merge. Preserve new development work. Obtain explicit approval before rewriting history and back up affected refs first. Report push, CI, publication and deployment status separately.

## Configuration and deployment

- Keep live credentials and organization-specific settings in the local `.env`. Keep the section order and comments aligned across `.env`, `.env.example` and the [configuration reference](docs/configuration.md#environment-variables). Explain required and optional settings with public-safe examples.
- Keep deployment configuration and access lists in `.env`. Manage personal preferences, aircraft eligibility, automatic TELEX options and templates in OPS. Enforce admin permissions on the server.
- Keep authorization, CSRF checks, validation and delivery rules on the server. Treat browser input as untrusted. Keep public widget feeds limited to explicitly published fields and presentation in the embedding site's CSS.
- Keep real credentials, production URLs, logs, database contents, session files and production examples with identifying details out of Git and public artifacts. Track only placeholders in `data/` and `sessions/`. Keep the server’s `.well-known/` outside deployment artifacts.
- Serve `httpdocs/` as the document root. Schedule `cron.php` as a PHP script once per minute without arguments. Keep diagnostics in `cli.php`. Follow the [deployment guide](docs/deployment.md) so updates preserve runtime files and work without hosting-specific post-deploy hooks.
- A deployed `.maintenance` marker triggers the target environment’s smoke checks on the next cron run. The worker clears it on success and keeps it on failure. `MAINTENANCE=1` deliberately pauses both processing and the deployment smoke checks.
- Preserve installed data across upgrades. Follow [SQLite upgrades and recovery](docs/database-upgrades.md). Add ordered migrations under `migrations/`, update `Schema::TARGETS` and test both fresh installations and upgrades. Get owner approval before any `settings.sqlite3` schema change.
- Keep `httpdocs/index.php` as the entry point. Register modules in `src/Runtime.php` and keep maintenance boot independent of providers and databases. Follow [the OPS architecture guide](CONTRIBUTING.md#working-on-ops) and retain the linked footer credit.
- Limit CPU and memory use in the scheduled worker. Reuse cached feeds, index candidates and bound provider calls. Avoid per-flight polling and unbounded position histories. Keep external requests off the initial FLT INFO rendering path.

## Behavior to preserve

- Read [flight matching](docs/flight-matching.md) before changing flight identity, previews, diversions or routing. A callsign can be reused. Keep message history tied to the confirmed flight. A provisional display link alone cannot authorize delivery.
- Keep estimates and time selection in `FlightForecast` and `FlightTimes`. Follow [the time and connection rules](docs/technical-documentation.md#flight-times-and-forecasts). `ARRINFO` uses ELDT for cockpit ETA and `CONX` uses EIBT.
- Follow [the pilot command guide](CONTRIBUTING.md#adding-pilot-commands) for every new command. Preserve shared limits, cooldowns, opt-outs and the need for fresh contact after landing.
- Match company callsigns by configured prefix. Station overrides apply to sending and receiving. Configured OPS ground stations must have 3–6 characters; aircraft callsigns use their separate validation rules. Optional integrations stay disabled when their required configuration is absent.
- Refresh live feeds in the worker. Use freshness rules for dashboard **Unknown** states and retain the last successful long-lived catalogue until a replacement is available. Report outages at onset, hourly while ongoing, and on recovery through cron output.
- Send manual **Send** and **Resend** requests immediately. The worker handles automatic notifications and pilot-command replies. Use the existing Hoppie reachability checks before sending. Route departure and arrival runway parsing through general ATIS rules.
- Use uppercase **OPS**, **ACARS** and **TELEX** in English UI copy. Format pilot TELEX commands as inline code in Markdown, including in tables and headings; leave network names unformatted when referring to the networks. In automated TELEX, enclose referenced pilot commands (including arguments) in asterisks, but leave the `HELP` command list and references to message types (including headings) unmarked. Keep the shared TELEX framing and manual length limits. Preserve original message formatting in expanded views, history and resends.
- Keep ordinary controls aligned to the shared input height. Use compact, labelled icons for view controls and destructive actions, with confirmation before deleting a message from the log. Preserve keyboard access, visible focus, selectable message text and narrow-screen layouts. Keep controls pending during requests and use shared success and error feedback.

## Verification

- Extend existing scenarios and reuse fixtures before adding new tests. Prefer table-driven cases for repeated behavior and protect security, data integrity and meaningful edge cases. Verify small copy and CSS changes in the existing UI checks instead of creating standalone tests.
- Run `php tests/regression.php`, `node --test tests/ops-actions.test.js` and syntax checks on changed PHP and JavaScript before an approved push. See [the checks guide](CONTRIBUTING.md#checks) for web, Apache, PHPStan and ESLint checks. CI covers PHP 8.2 and 8.5. Report any checks skipped.
- Use `php cli.php check` to validate configuration and initialize SQLite. Use `php cli.php smoke` on a configured deployment to run regression checks and verify provider connectivity.
- For UI changes, check the normal signed-in workflow and a narrow mobile viewport, around 390 px wide. Exercise pending, success and error behavior when the change involves a request. Report what you verified and any checks still pending.
