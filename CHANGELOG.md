# Changelog

All notable changes to BladeCP for WHMCS are documented in this file.

The project follows [Semantic Versioning](https://semver.org/). Versions marked
as release candidates are pre-release versions and may change before a stable
release.

## 0.9.0-rc.14

This release candidate explains why WHMCS cannot reactivate a service that
BladeCP itself suspended. Nothing else changes in the module since 0.9.0-rc.13.

### Fixed

- Unsuspending a Stack, Edge or Dedicated service that BladeCP itself suspended
  now says that only BladeCP can reactivate it and to open a ticket, in English,
  Portuguese and Spanish. It used to show a general conflict message that asked
  to try again.

## 0.9.0-rc.13

This release candidate delivers a paid Vibe plan only after WHMCS records its
payment, adds a billing safety check of the catalog and opens the BladeCP
Panel of a service to WHMCS administrators in one click. It is the first
public package since 0.9.0-rc.11, so it also carries every change listed under
0.9.0-rc.12.

### Added

- The single sign-on button of a Stack or Edge service in the WHMCS admin area
  opens the BladeCP Panel of that service with one click, with the partner's
  own access, without a BladeCP account for the administrator and without
  Login as Owner. WHMCS signs the request with the installation key of
  **Automatic Vibe access**, so that key must be generated, registered and
  enabled for the server of the service. Only an active administrator allowed
  to view client services and perform module commands can use it. The client
  area keeps the customer's own single sign-on, including after Login as
  Owner.
- The single-use Panel code is sent in a POST body only, never in an address
  or a log, and errors are shown to the administrator in English, Portuguese
  and Spanish.
- The Diagnostics tab has a **Billing safety** section. It lists the paid
  BladeCP products that WHMCS sets up on order and moves them to setup after
  the first payment, with one explicit action for Vibe and another for
  servers, a backup and an undo. It also counts the active paid Vibe services
  that have no confirmed payment, with a link to each service and no customer
  data. Server products change only through their own action, and existing
  services are never changed.
- Two Vibe module commands, **Authorize without payment** and **Remove
  authorization without payment**, record an administrator's explicit
  exception for one service in the activity log.

### Security

- A paid Vibe plan is delivered only after WHMCS records its payment. A
  product imported before paid plans waited for payment was set up on order,
  and a customer could open the paid plan before paying the invoice. Create,
  unsuspend, change package, client single sign-on and automatic Vibe access
  now read the commercial right of the service from WHMCS itself: the paid
  invoice of its order with this service on it, a paid upgrade into the
  current product, a paid renewal, an order with nothing to pay such as a full
  discount, a free product or billing cycle, or an administrator's exception.
  An Active status alone is not enough. Credit balance and full coupons count
  as paid, and an unpaid future renewal does not stop a paid service.
- When the invoice of such an order is paid later, the module creates the
  service once, even if the payment event repeats.
- Synchronizing an existing paid Vibe product set up on order changes it to
  setup after the first payment and keeps the previous setting for the undo.
  Products set up on acceptance or never are left as they are.
- Paid server products imported before 0.9.0-rc.12 are also set up on order,
  so WHMCS creates the server before the invoice is paid. Updating the module
  does not change them. Review them in **Billing safety** and move them to
  setup after the first payment, unless delivering before payment is your
  policy.
- The button that creates the optional free test product on the setup page
  works again, and that product creates its server only when an administrator
  accepts the order. WHMCS lets a client order a hidden product by its direct
  link, so a free product must not be set up on order.

## 0.9.0-rc.12

This release candidate adds GPU on demand and AI models, paid by usage with
the WHMCS credit of each customer, and fixes the service lifecycle, the sale
safety of the catalog and a few administration details.

### Added

- Two new product types sell GPU on demand (`gpu`) and AI models (`ai`).
  Activation is free and opens the customer's usage account at BladeCP, and
  the customer creates machines and model keys in the panel. A client can have
  one service of each type.
- The module reports each customer's WHMCS credit to BladeCP and removes every
  closed hour of usage from it, with the BladeCP reference in the credit log.
  A reference already in the log is never removed again, and a credit that
  does not cover the hour is removed only up to what exists.
- Two module cron tasks report the credit and remove the hourly usage, and
  they share one lock per client.
- The client area shows the available credit, a link to the native
  **Add Funds** page and an **Open panel** button. The administration tab of
  the service shows the spend, the wholesale cost, the editable limits and the
  machines or model keys, and GPU services also have a
  **Hibernate all machines** button.
- WHMCS sends customer emails in English, Portuguese and Spanish when the
  credit runs low, when machines are hibernated for lack of credit and when
  prices change. A Product/Service template with a fixed name replaces the
  default message and receives usage merge fields.
- A client area theme can declare `bladecpUsageEmbedded` in its `theme.yaml` to
  show the GPU and AI summary without the module card.
- These products are sold only when the partner has wallet balance, the
  product is open in the partner catalog, **Add Funds** is enabled, the client
  currency is BRL, USD or EUR and the client has no other service of the same
  type.
- **Diagnostics** shows the partner balance, the last credit report and debit,
  the debits waiting for confirmation, the **Add Funds** setting and any
  missing API key scope.

### Fixed

- Suspend, unsuspend, terminate, cancel and change package read the current
  state of the service first. Suspending, unsuspending and suspending again on
  the same day now reaches BladeCP every time, a service already in the
  requested state completes without a new request, and an answer that does not
  confirm the new state is reported as an error.
- Any answer outside the 2xx range, including redirects, is treated as an
  error instead of a success.
- Status notices never reopen a service marked as `Terminated`, `Cancelled` or
  `Fraud` in WHMCS.
- The daily task only closes the sale of a product after BladeCP confirmed the
  catalog. A product closed only because its last confirmation expired opens
  again with the next confirmation, and an order that is already paid is
  always delivered.
- Imported paid products are delivered after the first payment. Only free
  products are delivered when the order is placed.
- With more than one BladeCP account in the same WHMCS, the sale check and the
  suggested prices of a product use the account of its server group.
- A Dedicated server waiting for manual delivery is updated by status notices
  and by reading its current state, so suspension works once it is delivered.
- The Vibe support page opened from a link asks the administrator to confirm
  before it continues.
- The legacy Vibe Free sign-in return works when the server module answers the
  client area.
- The **BladeCP Components** product setting is read by provisioning and by the
  administration panel.
- Connecting the webhook again removes the previous endpoint from BladeCP.
- The **Cancel now** and **Cancel at cycle end** buttons follow the
  administrator language (English, Portuguese and Spanish).

### Removed

- The Vibe credit purchase action is gone, because it pointed to a product
  type that does not exist.

## 0.9.0-rc.11

This release candidate refreshes the screenshots of the public documentation.

### Changed

- Each README shows eight current screens of the addon in its own language:
  overview, configuration, plans, pricing, components, client area, migrations
  to review and diagnostics. The marketplace, operations and client service
  captures leave the READMEs.
- The screenshot contract allows captures from a production WHMCS that runs the
  module, showing only the addon area and nothing that identifies the
  installation.

## 0.9.0-rc.10

This release candidate polishes four administration screens of the addon and
opens it in Portuguese under every name WHMCS gives the Portuguese pack.

### Fixed

- The module cron card in **Diagnostics** shows the last run, the waiting
  tasks and the oldest task as cards, the recommended command in a code box,
  the activation buttons in one row, and the email alert as a switch.
- **Migrations to review** shows the reseller suggestion setting as a switch
  with its explanation, and an empty review as an empty state.
- **Pricing** names the billing cycles in the administrator's language.
- **Operation** says that a service has no due date, as free plans do, instead
  of showing `0000-00-00`.
- The addon opens in Portuguese when the WHMCS Portuguese pack is named
  `portugues-br`, `portugues` or `portuguese-pt`, in the administration and in
  the client area. Those installations saw it in English.

## 0.9.0-rc.9

This release candidate limits the package to the production BladeCP
environment, documents the module cron as the scheduler requirement and moves
the public hygiene gate to generic rules.

### Changed

- The package knows only the production BladeCP environment. The setup wizard
  accepts production API keys and derives `api.bladecp.com`, and the
  destinations of sign-in, support, Vibe, the Vibe prompt card and partner
  logos are allow-listed for production hosts only.
- The API key hint of the setup form names only the server address detected
  from the key.
- The scheduler requirement is the module cron, run every minute from the
  server crontab. The standard WHMCS cron keeps WHMCS billing automation and
  the native usage update, and rescues the module tasks if the module cron
  stops. The compatibility, configuration and troubleshooting guides and the
  three READMEs describe it this way.
- The public structure and hygiene gate, `scripts/check-public-tree.sh`, and
  the public regression checks, `tests/run.php`, apply generic rules to every
  public file, code included: BladeCP hosts must belong to the public
  production allowlist, e-mail addresses must use a reserved example domain or
  `bladecp.com`, and IPv4 addresses must belong to special-purpose ranges.

### Fixed

- The configuration guide states that unsuccessful federated logout
  deliveries are retried by the module cron every minute.

## 0.9.0-rc.8

This release candidate gives the addon a cron of its own, bills migrations
made with the cPanel Migrator in WHMCS and adds the optional Fast Deploy
client flow.

### Added

- A module cron, `modules/addons/bladecp/cron.php`, run every minute from the
  server crontab. Federated logout, the Vibe welcome, cPanel Migrator billing
  and the migration commercial bridge run every minute, and the daily
  synchronization once a day. Each task has its own lock, time budget and
  error record, so one failing task does not stop the others.
- Module cron status in the **Diagnostics** tab: last run, pending work, the
  exact command with a copy button, an optional email alert when the cron
  stops, and an action that adds or removes only the module's own crontab
  line.
- cPanel Migrator billing. Migrations made by the cPanel Migrator with the
  key of a server become native WHMCS services of the right client, linked
  to the migration, so they are billed in WHMCS. The setting is per server,
  on by default, invisible to clients and independent of Fast Deploy.
- Account confirmation in the client area: when a migrated account is not
  yet known to WHMCS and its holder started the migration, the customer
  confirms the account after signing in.
- **Migrations to review** in the addon, where an administrator chooses or
  creates the client of a migration that could not be billed automatically.
  The same screen lists linked migrations with their phase, commercial state
  and last decision.
- Fast Deploy, an optional client area flow to migrate a site from a full
  cPanel backup to a plan and location of the partner catalog, with plan
  details, commercial badges, migration history and safe recovery.
- One Fast Deploy commercial policy per server, for all of its plans: pay
  before migrating, migrate and pay to activate, or migrate and try, each
  with a configurable number of days.
- An optional Vibe prompt card on the client homepage, enabled per server and
  off by default.
- An optional WordPress Toolkit page in the client area for eligible
  services, enabled per server and off by default.
- An **Open control panel** action on the client area page of an active
  Stack Container service, through the native single sign-on action.

### Changed

- Services for linked migrations, created by the importer, the administrator
  review or the customer confirmation, no longer go through a WHMCS order, so
  store checkout hooks and fraud checks are not triggered. Fast Deploy
  purchases made by the customer keep the regular order.
- A migration counts as complete once the destination serves the site.
  Pointing the domain is optional, and activation, the trial and the first
  invoice start at that point.
- Each commercial decision of the bridge, such as a trial started, a service
  activated, an invoice issued, a suspension or a skipped step with its
  reason, is recorded in the WHMCS activity log without personal data.
- The addon **Client area** tab groups the Vibe prompt card, Fast Deploy,
  WordPress Toolkit and cPanel Migrator billing settings per server.
- Vibe plan diagnostics explain what blocks a plan, the free plan state and
  the result of each catalog synchronization, including import counts.
- The scoped Vibe support entry checks native WHMCS administrator
  permissions, also starts when an administrator is logged in as the client,
  and confirms before switching to another customer.
- Vibe sign-in transitions show continuous progress and follow the contrast
  of the client area theme.

### Fixed

- Checkout and product configuration stop a cart whose component combination
  or choice has left the BladeCP catalog, before any charge.
- Fast Deploy due dates, including the first invoice and the end of a trial,
  use the time zone of the WHMCS installation instead of UTC.
- Marketplace substrate invoices show the correct due day.
- BladeCP product configuration styles no longer affect other products.
- A linked migration always uses its own service, even when an older closed
  reservation exists for the same request.
- Vibe activation recovers from temporary identity exchange failures and
  keeps its correlation when an API response is lost.
- Vibe client access and the support entry accept WHMCS releases whose
  native CSRF check returns no value.
- Client area messages of the Vibe activation and commercial flows, Fast
  Deploy, WordPress Toolkit, cart checks and single sign-on, and several addon
  screens, now follow the customer or installation language instead of always
  showing Portuguese.

### Security

- Ownership of a migrated account is proven only by an Active or Suspended
  cPanel service already held in WHMCS for the same server and account.
  cPanel can reuse usernames, so terminated, cancelled or never provisioned
  services are not accepted, and an unproven owner never receives a service.
- Clients created in **Migrations to review** require the full WHMCS
  registration and receive no welcome email.

## 0.9.0-rc.7

### Added

- Added a scoped administrative support entry for eligible Vibe services.
  Authorized operators authenticate with their own BladeCP account before
  access is granted.

### Security

- The support entry verifies the selected service and uses short-lived,
  single-use navigation data. Existing customer sign-in flows remain unchanged.

## 0.9.0-rc.6

This release candidate adds an opt-in federated sign-in flow for Vibe.
Existing installations retain their current behavior until explicitly enabled.

### Added

- Server-specific signing keys, encrypted through native WHMCS facilities,
  with public registration, key rotation and capability checks.
- Automatic continuation from an authenticated account owner's client area,
  with browser-bound, short-lived and single-use authorization.
- Durable logout delivery with retry after temporary network failures.

### Security

- Administrative impersonation cannot authorize a federated customer session.
- Existing identities require ownership verification before linking.
- Credentials, authorization codes and private signing keys are redacted from
  module diagnostics.

## 0.9.0-rc.5

This release candidate adds the authorized Vibe reseller lifecycle and makes
the saved API connection state explicit throughout the administration addon.

### Added

- Dedicated Vibe account creation, plan changes, suspension, reactivation,
  termination and single sign-on through the Customer API.
- Vibe catalog readiness, service correlation fields and lifecycle webhook
  handling.
- Automatic validation of the saved Server credential when an administrator
  opens the connection or overview screen.

### Changed

- Connection summaries now distinguish a validated credential, a rejected or
  revoked credential, temporary API unavailability and missing configuration.
- Administration banners and onboarding readiness use API health instead of
  treating the existence of a Server record as a working connection.

### Fixed

- A revoked or replaced API key no longer leaves the connection card with a
  misleading healthy appearance.

## 0.9.0-rc.4

This release candidate expands the public administration experience and
strengthens the curated release workflow introduced in `0.9.0-rc.3`.

### Added

- Native administration-addon translations for English, Portuguese (Brazil),
  and Spanish.
- A Spanish README and complete localized screenshot sets for all three public
  languages.
- Localized public screenshots for pricing, marketplace, operations and
  diagnostics, and the client service view.

### Changed

- Public compatibility guidance now describes supported WHMCS and PHP release
  families without imposing the versions used by one validation environment.
- Public documentation and release rules now require coherent WHMCS and addon
  language, the production API hostname, and neutral demonstration data.
- Administrative views now use the selected WHMCS language consistently.

### Fixed

- Public-tree validation now checks the complete localized screenshot matrix
  portably across supported maintainer environments.
- Configured-server summaries no longer expose internal WHMCS record IDs.

## 0.9.0-rc.3

First public release candidate for BladeCP for WHMCS. This pre-release is
intended for partner validation before the first stable version.

### Added

- Public release documentation for installation, security reporting, and
  contribution guidance.
- A curated public package layout for GitHub distribution.
- Client-area language support for English, Portuguese (Brazil), and Spanish.

### Included

- Provisioning support for BladeCP Stack Container, Edge Cloud, and Dedicated
  products through WHMCS.
- An optional administrative addon for setup, catalog management, webhooks,
  configurable options, and operational views.
- Compatibility validation with WHMCS 8.13.3 and WHMCS 9.0.6.

### Improved

- More reliable synchronization between a selected component combination and
  the native WHMCS order summary.
- Clearer handling of simple and composable product choices when importing and
  configuring catalog products.

## Earlier versions

Earlier development history is intentionally not reproduced in this public
changelog. This release establishes the independent public version history.
