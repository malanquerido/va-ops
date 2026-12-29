# ACARS & OPS

ACARS & OPS is a self-hosted dispatch app for virtual airlines using vAMSYS. It brings company flights, PIREP review and Hoppie TELEX into one dashboard and sends automatic flight updates.

![Example Air Flights dashboard with Flight Watch, delays and network status](docs/images/ops-dashboard.png)

## What you can do

- **Monitor flights.** Follow company traffic from vAMSYS, VATSIM, IVAO and SayIntentions. Open **FLT INFO** for flight details, delays and onward options.
- **Dispatch over ACARS.** Exchange TELEX with pilots, manage delay reports and automate departure, slot and arrival updates.
- **Request the next leg in flight.** Pilots can send `NEXT EDDM` by TELEX, then open the resulting booking in vAMSYS during preflight. [Pilot booking guide](docs/ops-guide.md#book-the-next-flight-by-telex)
- **Publish on your airline website.** Add optional widgets for live company flights and vAMSYS events. [Widget guide](docs/widgets.md)

## Get started

ACARS & OPS runs on PHP 8.2 or newer with SQLite. Use the deployment guide to install it, configure your airline and schedule the worker. Then sign in with vAMSYS to open OPS. [Installation guide](docs/deployment.md#setup) · [Sign-in setup](docs/configuration.md#set-up-ops-sign-in)

## Documentation

- [Using OPS and ACARS](docs/ops-guide.md)
- [Operator configuration and integrations](docs/configuration.md)
- [Updates and diagnostics](docs/deployment.md#deploy-an-update)
- [SQLite upgrades, backups and data retention](docs/database-upgrades.md)
- [Flight matching and callsign changes](docs/flight-matching.md)
- [Release notes](CHANGELOG.md) and [contributing](CONTRIBUTING.md)

## License

ACARS & OPS is available for non-commercial use under its [license](LICENSE.md), which permits genuine virtual airline cost-sharing and requires the linked credit in the OPS footer.
