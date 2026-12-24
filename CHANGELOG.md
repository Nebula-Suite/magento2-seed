# Changelog

All notable changes to this package are documented here. The format is based on Keep a Changelog, and this project adheres to Semantic Versioning.

## Unreleased

### Fixed

* A second run of a default view profile keeps a locale the merchant changed.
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
