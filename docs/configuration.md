# Configuration

## Create the server record

In WHMCS, open **Setup > Products/Services > Servers** and add a new server
using the `bladecp` module. Configure the production connection as follows:

| Field | Value |
| --- | --- |
| Hostname | `api.bladecp.com` |
| Secure | Enabled |
| Access Hash | BladeCP API key |

Enter the API key in **Access Hash**, not in a product field or addon setting.
Use `api.bladecp.com` as the public production host. An empty hostname also
defaults to production, but explicitly configuring the hostname is clearer and
recommended.

Save the server and use WHMCS's connection test before assigning it to
products.

## Create products

Create a WHMCS product, select `bladecp` as the module and assign the server
record. Set the required module options in this order:

1. **BladeCP Product Type**
2. **BladeCP Plan**, except for GPU and AI models
3. **Components**, when applicable

The optional addon can import available plans and create matching WHMCS
products. It can also manage component combinations and configurable options.

## Dedicated services

Dedicated services use a manual lifecycle. Create, suspension, changes and
termination must be coordinated with the BladeCP operations process. Do not
expect the module to automate physical server allocation or release.

### Open the Panel from the admin area

On the page of a Stack Container or Edge Cloud service in the WHMCS admin
area, the single sign-on button opens the BladeCP Panel of that service in a
new tab, with your own partner access. The administrator needs no BladeCP
account and does not sign in as the customer.

Before the first use:

- Activate the BladeCP addon.
- In **Addons > BladeCP > Configuration**, select the server of the service
  and, under **Automatic Vibe access**, generate the installation key,
  register the public data with BladeCP and enable it. The same key signs
  the Vibe support access and this Panel access.
- Set the WHMCS **System URL** to an HTTPS address.
- Use an active administrator whose role can view client services and
  perform module commands.

The new tab confirms the WHMCS administrator session with a POST protected
by the WHMCS form token. Only then WHMCS signs a short proof for that
service and asks BladeCP for a single-use code, which goes to the Panel in a
POST body. The code never appears in an address, and the Module Log keeps
only the Panel address and its expiry. The client area keeps the customer's
own single sign-on, including after Login as Owner.

## Vibe

Eligible Vibe plans can be imported and assigned to the `bladecp` server
module. The module stores the returned **BladeCP Vibe Account ID** on the
service, then uses it for lifecycle actions and single sign-on. Vibe plans do
not use locations, infrastructure components or provider AI credentials in
WHMCS.

### Paid Vibe plans and payment

A paid Vibe plan is delivered only after WHMCS records its payment. The module
reads the commercial right of the service from WHMCS before it creates,
reactivates or changes the plan, and before every sign-in: the paid invoice of
its order with this service on it, a paid upgrade into the current product, a
paid renewal, an order with nothing to pay, a free product or billing cycle,
or an administrator's exception. An Active status alone is not enough, so a
service set active before payment does not open the paid plan.

Paid Vibe products are imported with setup after the first payment. When an
order is paid later, the module creates the service once. To deliver one
service without payment, open it in the admin area, use **Authorize without
payment** and run **Create**. **Remove authorization without payment** takes
the exception back. Both actions are recorded in the activity log with the
administrator who ran them.

**Addons > BladeCP > Diagnostics > Billing safety** lists paid products set up
on order and counts active paid Vibe services without a confirmed payment.
**Set up after payment** moves the Vibe products, and **Set up servers after
payment** moves the server products. Each action changes only new orders, keeps
the previous setting and can be undone.

Server products imported before 0.9.0-rc.12 are set up on order: WHMCS creates
the server before the invoice is paid, and updating the module does not change
that. Move them unless delivering before payment is your policy.

### Optional Vibe prompt card

In **Addons > BladeCP > Client area**, enable **Show the Vibe prompt card**
for the server selected in Configuration. The option defaults to off and is
stored separately for each server. Disabling it removes the homepage card;
it does not disable existing Vibe services or sign-in routes.

The initial card supports a single visible, non-retired Vibe Free offer and
one usable server in that product's server group. The selected catalogue
context must match that server. It is shown to the account Owner when they
have no Vibe service or one matching Pending/Active Free service. Existing
Free history, ambiguous services and an Active/Pending paid Vibe service do
not receive this acquisition card. Administrator impersonation can only use
an existing, bound, eligible Free service through the normal support flow.

The customer can enter up to 5,000 characters, select Build or Plan, enable
Deep thinking and attach one JPEG, PNG, WebP, GIF or AVIF image up to 8 MiB.
Six suggestions provide starting text. Enter sends the idea; Shift+Enter
adds a line. Image requirements appear in a keyboard-accessible help tooltip.
The browser sends the content directly to Vibe. WHMCS receives only the
short-lived continuation token. Text and images are not stored in WHMCS.
The homepage uses local eligibility information; the existing activation
route still confirms live availability and identity before granting access.

Sending requires HTTPS, browser cookies and a WHMCS origin authorized by
Vibe. Enabling the option does not register that origin. An HTTP localhost
can display the card for layout review, but cannot send ideas. Errors keep
the entered content in the current page. Reloading or leaving the page
clears that content. The card does not offer a separate skip action.

Voice dictation starts only when the customer clicks the microphone. It
requires HTTPS, a compatible browser speech service and microphone permission.
Typing remains available when dictation is unsupported or permission is denied.
The browser speech service performs transcription; the module does not store
audio. The idea can be reviewed before sending.

Neutral card surfaces follow the template, with indigo accents for the composer.
A theme can set `--bcp-vibe-accent` on the card to match its brand. Its composer
controls and inline icons are supplied by the module. Six suggestion pills
share one row on desktop and wrap on smaller screens.
The prompt and suggestions have lightly tinted backgrounds. Hovering or focusing
the composer reveals a subtle animated border and shadow; reduced-motion
preferences keep the border static.

The card uses the native `ClientAreaHomepage` extension point. Themes must
render `addons_html` on the client homepage. It was validated on WHMCS 9.0.6
with Nexus and a child theme that retains this extension point, including a
mobile viewport. Themes that omit it will not show the card automatically.
The module does not edit theme files or add a second fallback page.

### Optional federated sign-in

Federated sign-in is disabled by default. Installing an update does not enable
it or replace an existing sign-in method. Enable it only after the connected
BladeCP service supports the protocol and the installation is registered.

In the addon's Configuration screen, select the correct server and generate
its signing key. WHMCS encrypts the private key locally. Register only the
displayed public registration with BladeCP, then confirm activation. The
module checks remote capabilities before enabling the flow. API credentials
and signing keys have separate purposes and must not be reused.

Customers start from their own authenticated WHMCS client area. Administrator
impersonation is not a customer identity proof. An existing, unlinked identity
may require one ownership verification before subsequent automatic access.

Disabling the local option stops new federated access. Revoking an installation
in BladeCP also invalidates its existing access when the authority is checked.
Key rotation disables local sign-in until the new public key is registered and
activation is confirmed again.

Keep the module cron running. Customer logout attempts revocation
immediately; unsuccessful deliveries are retained and retried by the module
cron every minute.
During a network outage, revocation is not instantaneous. Do not interpret a
successful browser handoff as confirmation that the customer reached Vibe.

## GPU on demand and AI models

The `gpu` and `ai` product types sell GPU machines and AI models paid by
usage. Each customer pays with the credit of the WHMCS client account: BladeCP
measures the usage, stops new usage beyond that credit and asks the module to
remove each closed hour from the credit. There is no usage invoice.

Before selling them:

- BladeCP opens GPU and AI models for every active partner account; there
  is nothing to request. Your partner wallet needs balance. The API key of the server record needs the
  scopes `usage:read`, `usage:write`, `usage:lifecycle` and `usage:sso`; keys
  created before these products existed must be replaced with a new partner
  key.
- Enable **Add Funds** in **Setup > General Settings > Credit**. Customers add
  credit with the native WHMCS page, and the module sends that page to BladeCP
  as the place to add funds.
- The client currency must be BRL, USD or EUR.
- Run the module cron (below). It reports the credit and removes the hourly
  usage every minute.

Create one free product per type, select `bladecp` as the module and set
**BladeCP Product Type** to `gpu` or `ai`. These products have no plan,
location or components. A client has at most one service of each type; the
cart refuses a second one and a currency outside BRL, USD and EUR.

Activation opens the customer's usage account at BladeCP, or enables the second
type on the same account. No machine and no key is created by WHMCS: the
customer creates them in the panel opened by **Open panel**. When the customer
has not linked a BladeCP sign-in yet, the service waits and the client area
asks the customer to link the account once.

Suspend, unsuspend and terminate act only on the type of the product. The
administration tab of the service shows the account, the credit reported, the
spend, the last 30 days with your wholesale cost, the machines or model keys,
and the limits you can edit: daily and monthly spend and, for GPU, machines
running at the same time. GPU services also have a **Hibernate all machines**
button.

How the credit is used:

- The module reports each customer's credit to BladeCP when it changes (paid
  invoices, payments, opening the client area) and at least every five
  minutes. BladeCP never turns this credit into a BladeCP balance.
- For each closed hour, the module removes the amount from the credit with a
  line such as `GPU and AI 12/09 17:00 to 18:00 UTC, ref. 1a2b3c4d` in the
  client credit log, then confirms it to BladeCP. The reference is checked in
  the credit log first, so the same hour is never removed twice.
- When the credit does not cover an hour, the module removes only what exists
  and reports the difference. The module never adds credit and never removes
  more than the credit.

Emails to the customer leave through WHMCS, in the customer language: credit
running low, machines hibernated for lack of credit and price changes. They
need the webhook connected (below). To send them with your own layout, create
a **Product/Service** email template in WHMCS with one of these names, plus
its translations; while a template is missing or disabled, the module sends
its default message:

- `BladeCP Usage Credit Low`
- `BladeCP Usage Machines Hibernated`
- `BladeCP Usage Price Change`

Besides the usual WHMCS fields, these templates receive:

| Field | Content |
| --- | --- |
| `{$usage_available}` | Credit available to spend, formatted in the client currency |
| `{$usage_hours_left}` | Hours left at the current pace (credit low; may be empty) |
| `{$usage_hibernated_machines}` | Machines hibernated (machines hibernated) |
| `{$usage_changes}` | List of changes, each with `subject` and `effective_from` (price change) |
| `{$usage_effective_from}` | First date of the price change |
| `{$usage_addfunds_url}` | Link to **Add Funds**, empty without an HTTPS System URL |
| `{$usage_panel_url}` | Link that opens the panel of the service |

A client area theme that already shows the credit, **Add Funds** and **Open
panel** around the module output can declare it in its `theme.yaml`; the
module then shows only its figures, without its own card:

```yaml
properties:
  bladecpUsageEmbedded: true
```

The Diagnostics tab shows the partner balance, the last credit report, the last
debit, debits waiting for confirmation, the Add Funds setting and missing key
scopes.

## Webhooks

The addon can register a webhook endpoint so BladeCP can reflect service
status changes in WHMCS. The endpoint must be publicly reachable over HTTPS.
Use a valid TLS certificate and ensure that any firewall, reverse proxy or
web application firewall permits BladeCP webhook requests.

Keep the webhook signing secret private. If the endpoint is moved, connect the
webhook again before disabling the old address: the new endpoint is registered
first and the previous one is then removed from BladeCP.

Status notices never reopen a service that WHMCS already marks as
`Terminated`, `Cancelled` or `Fraud`. A cancelled service may still move to
`Terminated`.

GPU and AI models use the same endpoint for account changes, credit warnings,
price changes and the notice that hourly debits are ready.

## Usage cron

Usage updates and WHMCS billing automation come from the standard WHMCS cron,
which calls the module once per server for usage. Configure it according to
your WHMCS installation requirements. The module cron below runs the module
tasks and does not replace it: keep both.

## Module cron

The addon runs its light queues every minute and its daily synchronization
once a day from its own cron. Add this line to the crontab of the user that
runs the WHMCS PHP, with the PHP binary of your server and the path of your
installation:

```text
* * * * * php -q '/path/to/whmcs/modules/addons/bladecp/cron.php'
```

The Diagnostics tab of the addon shows the exact command for your server and a
button to copy it. When the server allows it, a button adds or removes only
this line in the crontab and keeps every other line. The script runs from the
command line only; a web request receives a 404.

For GPU and AI models, two tasks report the credit of each customer and remove
the closed hours from it. Both use the same lock per client, so a credit report
never leaves between a removal and its confirmation.

Each task has its own lock, time budget and error record, so one failing task
does not stop the others. If the module cron stops, the WHMCS cron runs a
limited rescue: the queues after 15 minutes without a heartbeat and the daily
synchronization after 36 hours without a success. The addon can also email
administrators through a WHMCS system notification when the module cron
stops.
