# Security

## Report a vulnerability

Use [GitHub private vulnerability reporting](https://github.com/malanquerido/va-ops/security/advisories/new) if available. Otherwise, ask [the maintainer](https://github.com/malanquerido) for a private channel without sharing vulnerability details in a public issue.

Include the app version or commit, PHP version, affected feature, expected and observed behavior, and steps to reproduce with fictional data. Omit credentials, session cookies, pilot details and live message content. Use a private test installation and avoid sending traffic to live aviation networks.

## Protect an installation

Serve only `httpdocs/` over HTTPS. Keep configuration, databases, backups and sessions outside the document root. If a secret is exposed, revoke it with the provider and replace it in the server configuration. [Hosting setup](docs/quick-setup.md#prepare-the-host) · [Upgrade instructions](docs/deployment.md#deploy-an-update)
