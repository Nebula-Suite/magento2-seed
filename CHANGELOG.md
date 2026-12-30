# Changelog

All notable changes to this package are documented here. The format is based on Keep a Changelog, and this project adheres to Semantic Versioning.

## Unreleased

### Changed

* A category whose node names no `available_sort_by` stores none, so it offers the shop's sort options (Position, Name, Price) instead of Position only. Categories an earlier run seeded keep their stored value.
* The source moved to [Nebula-Suite/sample-data](https://github.com/Nebula-Suite/sample-data/tree/main/src/magento2-seed) (`src/magento2-seed`). This repository is now its read-only mirror, and its CI checks (composer validate, PHP lint and the unit suite) run there.

### Fixed

* A profile that sets an empty or custom category or product URL suffix now gets its category and product URLs with that suffix. Before, the URLs kept `.html` and links without it returned 404. A shop seeded earlier keeps its old URLs, seed it again with `--fresh` to rebuild them.
* A second run of a default view profile keeps a locale the merchant changed.
* Sample invoices, shipments and credit memos are dated after their order instead of at the time of seeding, grids included, and some refunds are one to two days old so the dashboard's Today tab shows them. Orders seeded earlier keep their dates.
* Up to seven paid sample orders without a refund are dated one to seven days before seeding, so the dashboard's Today tab shows revenue from normal orders. Orders seeded earlier keep their dates.
* Store views the merchant added on the same root category keep their category URLs, and get them back when an earlier run removed them.

## 1.1.0

First tagged release of `nebula/magento2-seed`. The branch alias already read 1.1.x, and `nebula/sample-data` requires `^1.1`.

### Changed

* The package is now `nebula/magento2-seed` (module `Nebula_Seed`, namespace `Nebula\Seed`), formerly `siteation/magento2-seed` (`Siteation_Seed`). A migration renames config paths and indexes on `setup:upgrade`; see "Upgrading from siteation/magento2-seed" in the README.
* Licence is OSL-3.0 and AFL-3.0.
* Seed theme code is `Nebula/Storefront` (was `Nebula/Nft`), config uses the storefront names.
* Magento and Symfony requirements are bound to ranges.

### Added

* Checkout marketing scenario profile.
* Config flag to hide the Sample stores bar.

### Fixed

* Real index names are resolved on seed rename.
* Null review offset is guarded and existing wishlist rows are skipped.
* Subscribers and search terms move when store views grow; rewrites are generated for every category level on added views; CMS blocks and content get the right store ids.
