# ACARS & OPS

ACARS & OPS is a dispatch application for virtual airlines using vAMSYS. Dispatchers can monitor flights and exchange TELEX over Hoppie. Pilots can request flight information, report delays and book their next leg in flight. A scheduled PHP worker handles automatic notifications and can also run without the OPS web app.

![Example Air Flights dashboard with Flight Watch, delays and network status](docs/images/ops-dashboard.png)

## Setup

1. Install PHP 8.2 or newer with `curl` and `sqlite3`, plus `sodium` for OPS. Serve `httpdocs/` over HTTPS. [Deployment and hosting](docs/deployment.md#setup)
2. Copy [.env.example](.env.example) to `.env` and set your company callsign prefixes and provider credentials. Follow [OPS sign-in setup](docs/configuration.md#set-up-ops-sign-in) to set up dispatcher access.
3. Run `php cli.php check` from the application root. Schedule `cron.php` to run every minute, then sign in to OPS. [Worker setup](docs/deployment.md#schedule-the-worker)

## Using OPS

- **Flights** shows company flights from vAMSYS and the enabled VATSIM, IVAO and SayIntentions feeds. Open **FLT INFO** for flight details and onward options.
- **ACARS** is the Hoppie TELEX inbox. Dispatchers can send, reply to and resend messages, or handle open delay reports.
- **Settings** contains personal preferences and booking access. Admins can also control pilot commands, automatic TELEX, aircraft eligibility and templates.

At the stand, connect with your flight callsign and send `LOGON` or `START` to your company ground station. Send `HELP` for the available in-flight commands. [OPS and ACARS guide](docs/ops-guide.md)

### Book the next flight by TELEX

Send `NEXT EDDM` while airborne, before touchdown. If asked to connect, follow the link to `/vamsys`, select **Allow** and resend the command before landing. During preflight for the next leg, use **Open VAMSYS booking** to generate a SimBrief OFP if needed and file your network flight plan. [Booking and preflight guide](docs/ops-guide.md#book-the-next-flight-by-telex)

OPS has one **Sign in with vAMSYS** button. When NEXT is enabled and vAMSYS grants the configured booking permissions, signing in also enables booking access unless you previously opted out. To stop it, clear **Allow creation of vAMSYS bookings for me** at the top of **Personal settings** or select **Disconnect** at `/vamsys`. [Manage booking access](docs/ops-guide.md#manage-your-booking-access)

Admins manage **NEXT _ICAO_ · Book next flight** under **Settings → Admin settings → Pilot requests**. It starts enabled when the prerequisites are met and no Admin preference has been saved. [NEXT setup and troubleshooting](docs/configuration.md#configure-next-bookings)

## Website widgets

Publish company flights and vAMSYS events on your airline's website. The widgets are optional and their enabled feeds are public. [Embed and style the widgets](docs/widgets.md)

## Documentation

- [Configuration and vAMSYS scopes](docs/configuration.md)
- [Deploy, update and diagnose OPS](docs/deployment.md)
- [SQLite upgrades, backups and data retention](docs/database-upgrades.md)
- [Flight matching and callsign changes](docs/flight-matching.md)
- [Release notes](CHANGELOG.md) and [contributing](CONTRIBUTING.md)

## License

ACARS & OPS is available for non-commercial use under its [license](LICENSE.md), which permits genuine virtual airline cost-sharing and requires the linked credit in the OPS footer.
