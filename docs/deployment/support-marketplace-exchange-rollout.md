# Support, marketplace extraction and exchange-rate rollout

This branch extends the existing Laravel API, Admin Panel, Customer Web and both
extensions. Use the root README and `docs/setup/local-development.md` for the base
installation. Local acceptance exports, customer/database snapshots, screenshots,
credentials and generated extension bundles are deliberately absent from Git.

## Install and build from a clone

1. Install PHP/Composer, a supported Node version and MySQL as documented in the
   root README. Run `composer install` in `logistics-backend` and `npm ci` separately
   in `admin-panel` and `customer-web`. Keep the committed dependency lockfiles.
2. Copy each application's `.env.example` to its own private `.env`. Generate the
   Laravel application key with `php artisan key:generate`. Configure the database,
   URLs, CORS/session origins and payment integrations for the destination host.
   Never copy a developer's environment, tokens or customer records into a clone.
3. For a new, empty development database, follow the documented schema setup.
   For an existing database, inspect its migration history and apply only reviewed
   missing migrations after a full backup and an independently verified restore.
   Do not run all pending migrations against an existing live database blindly.
4. Run `npm run build` in each web application. Start the API and web development
   servers using the root README. Production hosting must point Laravel to `public/`
   and configure HTTPS, queues, storage permissions and its scheduler separately.

## Additive migrations

Existing Support prerequisites are migrations 072 and 073. The additions are:

- `2026_12_03_000084_create_exchange_rate_sync_tables.php`: exchange reference
  observations, policies and sync history.
- `2026_12_04_000085_complete_support_wallet_settlements.php`: Support work items,
  resolutions and wallet settlement/reversal references.
- `2026_12_04_000086_extend_support_item_discrepancies.php`: detailed SKU damage,
  shortage and received-variant observations.

Check each prerequisite and existing column/index before deploying. For a reviewed
existing database, use `php artisan migrate --path=database/migrations/<file>.php
--pretend` first, then apply that exact path with appropriate credentials. Runtime
accounts must not be database root. Do not reset/reseed a populated system.

The scripts in `ops/support-center` include Windows host-specific QA, protected
credential loading and backup/restore helpers. Provision their external secrets and
isolated server paths separately before use; no credentials are shipped. Deployment
scripts intentionally fail when their expected host identity or verified backup is
missing. They are not generic fresh-install commands. Never disable these guards to
make a different deployment host pass.

## Support operations

- Admin `/customer-support` manages customer requests; `/incident-management`
  investigates operational incidents. The legacy Support URL redirects with context.
- Twelve request groups select contextual forms and owned order/item/tracking,
  address or payment sources. Customer Web uses `/tai-khoan/ho-tro`.
- CSKH receives and assigns the request. Specialists use **Công việc của tôi** to
  claim work belonging to their department, upload private proof and record results.
  Warehouse/shipping workers do not need general access to customer financial files.
- `shipping` staff map to Support's `operations` department without rewriting staff
  records. Review the existing roles and the additive permission map in
  `config/support_center.php`. `support-center:grant-permissions` previews the map;
  `--apply` adds only to existing roles. Review the grants before running it.
- Cancellation follows actual purchase, tracking, China warehouse, international,
  Vietnam warehouse and last-mile evidence. A request never cancels an order itself.
- CSKH proposes a supported resolution, an independent authorized person approves
  it, then CSKH publishes explicit public text. Source changes and returns/exchanges
  require the customer's acceptance of the current public version.
- Source work completes only after the corresponding authorized business module
  has changed the real source. Requested SKU/color/quantity/address changes are
  checked against that source, including again when concluding the request.
- Required work, unresolved linked incidents and financial obligations block closure.
  Reopening requires approval, a reason and new handling history.

### Wallet refunds

New UI proposals default to wallet settlement; historical manual settlements stay
compatible. Confirmed external receipts post `refund`; original wallet debits post
`wallet_refund`; separately approved compensation posts `compensation`. Compensation
must not fabricate a receipt. Propose, review, approve, execute and independently
reconcile with the required proof and permissions. The same approved credit is
reused after a timeout/retry. Shared customer locks protect concurrent wallet and
SePay writes. Reversals append approved correcting entries, preserving original
financial history. Do not create real refunds or wallet deposits merely to test.

## Marketplace extensions and order UI

The Customer Extension adds bounded 1688 extraction, SKU tier pricing, current-tab
diagnostics, build identity checks and product-only exports. Diagnostic popup code
is a runtime asset, not a captured diagnostic report. The shared source files in
`extension-src` are copied by the Customer Extension builder and must be kept.

From the repository root:

```sh
node scripts/build-customer-extension.mjs
node scripts/validate-customer-extension.mjs
```

Load `build/customer-extension` as an unpacked extension. Rebuild and reload it after
source changes; reload previously opened marketplace tabs to avoid stale content
scripts. Configure `CUSTOMER_EXTENSION_ORIGINS` as an explicit comma-separated list
for the destination websites. Generated `build/` files and ZIP copies are reproducible
and not committed. The separately managed Staff Extension remains in `extension-src`.

The five JSON files in `scripts/fixtures` are bounded public product/renderer/build
observations used by regression tests. They contain no authentication cookie, account
session or customer financial data. Raw browsing exports and screenshots are excluded.
Marketplace page layouts, shop responses and verification gates remain external
dependencies; unavailable fields must stay unknown instead of becoming invented data.

Customer Web also includes the multi-platform order list, order quick view, tracking
journey and wallet history. Preserve existing checkout, COD, SePay and delivery rules.

## Exchange-rate references

`exchange-rates:sync` retrieves reference observations through fixed provider adapters.
`config/exchange_sync.php` controls staleness, timeout and provider polling intervals.
The Laravel scheduler registers hourly sync with overlap protection. Choose one
scheduler mechanism for the host; do not install a duplicate system task.

Reference observations do not automatically become an active selling rate. Policy
approval and apply permissions control activation. Historical orders, vouchers and
ledger entries retain their recorded rates. Provider downtime/stale data must not
silently change existing prices.

## Validation without live data

- Run `npm test` in `customer-web`, build both web applications, and run the Admin
  test configuration at `admin-panel/tests/supportCenter.vitest.config.mjs` with
  the installed Customer Web Vitest runtime.
- Run repository Node regression tests, including 1688 mapping, extraction and
  extension diagnostics/transport. Build and validate the Customer Extension.
- Run PHPUnit only after provisioning `.env.testing` against the allowlisted,
  disposable isolated QA database. Never point tests or schema helpers at production.
  Support concurrency tests use real isolated workers; older pcntl tests require Linux.
- Windows QA helpers depend on externally provisioned DPAPI credentials and paths.
  Do not put those files, exported sessions or database backups into source control.

Detailed host-specific acceptance reports are local operator artifacts, not required
to install or run the applications. Keep financial approvals and physical/shop/carrier
actions inside their normal operating procedures after deployment.
