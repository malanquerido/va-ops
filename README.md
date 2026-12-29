# ACARS & OPS

ACARS & OPS is a self-hosted dispatch app for virtual airlines using vAMSYS. It brings company flights, PIREP review and Hoppie TELEX into one dashboard and sends automatic flight updates.

![Example Air Flights dashboard with Flight Watch, delays and network status](docs/images/ops-dashboard.png)

## What you can do

- **Monitor flights.** Follow company traffic from vAMSYS, VATSIM, IVAO and SayIntentions. Open **FLT INFO** for flight details, delays and onward options.
- **Dispatch over ACARS.** Exchange TELEX with pilots, manage delay reports and automate departure, slot and arrival updates.
- **Review pilot reports.** Find PIREPs and manual claims, check points and flight details, and accept, reject or request a reply with review access. [PIREP guide](docs/ops-guide.md#review-pireps) · [PIREP setup](docs/admin-guide.md#configure-pirep-review)
- **Request the next leg in flight.** Pilots can send `NEXT EDDM` by TELEX after OPS matches their VATSIM or IVAO ID. [Pilot booking guide](docs/ops-guide.md#book-the-next-flight-by-telex) · [NEXT setup](docs/admin-guide.md#configure-next-bookings)
- **Publish on your airline website.** Add optional widgets for live company flights and vAMSYS events. [Widget guide](docs/widgets.md)

## Guides

- Install on PHP 8.2 or newer, connect vAMSYS, and schedule the worker. [Quick Setup Guide](docs/quick-setup.md)
- Work with flights, TELEX, PIREPs, and pilot requests. [User Guide](docs/ops-guide.md)
- Configure airline-wide settings, PIREP permissions, NEXT bookings, and automatic messages. [Admin Guide](docs/admin-guide.md)
- Look up environment variables, integrations, the public API, security limits, and upgrade procedures. [Technical Documentation](docs/technical-documentation.md)

[Release notes](CHANGELOG.md) · [Contributing](CONTRIBUTING.md)

## License

ACARS & OPS is available for non-commercial use under its [license](LICENSE.md), which permits genuine virtual airline cost-sharing and requires the linked credit in the OPS footer.
