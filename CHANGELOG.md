# Changelog

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.3.0] - 2026-12-27

### Fixed

- Two checkouts at the same time could create two charges for one order. ([#3])
- A webhook and a scheduled check could confirm the same payment twice. ([#3])
- A new webhook delivery was ignored when the first one failed. ([#4])
- Scheduled checks stopped 1 hour after the charge expired. They now continue for 7 days, less often. ([#5])
- Old unpaid orders could hide an order without a scheduled check. ([#5])
- A new try after a timeout created a second charge. The plugin now looks for the lost charge first. ([#6])

### Changed

- The plugin now needs MySQL 5.7+ or MariaDB 10.0.2+.

### Added

- Integration tests with a real WordPress, WooCommerce and database. ([#2])
- GitHub Actions with syntax check, PHPStan and integration tests.
- Decision records in `docs/decisions`.
- English README.

## [0.2.3] - 2026-11-10

### Changed

- New directory name: Inky Pix for BTG Pactual (text domain `inky-pix-for-btg-pactual`).
- `readme.txt` in English and changes for the WordPress Plugin Check.

## [0.2.2] - 2026-11-10

### Added

- First public release: Pix charges, OAuth with token renewal, webhook, scheduled status checks, classic and block checkout.

[Unreleased]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/compare/v0.3.0...main
[0.3.0]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/compare/v0.2.3...v0.3.0
[0.2.3]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/releases/tag/v0.2.3
[0.2.2]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/releases/tag/v0.2.2
[#2]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/pull/2
[#3]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/pull/3
[#4]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/pull/4
[#5]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/pull/5
[#6]: https://github.com/Inky-Digital/inky-pix-for-btg-pactual/pull/6
