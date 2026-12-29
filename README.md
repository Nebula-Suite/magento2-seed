# Nebula_Seed

> Read-only mirror of [sample-data/src/magento2-seed](https://github.com/Nebula-Suite/sample-data/tree/main/src/magento2-seed). Open issues and pull requests there.

Profile-driven, deterministic sample-data generator for Magento 2. One CLI command builds a complete,
believable, reproducible demo store from a **store-type profile** plus a seed; another removes exactly
what it created. Built for developing storefront themes against distinct, full, comparable datasets
(the stock Luma sample data is unfit: one customer, two orders, no other commerce data).

## Requirements

PHP 8.3 or 8.4. Magento Open Source or Mage-OS, current lines. The module is a development tool;
install it with `--dev` and never deploy it to a production build.

Laravel Valet host maps are opt-in: the writer only maintains `.valet-env.php` when that file
already exists in the project root (create an empty one to opt in) or when `SEED_VALET=1` is set. Store entries are merged into the file, so other entries and comments are kept.

UI translation packs install themselves: when a profile's store views use a locale other than
en_US, the language-packs phase runs `composer require` for the vetted pack from
`etc/language-packs.json` (the community-engineering family) and cleans the translation caches.
Opt out per profile with `"language_packs": false` in store.json.

## CLI

```
bin/magento seed:profiles:list
bin/magento seed:profile:validate --profile=<code>
bin/magento seed:generate --profile=<code> [--seed=N] [--fresh] [--products=N]
bin/magento seed:clean    --profile=<code>   |   --run=<id>
bin/magento seed:clean    --orphans [--apply]
bin/magento seed:verify   [--all] [--profile=<code>]
```

- `--seed` overrides the profile's default seed. Same profile + seed → byte-stable store.
- `seed:verify` is the acceptance gate: it walks `etc/seed-verify.json` (one line per admin grid,
  with a minimum row count) and exits non-zero while any grid is below its minimum. It also fails when a profile attribute declares options but the shop attribute
  of that code is not a select or multiselect (the seed skips it with a notice and exits 0).
  `--profile` limits that check to one profile. Failing lines are the build backlog.
  `--all` lists passing grids too.
- `seed:generate` refuses to run on a production-mode install unless `--force` is given.
- `--fresh` cleans the profile first, then generates.
- `--products=N` sets the product count of a profile whose products mode is `bulk` (see below). It is refused for any other mode.
- The command rebuilds the catalog, price, stock, catalog rule and search indexers at the end; `--no-reindex` skips that (run `indexer:reindex` yourself). It also cleans the config, layout, block_html and full_page caches plus the CMS tags, so no `cache:flush` is needed. Never `s:s:d -f`.
- A run without `--fresh` creates the missing CMS pages and blocks (matched by identifier) and brings the ones it created up to `cms.json`, but only while nobody edited them. The tracker keeps a hash of the fields the seed last wrote (title, content, content heading, layout and meta fields; title and content for blocks). A page or block whose fields no longer match that hash is the merchant's and stays as it is. Status and store assignment are never rewritten. Pages and blocks it did not create are left alone. `seed:generate --fresh` recreates everything.
- Pages and blocks seeded before hashes were kept have none. A re-seed adopts the ones that already match `cms.json` and leaves the others alone, because an older seeded version cannot be told from an edit. `--fresh` resets them. The hash lives in a new `content_hash` column of `nebula_seed_entity`, so run `setup:upgrade` after updating the module.
- For a profile on the default store view, the first run sets the view's locale and a later run keeps a locale the merchant changed. Store views the merchant added on the same root category keep their category and product URLs, and missing ones are generated.
- Pages and blocks that use `ResolveCmsReferences` are rewritten and resolved again on every re-seed while untouched, so they count as updated each run.
- `db_schema.xml` / `module.xml` sequence changes require `setup:upgrade`.

Demos (Beauty, Track and later ones) are not multi store: each runs alone on its own clean shop, on the default store view. Do not seed two demos into one install as store views, and do not use the store switcher or per store hosts for a demo. A demo's `store.json` is `{ "default": true, "locale": "en_IE" }`: the run targets the default website, group, view and root category, creates none of them, and `seed:clean` never removes them.
Multi store profiles such as `nebula-qa` are for QA only.

Bundled profiles: `bench` (bulk catalogue for load benchmarks, see `mode: "bulk"`), `demo` (simple smoke test), `shoes` + `furniture` (configurable), `wine` (simple,
real bundled bottle imagery), `groceries` (Dutch/EU dataset: NL VAT with a reduced 9% class, all ten
order recipes, bundled photography), `nebula-qa` (multi-store flagship: an EU website with nl_NL,
de_DE and pl_PL views plus an outlet store group, a UK website with en_GB, per-website display
currency, EU + UK VAT, translated catalog and CMS content per view, and the full extras set:
`seed:verify` passes all 41 grids after one generate of this profile). `checkout-marketing` is a QA and screenshot fixture for the Pro checkout marketing blocks: the
default view is a clean Shopify style checkout with the marketing switch off, and seven extra views
each turn on one feature (free shipping bar, notice banner, guarantee with testimonial, USP strip
plain, badges and cards, CMS slots). It needs `nebula/magento2-checkout-marketing` and
`nebula/magento2-checkout-skin-shopify`, and it belongs on its own throwaway shop because it sets the
checkout skin on the default view.

## How it works

Phased pipeline (etc/di.xml order), each phase idempotent and tracked for exact teardown via the
`nebula_seed_entity` table:

`StoreGenerator` → `ConfigGenerator` → `SchemaGenerator` → `MediaGenerator` → `CategoryGenerator` → `ImageGenerator` →
`ProductGenerator` → `TaxGenerator` → `CustomerGenerator` → `OrderGenerator` → `CmsGenerator`

- Determinism: one root seed → independent per-phase / per-entity sub-streams. Order dates derive from
  the profile's fixed `reference_date`, never wall-clock time.
- Orders go through the real quote→submit service path (invoice/shipment/credit-memo via the
  high-level order APIs), so reports, indexers and stock are correct. Orders are append-only (no
  natural key); the phase skips if the profile already has orders; use `--fresh` to regenerate.
- Teardown is per-profile and surgical; pre-existing Magento data (e.g. the stock `color` attribute)
  is never removed.

## Profile format

A profile is a directory under `profiles/<code>/`. `profile.json` is required; the rest are optional
sibling section files merged by `ProfileLoader`:

| File | Purpose |
|------|---------|
| `profile.json` | `code`, `label`, `seed`, `reference_date`, optional `category_attributes` (list of custom category attribute codes that `categories.json` nodes may set, as `"<code>": value`; a code that is not a category attribute on the shop fails the run, other node keys are ignored; a re-seed updates them like the other category fields, see `categories.json`) |
| `attributes.json` | `{ definitions: [{code,label,input,options,swatch_input_type,extend,filterable,filterable_in_search,used_for_sort_by,position}], set: {name, based_on, attributes:[codes], groups?:[{name, attributes:[codes]}]} }`, or `sets: [{name, based_on, attributes:[codes], groups?}, ...]` in place of `set`. `input` is one of `select`, `multiselect`, `boolean`, `text`, `textarea`, `date`, `price` or `number` (a text input with `validate-number`); anything else fails the run. Date, text and number attributes are not filterable, as Magento allows no layered filter on them. Every other new attribute is also filterable in search results; set `filterable_in_search: false` to opt out. `filterable: 0` keeps an attribute out of the layered navigation, `position` orders it there and `used_for_sort_by: true` adds it to the sort options. Attributes that already exist (such as `color` or the core `price`) are reused untouched, except that `reposition: true` with a `position` moves them in the layered navigation. `extend: true` on an existing select or multiselect adds the listed options it lacks (matched on admin label, case insensitive), with their swatches. With `swatch_input_type: visual` a plain dropdown is first converted to visual swatches (logged), a text swatch attribute fails the run. `clean` removes exactly those added options and turns a converted attribute back into a dropdown. Options that already exist are left as they are, a missing swatch included. Select `options` are strings or `{label, swatch}` objects; a swatch is a hex colour (visual) or text, and `swatch_input_type: visual` with a non-hex value fails the run. Sets always derive from the default attribute set, so `based_on` (and any `group` key) is ignored. `attributes` land in the set's default group. Each entry of `groups` puts its attributes in a named group, created in declared order after the default set's groups; a name that matches a group the set already has (such as `Product Details`, case insensitive) reuses it. `clean` removes the created groups. A re-seed brings a set it created up to date: missing groups are added, and a declared attribute moves into its group only while it is absent or still in the default group. Groups added and attributes moved by the merchant are kept. An attribute may sit in only one place per set. |
| `categories.json` | nested tree of `{name, url_key, children?}`, each node optionally with `description`, `short_description`, `meta_title`, `meta_description`, `display_mode`, `include_in_menu` and `is_anchor` (both default true), `image`, `available_sort_by` (attribute codes; when omitted the category stores none and offers every sort option of the shop) and `default_sort_by` (default `position`). `image` is a path inside the media archive; the file is copied to `pub/media/catalog/category` and removed again by `clean` unless it was already there. A re-seed adds new nodes and brings categories the seed already created up to the file at the default scope: a field takes the new value while it still holds what the seed last wrote, or while it is empty, and a field a merchant changed keeps their value. On a shop seeded before this was recorded, only fields that still equal the file (or are empty) are taken over. A category the seed created and a merchant deleted is created again, with its children. |
| `products.json` | see below |
| `images.json` | `{ tags: { <tag>: {provider, query, count} } }` |
| `customers.json` | `{ count, group_id, country? }`, see below |
| `orders.json` | `{ count, items_per_order:[min,max], date_spread_days, payment_methods:[...], status_mix:{...}, per_customer?:{min, max}, bulk?:{count, items_per_order, status_mix} }`. `per_customer` gives every seeded customer a seeded number of orders between `min` and `max` (integers, `0 <= min <= max`). The total is the sum of those counts and `count` is ignored when it is set. Without it, each order picks a random customer. |
| `store.json` | default view `{ default: true, locale?, views?: [{code, name?, locale, sort_order?}] }` (creates nothing but the optional extra views, theme goes in `activation.json`), single store `{ group_name, root_category_name, view_code, view_name, theme, locale, host }` or a topology `{ websites: [{code, name, currency?, groups: [{code, name, root_category_name?, views: [{code, name, locale, currency?, theme?, host?}]}]}], root_category_name, primary_view?, language_packs? }`. A group without its own `root_category_name` shares the profile root category (same catalog); one with it gets its own tree. `primary_view` is where customers, orders and CMS attach. See `profiles/nebula-qa/store.json`. |
| `config.json` | `{ values: {<config/path>: value}, currency: {base?, default?, allow:[...], rates:{FROM:{TO:rate}}} }` |
| `tax.json` | `{ rates:[{code,country,rate,class}], reduced_product_class?, reduced_product_share?, standard_rule?, reduced_rule? }` |
| `cms.json` | `{ pages:[{identifier,title,content,content_heading?,layout?,meta_title?,meta_description?,meta_keywords?,translations?}], blocks:[{identifier,title,content,translations?}] }`. `translations` maps a locale to overriding fields; views are grouped by locale and each translated locale gets its own row. |
| `translations.json` | per-locale word maps for product names (`catalog_words`), category names (`categories`) and description templates (`descriptions`, `%name%` placeholder). Written as store-view attribute values by the translations phase. |
| `i18n/<locale>.json` | full per view text for declared products (`products`, by SKU: name, short_description, description, meta_title, meta_description), categories (`categories`, by url_key or `parent/child` path when the url_key repeats: name, description, meta_title, meta_description) and attributes (`attributes`, by code: `label` and `options` keyed by admin label). Written at every view of that locale; a missing field keeps the default value. `url_key` is only applied when profile.json sets `translate_url_keys`. A value is rewritten only while the view still holds what the seed last wrote, and `seed:profile:validate` checks keys, locales, HTML tags, `%` placeholders and `{{...}}` directives against the source. |
| `extras.json` | the grid fillers: `customer_groups`, `sales_extras` (transactions, gift messages), `engagement` (wishlists, compare, price alerts), `reviews` (`{count, pending_share, titles?, bodies?}`, on the profile's visible products), `abandoned_carts`, `newsletter`, `marketing` (cart rules, deterministic coupons, catalog rules), `msi` (extra sources, never stock-linked), `search` (terms, zero-result terms, synonyms), `sitemap`, `variables`, `integrations`, `media_assets`, `admin` (roles always get the TFA resource; users get their password rewritten every run), `email_templates` (overrides assigned per view), `product_types` (virtual, downloadable, grouped, bundle, composed from the profile's simples), `widgets`. Every phase skips when its key is absent. See `profiles/nebula-qa/extras.json`. |

### activation.json

The last phase: `{ theme, skin, config: {<config/path>: value}, previous?: {<config/path>: [earlier values]} }`,
written at the profile's own store view.

Every `setup:upgrade` re-applies it to stores already seeded from the profile, so a changed default
reaches a running shop on `composer update`. A value is replaced only while it still equals what the
profile shipped before: the value the last seed or re-apply wrote, or one listed under `previous`.
Anything else was set by hand and stays. A path new to the profile is written; a row removed in the
admin stays removed. When you change a default, add the old value to `previous` so shops seeded
before this re-apply existed also pick it up.

### Extra views in the default group

A default view profile can add store views beside the default view, in the same website and group, so
they share its catalog and root category. Each view has its own locale; its theme, skin and config
start as the profile's own values and differ only where a `views` block says so:

```json
store.json       { "default": true, "locale": "en_IE",
                   "views": [ { "code": "nl", "name": "Nederlands", "locale": "nl_NL" },
                              { "code": "harbour", "name": "Harbour", "locale": "en_IE" } ] }
activation.json  { "theme": "Nebula/Storefront", "skin": "sample",
                   "views": { "harbour": { "skin": "harbour", "config": { "<config/path>": "value" } } } }
config.json      { "values": { ... }, "views": { "nl": { "general/store_information/name": "Winkel" } } }
```

The codes and locales above are examples; which views exist comes from the profile. Views get sort
order 10, 20 and so on after the default view unless `sort_order` says otherwise. They are tracked, so
a second run creates nothing and `seed:clean` removes exactly those views and their config rows, never
the default view. Their rows follow the same `setup:upgrade` re-apply as the primary view, compared
per view, and `views.<code>.previous` lists earlier values for that view. A view code the shop already
uses for a view this profile did not create stops the run before anything is written;
`seed:profile:validate` reports it too, together with duplicate or reserved codes (`admin`, `default`,
the profile code) and `views` blocks naming an undeclared view. The CMS, menu and translation phases
see the extra views through their locales.

### config.json

Store configuration for the profile's storefront: locale and formatting, currency, payment methods,
carriers, tax display. `values` is a flat map of Magento config paths.

Everything is written at **store-view scope** when the profile defines a `store`, which is what makes
it disposable; `Cleaner` already drops every `core_config_data` row for a removed view, so a
profile's configuration goes away with its storefront. A profile with no `store` section falls back
to default scope, and the command says so, because that IS global and survives `clean`.

Store-view `values` and the default and allowed currency are tracked, so `clean` removes them even from
the default view, which is never deleted. They follow the same re-apply as `activation.json` on
`setup:upgrade`: a changed value replaces the old one while the row still holds what was shipped, and a
key dropped from `config.json` is deleted under the same condition. A changed default can list its old
value under `previous` in `activation.json` (any config path works there).

Two exceptions to store-view scoping, both called out at runtime:

- `currency.base` is a website-scope setting in Magento, so it is written at default scope.
- `currency.rates` land in `directory_currency_rate`, which is global and has no scope column; those
  rows are tracked individually and removed by `clean`.

An allowed currency with no exchange rate makes the storefront switcher throw, so the phase warns
when `allow` lists a code it has no rate for.

### tax.json

```json
{
  "reduced_product_class": "Verlaagd BTW-tarief 9%",
  "reduced_product_share": 0.6,
  "rates": [
    { "code": "NL-BTW-21", "country": "NL", "rate": 21.0, "class": "standard" },
    { "code": "NL-BTW-9",  "country": "NL", "rate": 9.0,  "class": "reduced" }
  ]
}
```

One rate per destination country. Magento picks the rate matching the shipping address, so a single
standard rule serves every country listed.

**A reduced rate needs its own product tax class.** Two rules bound to the same product class both
match a given address and their rates *stack*; bind a 21% and a 9% rule to "Taxable Goods" and every
Dutch order is taxed at 30%. Set `reduced_product_class` and the phase creates the class, binds the
reduced rule to it, and moves a seeded `reduced_product_share` of the profile's products onto it.
Reduced rates without that class are skipped rather than silently stacked.

Only products this profile created are re-classed; the tracker is the source of truth, so other
catalogs on a shared install keep their own tax classes.

### customers.json

```json
{ "count": 50, "group_id": 1, "country": "US" }
```

`country` sets the country of every customer's default address, and with it the name pool, street,
city, postcode and phone format. Without it the store view's `general/country/default` is used.
Pools exist for `NL`, `US` (with a state, so the region id Magento requires is filled) and `IE` (Eircode
and county); any other country logs a notice and gets `NL` addresses, since Magento validates the
region of some countries. The address must be in the store's allowed countries, or the customer is
skipped. Orders copy the customer's address, so orders follow the same country.

### orders.json

`status_mix` is a weighted vocabulary; weights are relative, so the same proportions hold at any
`count`:

The keys are **recipes**, not Magento statuses. Magento only has the seven statuses in the right-hand
column; partial documents do not create new ones; a partially shipped order is simply `processing`.

| Key (recipe) | Documents produced | Order ends up |
|--------------|--------------------|---------------|
| `pending` | none | `pending` |
| `processing` | full invoice | `processing` |
| `complete` | full invoice + shipment (with tracking) | `complete` |
| `closed` | full invoice + full credit memo | `closed` |
| `canceled` | cancelled before invoicing | `canceled` |
| `holded` | placed, then held | `holded` |
| `payment_review` | state set directly (see below) | `payment_review` |
| `partially_invoiced` | invoice covering a subset of the lines | `processing` |
| `partially_shipped` | full invoice + partial shipment | `processing` |
| `partially_refunded` | full invoice + shipment + partial credit memo | `complete` |

So weighting `partially_shipped` does not add a status to the grid; it adds orders that are
*genuinely* half-shipped, which is what you want when testing fulfilment screens, and they show up
under `processing`.

`payment_methods` picks per order from the offline methods you list (`checkmo`, `banktransfer`,
`cashondelivery`, `purchaseorder`). Purchase order gets a generated `po_number`, which it refuses to
validate without. Each method must be active for the store view (`payment/<method>/active`; only
`checkmo` is on in a stock install), or the orders that draw it are not placed.

Shipments carry a tracking number from a seeded parcel carrier for the shipping country (NL and
the fallback: PostNL, DHL Parcel, DPD, GLS; US: UPS, FedEx, USPS; IE: An Post, DPD Ireland, Fastway)
under `carrier_code: custom`, so Magento never tries to reach a real carrier API for a status lookup.

Orders pick from the products this profile tracks (generated or declared, whatever their SKUs), top
level only, enabled, visible and in stock. A configurable is ordered through one of its salable
children, so a parent whose children are all out of stock is never picked, and an imported catalog
without the full option cartesian still orders cleanly.

Two honesty notes:

- No offline payment method reaches `payment_review` on its own, so that state is set directly. It
  exists for grid and workflow testing; do not read it as a realistic payment flow.
- The `partially_*` recipes need something to split. An order that came out as a single line of a
  single unit cannot be halved and lands on the corresponding full state instead. The phase counts
  the state each order **actually reached**, not the one requested, so the summary never overstates
  coverage. Widen `items_per_order` if you want more partials.

### products.json

Common: `per_category`, `price:[min,max]`, `attribute_set` (name of a set defined in
`attributes.json`), `image_tag` + `image_tag_by_category` (leaf url_key → tag),
`fixed_attributes` (code → list of option labels, picked per product).

- `mode: "configurable"`: `axes` (code → option labels; the cartesian becomes child variations) +
  `brands` / `adjectives` / `nouns` for names.
- `mode: "simple"` (default): either `name_pool` / `name_pool_by_category` (real names) with optional
  `name_suffixes` (e.g. vintages), or the `adjectives` + `nouns` fallback.

Reused attributes (e.g. `color`) keep their existing Magento options; axis labels are intersected with
what actually exists. Configurable axis attributes are created global.

`mode: "declared"` imports the profile's own ImportExport CSV (`file`, default `products.csv`). It
needs a `store` section, and every path in the CSV `categories` column must start with the profile's
root category name; anything else is refused before the import starts. SKUs are tracked before the
import and created categories and image files after it, also when it fails, so `seed:clean` removes a
half finished import. Attribute options the import adds to existing attributes are not tracked and
stay behind after `clean`. An optional `positions` object maps a category path (starting with the root
name) to a SKU list; those products come first in that category, in that order. A rerun imports
the SKUs the shop does not have yet. An existing product is imported again only while nobody saved it
since the seed: the tracker keeps a hash of its CSV rows (stock columns excluded) and the `updated_at`
the seed saw after its import, and the product is rewritten when the rows changed and `updated_at`
still matches. A product saved by anyone else, or seeded before these hashes were kept, stays as it
is, except that an existing configurable is linked to the new children its `configurable_variations`
lists (its other fields stay as they are). A reimport leaves out the stock columns, so merchant
quantities survive, and it blanks image columns that did not change, so galleries are not attached twice. A reimport appends to the `categories` column: a changed cell adds the new category and keeps the old one, so a product is never moved out of a category it already sits in. Positions are applied
on the first import only, so a rerun that adds products never reorders a category the merchant has
sorted; when nothing is new or changed it imports nothing. Stock is brought up to date separately, in
the MSI source items (never the legacy stock item): the tracker keeps a `product_stock` hash of a
product's source items as the seed left them, and when the `qty`, `is_in_stock` or `source_code` cells
of the CSV no longer match and the source items still hash to that value, they are rewritten. A `qty` without a status sets the status from the quantity (in stock above zero). A `source_code` that does not exist is skipped with a warning, before anything is written. A
source item a merchant changed since is left alone, and so is a product seeded before this hash was
kept unless its source items already equal the CSV (then the hash is only recorded). To reimport the whole CSV, use
`seed:generate --fresh`, which cleans the profile first.

`mode: "bulk"` grows a catalogue to thousands of simple products for load benchmarks. The seed writes
the CSV itself and feeds it through the same ImportExport path as `declared` (chunks of `chunk` rows,
default 5000), so tracking and `clean` behave the same. It needs a `store` section and has no images.
Keys: `count` (overridden by `seed:generate --products=N`), `attribute_set`, `price:[min,max]`,
`adjectives` / `nouns` for names, `select_attributes` and `multiselect_attributes` (attribute codes
whose options `attributes.json` declares; each product gets one value, or 1 to `multiselect_max`
distinct values, default 3), `second_category_share` (fraction of products also placed in a second
leaf category) and `large_category` (`{url_key, share}`: one leaf category receives that share of all
products, the rest spread evenly). Output is deterministic for a profile, seed and count. When the
catalogue is in, the event `nebula_seed_bulk_products_imported` (`context`, `count`) fires, the
hook for phases that need the grown catalogue. Measured on a dev
install with the query log off: about 400 products per second to import, so 100k takes roughly five
minutes. With `db_logger` on in `app/etc/env.php` (`include_stacktrace`, `log_everything`) the same
import runs at about 10 per second and floods `var/debug/db.log`; turn it off first. Reindexing 100k
products is slow: pass `--no-reindex` and run the indexers yourself. `seed:clean` removes products one
by one through the product repository, about 60 per second, so 100k takes roughly half an hour.

Category scale: a category in `categories.json` may carry `"match": {"<attribute code>": "<option label>"}`
(select or multiselect attributes of the bulk products, options as declared in `attributes.json`). Such a
category takes no share of the spread. A product joins it when it carries every listed value, so membership
is a pure function of the product's attributes, the same set a rule on that category would select. The
`bench` profile declares 200 of them under "Scale" (30 brands, 12 materials, 40 features and 118 brand and
material pairs). Once the catalogue is in, the event `nebula_seed_category_scale_imported` (`context`,
`categories`: url_key to match) fires, the hook for writing rules onto them.

Magento's import accepts jpg, jpeg, gif and png only. When the CSV references `.webp` images, the seed
converts each one to JPEG (PNG when the file declares alpha) in `var/seed-import-<run>/`, rewrites the
image columns to match and imports from there; the directory is removed afterwards. The archive itself
stays WebP. This needs PHP GD with WebP support.

### media.json

`url` and `sha256` name a media archive that is downloaded once per machine, checked against the
checksum and cached under `$SEED_MEDIA_CACHE` (default `~/.cache/nebula-seed`). A GitHub release
url (`github.com/<owner>/<repo>/releases/download/<tag>/<file>`, draft releases included) downloads
through the GitHub API with the token in `GITHUB_TOKEN`, so archives on private repos work. Without a
token that can read the repo, the media phase stops with an error naming the variable.

To skip the download, fetch the archive yourself (for example with `gh release download`) and set
`SEED_MEDIA_ARCHIVE` to its absolute path. It replaces `url`, needs no `GITHUB_TOKEN` and is still
checked against the profile's `sha256`, so a wrong file stops the media phase.

The media phase copies the extracted archive into `pub/media/import/seed/<code>` (and every
`media.links` target) as real files, so the web user never depends on the CLI user's cache. A
`.seed-copy` marker holds the archive sha256: a re-seed adds missing files, replaces the copy when
the sha256 changed, and redoes a copy a crashed run left unfinished, and refuses a directory without the marker. `clean` removes the whole target directory of a marked copy, including any non-seed files in it.

## Images

Two stages: **acquire** (a provider fills a cached pool under `pub/media/seed/pool/<tag>/`) then
**assign** (deterministic offline pick per product). Providers (select via `provider` in `images.json`):

- `placeholder`: GD-generated, deterministic, license-free. Default.
- `bundled`: copies a license-clean local set from `profiles/_bundled/<query>/` (e.g. the wine
  bottle imagery). Redistributable.
- `ai`, `pexels`: wired stubs; implement `acquire()` behind `ImageProviderInterface` to enable.

## Adding a profile

1. Create `profiles/<code>/` with `profile.json` + the section files you need.
2. For bundled images, drop a license-clean set under `profiles/_bundled/<tag>/` and reference it in
   `images.json` with `"provider": "bundled"`.
3. `bin/magento seed:profile:validate --profile=<code>` then `generate`. No PHP changes needed
   for a new store type; the engine is profile-driven.

### Shared CMS plugins

Two plugins on `CmsGenerator` ship with the engine and only run for profiles that opt in. A module
that ships a profile adds the profile code to the `profiles` argument in its `etc/di.xml`:

- `ResolveCmsReferences` resolves `"@category:<url_key path>"`, `"@product:<sku>"` and
  `@option:<attribute code>:<label>` in seeded CMS pages and blocks, and fails the run on an
  unresolved reference.
- `RegisterSeedMediaAssets` registers the images under `pub/media/import/seed/<code>` in the media
  gallery, so `{{media url}}` saves stay quiet.

```xml
<type name="Nebula\Seed\Plugin\ResolveCmsReferences">
    <arguments>
        <argument name="profiles" xsi:type="array">
            <item name="<code>" xsi:type="string"><code></item>
        </argument>
    </arguments>
</type>
```

### Orphan sweep

When tracking rows are gone (cleaned on an older engine), `seed:clean --profile` and `--run` find nothing. `seed:clean --orphans` reports, and with `--apply` deletes, inventory reservations whose order increment id has no order, and quotes that belong to a deleted customer, have no order and no remote IP. A seed run leaves no marker on a quote, so that is the safe inference: a storefront visit always records an IP, and quotes of existing customers or guests are never matched.

## Sample stores bar

On a multi store install the module adds a fixed "Sample stores" bar to every storefront page. It is on by default. Turn it off, for example to test through the theme's own store switcher, under Stores > Configuration > Advanced > Sample data > Developer, or with:

```
bin/magento config:set nebula_seed/dev/store_bar 0 && bin/magento cache:clean config
```

The flag is read when the response is sent, so it applies to full page cache hits and misses alike.

## Upgrading from siteation/magento2-seed

The module was published as `siteation/magento2-seed` (`Siteation_Seed`, namespace `Siteation\Seed`) before it moved to the Nebula name. Swap the package and run `setup:upgrade`:

```
composer remove siteation/magento2-seed --no-update
composer require nebula/magento2-seed
bin/magento setup:upgrade
bin/magento cache:clean
```

The data patch `MigrateFromSiteationSeed` copies the rows of `siteation_seed_entity` into `nebula_seed_entity` and drops the old table, renames the `siteation_seed_*` flags and config paths to `nebula_seed_*`, renames the `setup_module` row, and renames the attribute sets the bundled profiles created as "Siteation &lt;Type&gt;" to "Nebula &lt;Type&gt;". `seed:clean` then removes everything the old module created. Listeners of the events `siteation_seed_bulk_products_imported` and `siteation_seed_category_scale_imported` must move to the `nebula_seed_*` names.

## License

Magento 2 Seed is free and open source under the dual [OSL 3.0](https://opensource.org/license/osl-3-0) and [AFL 3.0](https://opensource.org/license/afl-3-0) licenses (see [LICENSE.md](LICENSE.md)). Composer's `license` field is `["OSL-3.0", "AFL-3.0"]`.
