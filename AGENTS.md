# Working on ACARS & OPS

ACARS & OPS is a PHP application for virtual airlines. Keep it portable across airlines and hosting environments. Reuse existing code and keep the frontend in plain JavaScript and CSS unless a change has a clear need for an additional dependency.

## Collaboration and GitHub

- Check the current branch and working tree before changing or staging files. Preserve existing edits and stage only the scope authorized for the current push.
- Start feature branches from `develop` and target `develop` for MQT testing. A push request applies to the current development branch. Promote tested changes to `main` only with explicit owner approval.
- Treat discussion and design questions as requests for input. Start implementation when asked to proceed, and resolve routine, reversible details within that scope.
- Follow [CONTRIBUTING.md](CONTRIBUTING.md) for branches and pull requests. The repository owner has final approval for each PR merge. Wait for authorization before pushing, merging, tagging or publishing. A direct push to `main` requires the owner's approval for that change.
- Check the GitHub Actions **Merge checks** result before merging. Report the resulting commit or PR and distinguish a successful push from completed checks and a verified deployment.
- Keep user-facing changes under the upcoming release heading in [CHANGELOG.md](CHANGELOG.md), marked `(Unreleased)`, for example `## v1.0.2 (Unreleased)`. Use **New**, **Changed**, **Removed** and **Fixed** as applicable.
- Start releases at `v1.0.0`. Use `v1.0.0-1` for the first hotfix to `v1.0.0`, `v1.0.1` for a dot release with smaller changes, `v1.1.0` for a minor release with new features, and `v2.0.0` for a major UI redesign or rewrite. Contributors can propose a release type. The repository owner decides how to classify and schedule changes.
- Use a lowercase letter directly after the version for commit builds. For example, `v1.0.2a` is the first test or beta build for `v1.0.2`, followed by `v1.0.2b` if needed. These builds deploy automatically only to MQT. Keep their changelog entries under the upcoming release's draft heading and skip release tags, ZIP publication, and the **Publish Release** workflow. Hyphenated numbers such as `v1.0.2-1` and `v1.0.2-2` designate official hotfix releases.
- For a release, finalize the changelog entries, remove `(Unreleased)` from the version heading, and update `VERSION` and both widget headers to match the release tag. Use **Publish Release** to verify the tagged ZIP and publish notes from that version's changelog section.
- Agree on substantial changes before expanding scope. Keep the README focused on the current setup and usage. Add brief code comments where a constraint or reason would otherwise be hard to infer.

## Configuration and deployment

- Keep live credentials and organization-specific settings in the local `.env`. Keep the section order and comments aligned across `.env`, `.env.example` and the README configuration reference. Explain required and optional settings with public-safe examples.
- Keep deployment configuration and access lists in `.env`. Manage personal preferences, aircraft eligibility, automatic TELEX options and templates in OPS. Enforce admin permissions on the server.
- Keep authorization, CSRF checks, validation and delivery rules on the server. Treat browser input as untrusted. Keep public widget feeds limited to explicitly published fields and presentation in the embedding site's CSS.
- Keep real credentials, production URLs, logs, database contents, session files and production examples with identifying details out of Git and public artifacts. Track only placeholders in `db/` and `sessions/`. Keep the server’s `.well-known/` outside deployment artifacts.
- Serve `httpdocs/` as the document root. Schedule `cron.php` as a PHP script once per minute without arguments. Keep diagnostics in `cli.php`. Use the deployment procedure in [README.md](README.md) so updates preserve runtime files and work without hosting-specific post-deploy hooks.
- A deployed `.maintenance` marker triggers the target environment’s smoke checks on the next cron run. The worker clears it on success and keeps it on failure. `MAINTENANCE=1` deliberately pauses both processing and the deployment smoke checks.
- During private development, the test installation can be replaced as a unit. Keep `settings.sqlite3` usable and discuss any schema change to it with the repository owner before implementation. Other SQLite databases and session files can be rebuilt. Keep deployment backup guidance for production in the README.

## Behavior to preserve

- Match company callsigns by configured prefix. Station overrides apply to sending and receiving. Optional integrations stay disabled when their required configuration is absent.
- Refresh live feeds in the worker. Use freshness rules for dashboard **Unknown** states and retain the last successful long-lived catalogue until a replacement is available. Report outages at onset, hourly while ongoing, and on recovery through cron output.
- Send manual **Send** and **Resend** requests immediately. The worker handles automatic notifications and pilot-command replies. Use the existing Hoppie reachability checks before sending. Route departure and arrival runway parsing through general ATIS rules.
- Use uppercase **OPS**, **ACARS** and **TELEX** in English UI copy. Keep the shared TELEX framing and manual length limits. Preserve original message formatting in expanded views, history and resends.
- Keep ordinary controls aligned to the shared input height. Use compact, labelled icons for view controls and destructive actions, with confirmation before deleting a message from the log. Preserve keyboard access, visible focus, selectable message text and narrow-screen layouts. Keep controls pending during requests and use shared success and error feedback.

## Verification

- Run `php tests/regression.php`, `node --test tests/ops-actions.test.js` and syntax checks on changed PHP and JavaScript before an approved push. CI covers PHP 8.2 and 8.5.
- Use `php cli.php check` to validate configuration and initialize SQLite. Use `php cli.php smoke` on a configured deployment to run regression checks and verify provider connectivity.
- For UI changes, check the normal signed-in workflow and a narrow mobile viewport, around 390 px wide. Exercise pending, success and error behavior when the change involves a request. Report what you verified and any checks still pending.
