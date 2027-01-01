# ACARS & OPS

ACARS & OPS connects virtual airline pilots and dispatchers using vAMSYS and Hoppie TELEX. Pilots can communicate with their operations team directly from the cockpit, while dispatchers monitor company flights, coordinate operations and review PIREPs in a self-hosted dashboard.

![Example Air Flights dashboard with Flight Watch, delays and network status](docs/images/ops-dashboard.png)

## What you can do

### For pilots

- **Send and receive company TELEX.** Contact OPS directly from the cockpit, request departure and arrival briefings (`DEPINFO`, `ARRINFO`), check the weather (`METAR EDDF`), report delays (`DLY 20 WX`) or, where enabled, book your next flight (`NEXT EDDM`).
- **Stay informed throughout your flight.** Receive automatic departure, slot, arrival and stand updates where available, plus replies from your operations team.

[Explore the Pilot Guide](docs/pilot-guide.md)

### For dispatchers

- **Monitor flights.** Follow company traffic from vAMSYS, VATSIM, IVAO and SayIntentions. Open **FLT INFO** for flight details, delays and onward options.
- **Coordinate operations over ACARS.** Exchange TELEX with crews, monitor the message history and manage delay reports.
- **Review pilot reports.** Search PIREPs and manual claims, check points and flight details, and accept or reject reports or request more information.

[Explore the Dispatcher Guide](docs/dispatcher-guide.md)

### For airline owners and administrators

- **Automate routine operations.** Configure automatic departure, slot, arrival and stand updates, pilot commands and onward bookings. [Automated Operations Guide](docs/automation-guide.md)
- **Tailor OPS to your airline.** Manage staff permissions, aircraft eligibility, shared message templates and available integrations. [Administrator Guide](docs/admin-guide.md)
- **Publish on your airline website.** Add optional widgets for live company flights and vAMSYS events. [Website Widgets Guide](docs/widgets.md)

## Guides

- [Pilot Guide](docs/pilot-guide.md) — company TELEX, commands and onward bookings.
- [Dispatcher Guide](docs/dispatcher-guide.md) — flights, communication, delays and PIREPs.
- [Automated Operations Guide](docs/automation-guide.md) — message triggers and delivery.
- [Administrator Guide](docs/admin-guide.md) — airline settings, permissions and templates.
- **Airlines getting started** can install OPS and connect the services they want to use. [Quick Setup Guide](docs/quick-setup.md)
- **People hosting OPS** can look up all server settings, maintain an installation and troubleshoot integrations. [Technical Documentation](docs/technical-documentation.md)

[Release notes](CHANGELOG.md) · [Contributing](https://github.com/malanquerido/va-ops/blob/main/CONTRIBUTING.md)

## License

You can host, modify and share ACARS & OPS for non-commercial use. Virtual airlines may share reasonable operating costs. Keep the linked footer credit in every deployment, including rebranded copies. Commercial use requires prior written permission. [License](LICENSE.md)
