# Polkurier Sylius Plugin

**Polski:** [README.md](README.md)

[Polkurier.pl](https://www.polkurier.pl) integration for [Sylius](https://sylius.com) shops: creating shipments
from orders, mapping shipping methods to carrier services, labels and shipment tracking.

## Requirements

| Component | Version |
|---|---|
| PHP | ^8.4 (PHP 8.3 is no longer supported) |
| Sylius | ^2.3 |
| Database | MySQL / MariaDB (on any other platform the plugin migrations abort with a message) |
| Sylius state machine adapter | `symfony_workflow` (the Sylius default) — required by the safeguard that guards order completion with a pickup point method (the checkout listener listens to Symfony Workflow events). With the winzou adapter the plugin works, but the `complete` safeguard and the clean-up of shipment points are not active; validation of the shipping step and of order completion works (details: [Pickup point at checkout](#pickup-point-at-checkout)) |
| Polkurier.pl account | active, with an API token |

PHP extensions (source: the plugin's `composer.lock` and its dependencies — Sylius 2.3, Symfony, the Polkurier SDK,
Halite; the list was verified for the lockfile versions, not for every future version of a dependency):

- **required** (Composer refuses to install without them): `ctype`, `dom`, `exif`, `fileinfo`, `filter`, `gd`, `hash`,
  `intl`, `json`, `mbstring`, `openssl` (JWT in Sylius: `lcobucci/jwt`, `lexik/jwt-authentication-bundle`; also
  TLS), `simplexml`, `sodium` (encryption of API tokens through Halite), `xml`, and for the database connection
  `pdo_mysql`;
- **recommended**: `curl` (a faster and more reliable HTTP client for Symfony and Guzzle than PHP streams), `opcache`
  (production performance), `apcu` (application cache) and `iconv`.

Without `sodium` a token cannot be saved (see [Troubleshooting](#troubleshooting)).

## Installation

```bash
composer require polkurier/sylius-plugin
```

The plugin has no Symfony Flex recipe of its own, so perform steps 2–3 by hand (the test application in the plugin's
development repository does the same in `tests/TestApplication/config`; the Composer package has no `tests/` directory):

1. Check the bundle registration in the shop application's `config/bundles.php`. In a shop with Symfony Flex (as in
   Sylius-Standard) `composer require` adds this entry itself (an auto-generated recipe); without Flex add
   it by hand. The entry must appear exactly once:

   ```php
   Polkurier\SyliusPlugin\PolkurierSyliusPlugin::class => ['all' => true],
   ```

2. Import the plugin configuration (the Twig hooks of the admin panel and of the shop's pickup point block; the
   bundle registers its migrations itself), e.g. in
   `config/packages/polkurier_sylius.yaml`:

   ```yaml
   imports:
       - { resource: "@PolkurierSyliusPlugin/config/config.yaml" }
   ```

   Keep the installation settings (`polkurier_sylius:`, [below](#installation-settings)) in the same file; all of them
   have default values, so the import alone is enough to start.

3. Import the admin panel routes, e.g. in `config/routes/polkurier_sylius.yaml`:

   ```yaml
   polkurier_sylius_admin:
       resource: "@PolkurierSyliusPlugin/config/routes/admin.yaml"
   ```

   The routes must lie within the admin firewall (`sylius.security.admin_regex`) so that a user who is not logged in is sent
   to the login page. Regardless of the prefix and the firewall, the plugin itself requires the `ROLE_ADMINISTRATION_ACCESS` role on
   every `polkurier_sylius_admin_*` route — outside the firewall the request gets 403. The plugin defines no shop routes;
   the file `@PolkurierSyliusPlugin/config/routes/shop.yaml` may be imported (the test application does so), but
   it changes nothing.

4. The API token encryption key. The plugin encrypts tokens in the database with the key from the file pointed to by
   `polkurier_sylius.encryption.key_path`, by default the same one Sylius uses to encrypt payment data
   (`SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH`). Sylius-Standard sets this variable in the `.env` file to
   `config/encryption/test.key` — a key published in its repository. Outside a development environment point to
   your own file (a server environment variable or `.env.local`, e.g.
   `SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH=/path/outside/the/repository/payment.key`) and, if it does not exist yet,
   generate it:

   ```bash
   bin/console sylius:payment:generate-key
   ```

   The command creates the file with permissions derived from the umask (with a typical `022` readable by everyone) — restrict it to the application user (e.g. `chmod 600`;
   `polkurier:diagnose` warns about permissions that are too broad).
   Keep the key file outside the repository and outside the database, but in the backup: without it the stored tokens
   cannot be read. Replacing the key without re-encrypting the tokens (and the payment data, with a shared
   key) disables the integration. A missing or wrong key blocks saving a token in the panel; the plugin never saves
   a token as plain text.

5. Run the database migrations (the plugin registers its own migrations in the namespace
   `Polkurier\SyliusPlugin\Migrations`; they create tables with the `polkurier_` prefix):

   ```bash
   bin/console doctrine:migrations:migrate
   ```

   The plugin migrations are prepared for MySQL/MariaDB.

6. Install the plugin's public assets (the checkout script in `public/bundles/polkuriersyliusplugin/`). Composer usually does
   this after installation; by hand:

   ```bash
   bin/console assets:install
   ```

   Without this step the shipping step of the shop shows the pickup point block for every method with a point at once, instead of
   only for the selected method.

7. Interactive admin panel components. The plugin requires `symfony/ux-live-component` (and `symfony/ux-icons`) in version
   at least 2.36.5 or 3.9.1 (Symfony UX security fixes of 2026-12-16). Releases older than 2.36.3 and 3.8.1 also served
   the admin panel components through the default `/_components` route, outside the admin panel access rule. Composer
   refuses to install with a version older than required. If the shop
   imports the default `/_components` route (`@LiveComponentBundle/config/routes.php`) and does not use live components
   outside the Sylius admin panel and shop, you can remove that import — Sylius has its own component routes
   for the admin panel and the shop. After every update of `symfony/ux-live-component` rebuild the shop's frontend assets
   (e.g. `yarn build`), otherwise the script in the browser does not match the server version.

The package is published on [Packagist](https://packagist.org) from the repository
[`Polkurier/polkurier-sylius-plugin`](https://github.com/Polkurier/polkurier-sylius-plugin) (versions are `X.Y.Z` tags,
changes: `CHANGELOG.md`).

## Configuration

By default the plugin runs in `mock` mode: it does not connect to Polkurier, and results (e.g. the connection test) are marked
as simulated.

A channel is configured in the **Polkurier** section of the admin panel, usually in this order:

1. required to create an order: the [Polkurier account](#polkurier-account-per-channel-admin-panel),
   [shipping method mappings](#mapping-shipping-methods-to-polkurier-services), a [sender](#senders)
   and a [parcel template](#parcel-templates);
2. for cash on delivery: [cash on delivery payment methods](#cash-on-delivery-payment-methods) and a
   [bank account](#bank-accounts);
3. optional: [shipping defaults](#shipping-defaults) (without them the built-in values apply)
   and a [label address](#label-addresses).

Senders, parcel templates, bank accounts, label addresses and shipping defaults belong to the channel, not to the
environment: switching between sandbox and production does not change them. The channel of a record cannot be changed
after saving, and the name must be unique within the channel (up to 64 characters). The lists of these screens are
filtered by channel.

### Polkurier account per channel (admin panel)

**Polkurier → Polkurier API accounts** in the Sylius panel. Each channel has its own settings with two independent profiles,
**sandbox** and **production**, each with an API address, a login and a token:

- new settings always start in the sandbox environment; switching to production requires ticking the confirmation
  at every switch and a complete production profile; the plugin never switches the environment by itself;
- the token is a write-only field: an empty field keeps the stored token, a typed token replaces it, and a separate
  checkbox deletes it; the token is neither displayed nor returned by the form;
- when another administrator saved the channel settings in the meantime, saving the older form is refused
  (a message and the form with the current values); nothing is silently overwritten. The forms of senders, parcel
  templates, bank accounts, label addresses, shipping method mappings and shipping settings work the same way;
- the API address must have exactly the scheme, host and port of one of the `default_urls` or point to an entry
  of `additional_allowed_hosts` (`host` or `host:port`) and use https; http only for additional hosts
  with `allow_insecure_http: true`;
- the **Connection test** card (buttons **Test sandbox profile** and **Test production profile**) checks the saved
  profile of the selected environment (`heartbeat`, then `test_auth_api`) — read-only methods only; in `mock` mode the result is clearly marked as a simulation;
- deleting a channel deletes its Polkurier settings together with the tokens;
- changes of the environment and of the credentials go to the log on the `polkurier` channel (without the values).

The panel is interactive (Symfony UX Live Components from the Sylius admin panel build; the plugin requires no rebuild of
the admin panel or shop frontend). The plugin's own scripts are static files without inline code, loaded only on the
shipment draft page and, with the points map switched on, on the sender edit page (see "Admin panel pages" in
[Installation settings](#installation-settings)):

- choosing production immediately shows a warning and the confirmation field, and going back to sandbox shows a notice; nothing
  is saved before you click "Save", and the typed login, address and token are neither sent when the form is
  refreshed nor overwritten by it;
- **Connection test** and **Fetch services** work without reloading the page: the result and the summary of the fetched lists
  appear in the card; Polkurier is called only after a click, never when the page is displayed;
- **Map a shipping method** opens the mapping form with the channel preselected;
- without JavaScript every action works as a plain form (the result is shown in a message after the page reloads).

A "sandbox" profile pointing to the production Polkurier server is allowed: whether orders are test orders is decided by the
mode of the Polkurier account, and the connection test does not check that mode.

### Mapping shipping methods to Polkurier services

**Polkurier → Shipping method mapping**. Shipping methods are created with Sylius tools; the plugin assigns a Polkurier
service to an existing channel method: one delivered to a pickup point (e.g. `INPOST_PACZKOMAT`) or
a courier one, to the recipient's address (e.g. `DPD`). The kind of mapping follows from the service; it is not chosen by hand.
A mapping to a pickup point service tells which methods require a point in the shop: the shipping step shows a point selection
block for such a method, and without a valid point (the right network, the country of the shipping address, the active environment of the channel) it
does not let the step, the order completion in the shop or through the API pass (a 422 response). On the `http` transport the point is
chosen on the Polkurier points map; on the `mock` transport the block offers simulated points (details:
[Pickup point at checkout](#pickup-point-at-checkout)).

The chosen point is visible read-only on the order summary step in the shop and next to the shipment on the order page
in the admin panel (with the "simulation" and "Sandbox" markers). Both blocks are the `polkurier_pickup_point` hookable
under the hooks `sylius_shop.checkout.complete.content.form.summary.statuses.shipments.list`
and `sylius_admin.order.show.content.sections.shipments.item.general`; a shop can turn them off with `enabled: false`.

1. In the channel's Polkurier settings click **Fetch services (sandbox)** and/or **Fetch services (production)**. Only this button
   fetches the service list (a read-only request); displaying the panel never connects to Polkurier.
   The fetched list is stored in a cache pool (`carrier_catalog`) separately for each account and marked as
   stale after `stale_after`.
2. Click **Map a shipping method** (or "Create" on the mapping list) and choose a channel — the list of shipping methods
   and services immediately narrows to that channel. The list has two groups. **Pickup point services** — on the list
   of at least one account of the channel and with a points map known to the plugin (the built-in table or
   `additional_point_services`). **Courier services** — every channel account that lists them describes them
   as delivered to an address, without a recipient and sender point. A service that requires a drop-off point of a known
   network (e.g. `POCZTEX_PUNKT`) can be mapped too; the drop-off point then comes from the channel's [sender](#senders). Courier services appear only on a list fetched by a plugin version with
   service options (COD, insurance) — an older list has to be fetched again. The service code is not typed
   by hand.
3. Save. One method has at most one mapping in a given channel; after saving you can change the service, but not the
   channel or the method.

A mapping concerns the channel, not the environment — switching to production does not change it. The mapping list shows the
status of the service separately for each account: **available**, **not offered on the account**, **no pickup point**,
**not verified** (the account's list was not fetched or has expired in the cache), and for a courier mapping also
**courier mapping, but the service now requires a pickup point** (the account changed the service — change the mapping; until then a Polkurier order draft
without a point shows an error). The markers **method disabled**,
**method archived** and **method removed from channel** warn that the mapping stayed although the method is no
longer offered; **unknown point map** marks a service whose map provider the plugin does not know (e.g. after removing
an entry from `additional_point_services`). Deleting a channel or a shipping method deletes its mapping.

### Senders

**Polkurier → Senders**. The sender address goes into the draft of every shipment of the channel; in the draft you can
choose another sender of the same channel. A channel without a sender gives a draft error that blocks creating the order.

- **Default sender.** A channel with senders always has exactly one default: the first one saved becomes the default
  by itself, ticking **Default sender of the channel** on another moves the role to it, and the only default cannot be
  unticked. When the default is deleted, the oldest remaining sender of the channel takes over. A draft in which the
  deleted sender was chosen falls back to the default and shows a warning.
- **Data.** Contact person, street, house number, postcode, city, e-mail and phone are required. The street with the
  house and flat number must fit in 35 characters, a Polish postcode has the format `NN-NNN`, and a Polish phone number
  9 digits (with or without the `+48` prefix). The sender list does not show the person, e-mail, phone or street.
- **Drop-off point** (optional). **Drop-off point network** and **Drop-off point ID** are given together. On the edit
  page of a saved sender the **Drop-off point** card has a **Confirm point** button that checks the saved point with
  Polkurier. A confirmation counts only in the transport and environment it was made in (e.g. "Polkurier API,
  sandbox"), and saving a changed point or network resets it; a confirmation in `mock` mode is a simulation. The point
  goes into the order only with a service that takes a drop-off point of that network — with any other the plugin
  leaves it out. An unconfirmed point gives a draft warning that does not block. Only a point where a parcel can be
  dropped off (the `send` flag in Polkurier) can be confirmed; a collection-only point is rejected. The
  `INPOST_INTERNATIONAL` service takes a drop-off point of the InPost network (domestic parcel lockers).
- **Choosing on the map** (off by default, switched on by `admin_points_map.enabled: true`; see "Admin panel pages" in
  [Installation settings](#installation-settings)). In the **Drop-off point** card choose the network and click **Choose on the map**: the
  Polkurier map shows only points of that network where a parcel can be dropped off. The plugin checks the chosen point
  with Polkurier at once and saves it with its network and confirmation, and the page reloads — unsaved changes in the
  sender form are lost. If someone saved the sender in the meantime, the point is not saved. In `mock` mode the card
  lists simulated points instead of the map (also only with the map switched on). Typing the ID in
  the form and **Confirm point** always work. The map is available for a saved sender — save a new one first.

### Parcel templates

**Polkurier → Parcel templates**. A template describes the parcel the draft starts from: **Shipment type** (envelope,
box, pallet), **Pack type**, dimensions in whole centimetres (up to 1000 cm) and weight in kilograms (up to 2000 kg);
dimensions and weight must be greater than zero. The default template works like the default sender (the first one
saved, ticking **Default template of the channel**, the oldest remaining one after the default is deleted).

The draft takes the dimensions and pack type from the default template. It computes the weight from the order as the
sum of the product variant weights when every unit has a weight ("sum of the product variants"), and otherwise takes
it from the template ("weight of the parcel template"). Product weights are read in the unit set in the
[shipping defaults](#shipping-defaults). A channel without a template gives a parcels error in the draft, unless the
parcels were entered in the draft by hand (**Add parcel**).

### Cash on delivery payment methods

**Polkurier → Cash on delivery**. In each channel, mark the Sylius payment methods for which the courier collects the
amount (e.g. "Cash on delivery"). The plugin does not guess it from the method name or gateway: without the mark, the
draft of an order paid on delivery has no cash on delivery. `polkurier:diagnose` warns (`cod.<CHANNEL>`) when a channel
with Polkurier settings has no marked method.

### Bank accounts

**Polkurier → Bank accounts**. The account to which Polkurier pays out cash on delivery. It is needed when the cash on
delivery return method is **Bank transfer** — the built-in value, changed in the [shipping defaults](#shipping-defaults).
Without an account, a draft with such cash on delivery has an error. The draft field **Payout account** lets you choose
another account of the channel; without a choice the default account applies.

- **Account number**: a Polish NRB (26 digits) or an IBAN with the `PL` prefix; spaces are allowed and the check digits
  are verified. The number is stored without spaces, and the account list shows it masked.
- The default account works like the default sender (ticking **Default account of the channel**).

Since API 1.18.0 Polkurier refuses an order whose cash on delivery is returned to an account whose holder has not
submitted the ownership statement. The draft then returns to editing and its cash on delivery card shows a **Verify the
account** button: the page shows the Polkurier statement, after accepting it Polkurier sends an SMS code, and after
entering the code (and the PIN, if the account requires one) the account is verified. An account not yet in the
Polkurier account book is added there under its name from this list. The order is then created again, by hand. The
same can be done in the Polkurier panel (**Settings → Bank accounts**).

Polkurier locks bank account editing for the whole account after 5 wrong PINs in 15 minutes, so the plugin sends at most
3 PINs per 45 minutes and 7 per day per Polkurier account, shared by all accounts and channels of that Polkurier
account (every PIN sent counts). The limit uses the `rate_limit.cache_pool` pool: when it is unavailable, the PIN is not
sent (try again shortly or verify the account in the Polkurier panel).

### Label addresses

**Polkurier → Label addresses**. An address printed on the label instead of the sender's real address. **Every shipment
that uses it orders a paid Polkurier service** (according to the Polkurier price list). The address has no default flag:
it applies only once chosen in the channel's [shipping defaults](#shipping-defaults) or in the draft (the **Label
address** field; **None (print the sender address)** turns it off for that shipment).

- The address is for Poland only. Fields and limits are as for the sender, with two differences: the street with the
  numbers may have 40 characters, and the form has no country.
- When the chosen service does not support a label address, or the chosen address was deleted, the draft has an error.
- An address set in the channel's shipping defaults cannot be deleted — first choose another one there, or none. An
  address chosen only in drafts can be deleted; those drafts then have an error until another address is chosen.

### Shipping defaults

**Polkurier → Shipping defaults**. The values every draft of the channel starts from; they can be changed in the draft.
A channel has at most one row of defaults. Without it (also after deleting it) the built-in values apply: kilograms,
the description `Zamowienie {number}`, no insurance, no additional services and no label address, cash on delivery
settled on the standard term and returned by bank transfer, no carrier logos at checkout.

- **Unit of product weights** — kilograms or grams, in which the shop enters variant weights. A wrong unit multiplies
  or divides the weight of every parcel by 1000.
- **Cash on delivery settlement term** (**Standard**, **1 business day (surcharge)**, **4 business days (surcharge)**)
  and **Cash on delivery return method** (**Bank transfer**, **Postal order**, **COD balance (money box)**). A bank transfer needs a
  [bank account](#bank-accounts).
- **Contents description template** — `{number}` inserts the order number. Polish letters are replaced with letters
  without diacritics, other non-ASCII characters are rejected; the description with a nine-digit number must fit in
  30 bytes.
- **Default insurance** — **None**, **Order total** or **Fixed amount** (greater than zero, at most 1,000,000 PLN).
- **Default additional services** — **SMS notification for the recipient** and **Courier brings the label**, both paid.
  The SMS is skipped when the recipient has no Polish mobile number and for the domestic UPS services and UPS Access
  Point, which accept the SMS flag but send nothing.
- **Label address** — a [label address](#label-addresses) of this channel that every draft gets (a paid service).
- **Carrier logos at checkout** — the only option that concerns the shop, not the draft: turns on the
  [carrier logo](#carrier-logos-at-checkout) next to the shipping methods on the channel's shipping step and order summary. Off by default.
- **Shipment tracking in the customer account** — shows the customer the status, waybill number and carrier link on the
  order page; see [Customer shipment tracking](#customer-shipment-tracking). Off by default.
- **Mark the Sylius shipment as shipped** and **Send the customer the Sylius shipping e-mail** — the channel's order state
  rule; see [Marking the Sylius shipment as shipped](#marking-the-sylius-shipment-as-shipped). Default: "Never".

### Pickup point at checkout

The flow on the `http` transport:

1. In the shipping step the customer selects a method with a mapping and clicks **Choose a point on the map**. Only this click
   fetches the map token from Polkurier and loads the map widget from the map host of the channel's environment; merely displaying the step
   does not connect to Polkurier.
2. After a point is indicated on the map, the shop server confirms it with Polkurier (network, country) and saves it with the
   cart's shipment. Confirmed points and map tokens are stored in `checkout.cache_pool`.
3. The shipping step, order completion and completion through the API check the point again under the current rules:
   a change of the shipping address country, a change of the service in the mapping to a service of another point network, switching the channel's environment
   or going from the `mock` transport to `http` (a simulated point) makes a point
   saved in an open cart no longer valid, and the customer has to choose it again. After the order is placed the point
   is frozen with the shipment.

Requirements:

- JavaScript enabled in the customer's browser — without it the point cannot be chosen, so an order with a pickup point
  method cannot be placed;
- the plugin's public assets (`assets:install`, installation step 6);
- a shop theme rendering the hooks `sylius_shop.checkout.select_shipping.content.form.shipments.shipment`
  and `sylius_shop.checkout#javascripts` (like the default Sylius theme).

> **The `mock` transport on a production shop:** on `mock` customers choose simulated points and can place an
> order with them. Do not create mappings on a shop available to customers while the plugin runs on the `mock` transport.

Limitations:

- there is no separate API endpoint for choosing a point — a headless shop cannot choose a point, and completing through the API
  an order with a pickup point method ends with a 422 response;
- the chosen point is shown on the [order page in the customer account](#pickup-point-on-the-customer-account) (at once)
  and in the [order confirmation e-mail](#pickup-point-in-the-order-confirmation-e-mail) once the shop includes the
  fragment; it is not shown on the order thank-you page, on the order page under the token address (also for guests), in
  the shop API or in the shipment status e-mail;
- the completion safeguard (refusing the `complete` transition for an order with a pickup point method without a valid point)
  and the removal of shipment points that the final method does not require work only with the
  `symfony_workflow` state machine adapter (the Sylius default); with the winzou adapter the validation of the shipping step
  and of completion works;
- code that completes an order bypassing checkout (e.g. an import or Sylius fixtures with orders
  loaded after the mappings were created) gets a refusal of the `complete` transition for a pickup point method without a valid point.

### Carrier logos at checkout

Once **Carrier logos at checkout** is ticked in the channel's [shipping defaults](#shipping-defaults), the shipping step
of that channel shows the carrier logo next to every shipping method mapped to a Polkurier service, between the method
name and its price. The option is off by default; a channel without shipping defaults (also after deleting them) shows
no logos. The logo follows the service of the mapping in the given channel: DPD, DHL, UPS, FedEx, GLS, InPost, Pocztex,
ORLEN Paczka, Geis (also ETL), Raben and Suus. Methods without a mapping and services of no known brand (e.g. Ambro)
show no logo. The logos ship with the plugin (`assets:install`, installation step 6) and are loaded from the shop's own
domain; there is nothing to upload and no CSP change.

The order summary on the last checkout step shows the same logo right after the method name of each shipment (hidden
there on screens narrower than 576 px, so the name and the pickup point address fit). The shipment list on the customer
account shows no logo: once the order is placed, the method's mapping may have changed and the parcel may have gone with
another service (the network logo next to the [pickup point on the customer account](#pickup-point-on-the-customer-account)
follows the point, not the mapping). A shop theme can hide the logo on the summary by disabling the `polkurier_carrier_logo` hookable under the
`sylius_shop.checkout.complete.content.form.summary.statuses.shipments.list` hook (`enabled: false`).

### Pickup point on the customer account

The customer account order page shows a "Pickup point" block below the shipment list with the point the parcel goes
to: its name (or the point id when Polkurier sends no name) and address, plus a "simulation" badge for a test point or
a simulated order (`mock` transport). With several shipments that have a point, each point is headed by the shipping method name.
When the channel has **Carrier logos at checkout** on, the logo of the point's network is shown next to it. The block is
**visible straight away**, with no channel setting; the page never calls the Polkurier API, it only reads the points
stored in the database.

- **Which point the customer sees.** Until a Polkurier order is sent for the shipment, the customer sees the point
  chosen at checkout; changes in the draft of the order (another point, another service) do not affect it. Once an
  order is sent, the customer sees the point the order was really sent to, stored when it was sent, so also after the
  order is detached ("Additional parcel") and after data retention. With several orders going to different points the
  customer sees each of them. A point other than the one chosen at checkout carries the note "The shop changed the
  pickup point chosen with the order.". An order sent by courier shows no point, and the checkout point does not come
  back then. An order whose outcome is still unknown counts as sent; once every order is cancelled, the checkout point
  comes back.
- **Orders sent before the upgrade:** the migration fills in the point only where it is certain (the stored request
  names the checkout point or the admin's point, or the slot has no admin point and a service of the point's network).
  Other such orders show no point, rather than risk a wrong address.
- The customer **never sees** the environment (sandbox), the cash on delivery information of the point or draft data.
- **The Twig function `polkurier_sylius_customer_pickup_points(order)` answers only the order's owner** (the logged-in
  shop customer); for a guest, another customer and outside the shop it returns an empty list without a query.
- **Guests** see the point only in the e-mail (below): Sylius has no page with shipments for guest orders.
- **Cost**: one extra, indexed SQL query per account order page, whatever the number of shipments; none at checkout.
- **Turning it off and themes**: the block is the `polkurier_pickup_point` hookable under the
  `sylius_shop.account.order.show.content.main.summary.statuses.shipments` hook (between the shipment list and the
  tracking). A shop turns it off in its own `config/packages/sylius_twig_hooks.yaml`:

  ```yaml
  sylius_twig_hooks:
      hooks:
          'sylius_shop.account.order.show.content.main.summary.statuses.shipments':
              polkurier_pickup_point:
                  enabled: false
  ```

  A theme that overrides the shipments card, or a headless shop, does not get the block without its own template.
- **winzou adapter**: as in the admin panel, with the winzou adapter a point chosen earlier for a pickup point method may
  stay with a shipment whose method the customer later changed to a courier one, and show up on the customer account.

#### Pickup point in the order confirmation e-mail

The plugin does not override Sylius e-mail templates. A shop that wants the point in the order confirmation e-mail
overrides `@SyliusCore/Email/orderConfirmation.html.twig` (file
`templates/bundles/SyliusCoreBundle/Email/orderConfirmation.html.twig`) and includes the ready fragment after the Sylius
content:

```twig
{% extends '@!SyliusCore/Email/orderConfirmation.html.twig' %}

{% block content %}
    {{ parent() }}
    {% include '@PolkurierSyliusPlugin/shop/email/_pickup_point.html.twig' %}
{% endblock %}
```

The same template serves the confirmation resent from the admin panel. The e-mail sent when the order is placed shows
the checkout point (no Polkurier order exists yet); a later e-mail shows the point by the rules of the account block,
with the same note. The fragment has inline styles, shows no logo and renders nothing when no shipment has a point to
show. The optional `shipment` variable limits it to one shipment (e.g.
in the "shipment sent" e-mail), `localeCode` picks the label language. It uses
`polkurier_sylius_customer_pickup_points_for_email(order)`, which does not check the logged-in customer: only for
e-mails to the order's customer. Do not use it on shop pages: it would show the pickup point of someone else's order to
anyone who opens its URL. A failed read of the point stops neither the e-mail nor the checkout: the e-mail goes
out without the point and the `polkurier` log channel records the exception class only.

### Customer shipment tracking

Once **Shipment tracking in the customer account** is ticked in the channel's [shipping defaults](#shipping-defaults),
the order page of the customer account shows a "Shipment tracking" block below the shipment list: for every created
Polkurier order its status (e.g. "In transit", "Delivered"), the waybill number, a "Track shipment" link to the carrier
page and a "Status as of ..." line with the time of the last check (a delivered parcel also shows the delivery date).
The option is **off by default**, also after an update; a channel without shipping defaults shows nothing.

The customer **never sees**: the Polkurier order number, price, service, environment (sandbox) or recipient data; the
raw status code never reaches the HTML (a code the plugin does not know is shown as "In progress"). Simulated orders
(`mock` transport), cancelled orders and orders replaced by a newer one are not shown either. For a parcel not checked
yet the block shows "Being prepared for dispatch" plus the number and link, if they exist.

- **Needs the status cron** [`polkurier:shipments:sync-statuses`](#automatic-order-status-checks): the customer page
  never calls the Polkurier API, it reads the last stored state. Without the cron the customer sees an out-of-date
  status (softened by the "Status as of ..." line and the carrier link).
- **The link reveals the carrier** (the carrier's page, with the waybill number as its only parameter and no personal
  data). It opens in a new tab without a referrer, because the account URL holds the order number. `https` only; a link
  to a page that asks for a login (Suus, `portal.suus.com`) is hidden and the waybill number stays.
- **Guests are not covered**: Sylius has no shipment page for guest orders.
- **Cost**: one extra indexed SQL query per account order page (also with the option off), whatever the number of
  shipments; none at checkout.
- **The Twig function `polkurier_sylius_order_tracking(order)` returns data only to the order's owner** — the logged-in
  shop customer (`sylius.context.customer`) whose id matches the order's customer. For a guest, another customer, or
  wherever no customer is logged in (admin panel, CLI, worker, webhook) it returns an empty list without a query. The
  e-mail fragment uses a separate function, `polkurier_sylius_order_tracking_for_email(order)`, without this check —
  use it only in an e-mail to the order's customer, never on a page that can be pointed at an arbitrary order. A read
  error does not stop the e-mail: the block is empty and the `polkurier` log channel gets a warning.
- **Headless and themes**: the block is the hookable `polkurier_tracking` under the hook
  `sylius_shop.account.order.show.content.main.summary.statuses.shipments`. A theme that overrides the shipments card or
  a headless shop does not get the block without its own template; a theme can disable it (`enabled: false`).

#### Waybill numbers and links in the shipment e-mail

The plugin does not override Sylius e-mail templates. A shop that wants waybill numbers and links in the "shipment
sent" e-mail includes the ready fragment in its own overridden `shipmentConfirmation.html.twig` (usually
`templates/bundles/SyliusCoreBundle/Email/shipmentConfirmation.html.twig`), inside the `content` block:

```twig
{% block content %}
    {# ...the Sylius e-mail content... #}
    {% include '@PolkurierSyliusPlugin/shop/email/_tracking.html.twig' with {order: order, shipment: shipment, localeCode: localeCode} only %}
{% endblock %}
```

The fragment shows only waybill numbers and carrier links (no status, which is out of date the moment the parcel is
sent), uses inline styles and prints nothing when the channel has tracking off or there is no number or link.
`shipment` narrows the list to the shipment being sent (without it every shipment of the order is listed), `localeCode`
picks the label language. The data comes from the same read as the account page, so the same rule applies: only for the
order's customer.

### Shipment status e-mail

In the channel's [shipping defaults](#shipping-defaults) the field **Customer e-mail about the shipment status** picks
the statuses the customer is e-mailed about: **In transit**, **Delivered**, **Delivery problem**, **Returned to
sender**. Nothing is chosen by default, also after an upgrade; a channel without shipping defaults sends nothing.

The e-mail holds a sentence about the status with the Sylius order number, the waybill number, a "Track shipment" link to
the carrier (the same rules as on the customer account: `https` only, no pages that need a login) and, on delivery, the
delivery date. It never holds the Polkurier order number, price, service, environment or any address. The language
follows the order (`localeCode`); the plugin ships Polish and English texts.

- **The status cron sends it**: [`polkurier:shipments:sync-statuses`](#automatic-order-status-checks), after the status
  checks, in the same run. The manual "Refresh status" in the admin sends nothing; the e-mail goes out with the next cron
  run. No cron, no e-mails. Sending takes at most about 60 s and covers up to 100 e-mails per run, and the
  [order state rule](#marking-the-sylius-shipment-as-shipped) before it can take up to about 60 s, so the whole run can
  take `status_sync.time_limit` + about 120 s; set a longer cron interval. The status sync lock is released before these
  phases and each phase has its own lock, so an overlapping run does not repeat their work.
- **Once per parcel and status.** Every Polkurier order (an additional parcel too) gets its own e-mail with its own
  waybill number; after "Delivered" or "Returned to sender" nothing more is sent for that parcel. A status that comes
  back (e.g. "In transit" after "Delivery problem") does not repeat the e-mail.
- **No backlog.** Only status changes observed after the status list was saved and no older than 48 hours are sent, for
  orders of the last 60 days. Turning the feature on therefore sends nothing about earlier shipments, and every change of
  the status list starts counting again.
- **A failed send** (SMTP, template error) does not change the result of the sync. The e-mail is retried in the following
  runs, up to 3 attempts in total; three failures in a row end the sending for that run. A single failure does not change
  the command's exit code; three failures in a row or a failure of the send log give
  [code `3`](#automatic-order-status-checks). A process killed while sending loses that one e-mail — the plugin prefers
  no notification to a duplicate. `polkurier:diagnose` and "Integration health" warn (`status_email.backlog`) when an
  e-mail has waited for more than 3 hours or when at least 3 e-mails were given up after 3 attempts within 24 hours. The
  backlog warning ends by itself once the status change is 48 hours old: that e-mail will not be sent any more.
- **Simulated orders** (`mock` transport) never get e-mails; sandbox orders are treated like any other order.
- **Guests get the e-mail too**: the recipient is the order's customer address, as in Sylius e-mails. The address never
  reaches the logs, the send log or the command output.
- **Admin**: the status card of the Polkurier order page shows "Customer notified" with the status, outcome and date of
  each e-mail. The send log (`polkurier_status_email`) holds no personal data; entries older than 90 days are deleted on
  every run.
- **"In transit" and the Sylius "shipment shipped" e-mail.** Sylius sends its own e-mail when a shipment is marked as
  shipped — by hand or by the [channel's rule](#marking-the-sylius-shipment-as-shipped). A shop that does not want two e-mails
  leaves "In transit" unticked or turns the Sylius e-mail off in the rule.
- **Copies of the production database.** An environment with a copy of the database, a real `MAILER_DSN` and the cron on
  will e-mail real customers (like any Sylius e-mail); the 48-hour window limits the scale. Set
  `MAILER_DSN=null://null` there or disable the e-mail as below.

The plugin registers the Sylius e-mail `polkurier_shipment_status` with the template
`@PolkurierSyliusPlugin/shop/email/shipment_status.html.twig`. A shop can disable it, point to its own template or
override the file in `templates/bundles/PolkurierSyliusPlugin/shop/email/shipment_status.html.twig`:

```yaml
# config/packages/sylius_mailer.yaml
sylius_mailer:
    emails:
        polkurier_shipment_status:
            enabled: false                                   # nothing is sent or marked as sent
            # template: 'email/polkurier_shipment_status.html.twig'
```

The template gets the variables `order`, `shipment` (may be `null`), `channel`, `localeCode`, `status` (enum
`PolkurierOrderStatus`), `statusKey` (`in_transit`, `delivered`, `exception`, `returned`) and `tracking` (`waybills`,
`trackingUrl` — already checked for the customer, `deliveredAt`). It extends `@SyliusCore/Email/layout.html.twig`, and
every translation gets `localeCode`, because the e-mail is rendered from the cron without an HTTP request.

### Marking the Sylius shipment as shipped

In the channel's [shipping defaults](#shipping-defaults) the field **Mark the Sylius shipment as shipped** picks the
moment at which the plugin applies "Ship" to the Sylius shipment, like the button of the admin panel:

- **Never** — the default, also after an upgrade; a channel without shipping defaults behaves the same.
- **After the order is created with a waybill** — the counterpart of the PrestaShop module rule "after the parcel is sent".
- **When the parcel is in transit** — on the status "In transit" or "Delivered", whichever comes first. The safer choice:
  cancelling the order before the courier picks the parcel up does not leave the shipment marked as shipped.
- **When the parcel is delivered** — on the first "Delivered" status.

The plugin only applies the Sylius `ship` transition through the Sylius state machine, so Sylius still computes the
order shipping state (`partially_shipped`, `shipped`) and the fulfilment of a paid order (`fulfilled`), and the shop's
listeners attached to "Ship" (invoices, ERP) run as for the button. It never touches payments, cash on delivery
included. An empty tracking code of the Sylius shipment gets the waybill number before saving.

- **When.** Right after creating an order, after **Check in Polkurier** and after a manual **Refresh status** in the
  panel (the panel then shows an extra message); for bulk shipping, for statuses seen by the cron and for retries — in
  the [`polkurier:shipments:sync-statuses`](#automatic-order-status-checks) run, after the status checks and before the
  status e-mails. A run marks at most 50 shipments in about 60 s; the next run takes the rest.
- **No backlog.** Only order creations and status changes after the rule was saved and no older than 7 days count.
  Turning the rule on therefore does not mark shipments from before, and every change of the rule starts over.
- **Once, and never over a person.** A shipment already shipped or cancelled (by hand or together with a cancelled
  order) stays as it is, with no error and no retry. A shipment with several orders (an additional parcel) is marked by
  the first one that meets the rule.
- **Irreversible.** The Sylius graph has no transition back from `shipped`; cancelling the order after marking undoes
  nothing. The waybill of the cancelled order stays in the shipment until a new order is created — then the plugin
  replaces it (see step 7 in [Working with shipments](#working-with-shipments)); it does not send the shipping e-mail again.
- **E-mail.** The field **Send the customer the Sylius shipping e-mail** (ticked by default) sends the Sylius shipment
  confirmation e-mail (`shipment_confirmation`), as after clicking "Ship": at most once, only after the state is saved,
  to the customer of the order. A failed e-mail does not undo the marking. An e-mail disabled in `sylius_mailer` is not sent.
- **Simulated orders** (the `mock` transport) never mark a shipment; sandbox works like a regular order, so the rule can
  be tried before going live.
- **A failure** of the transition or of a shop listener is written to the `polkurier` log channel (ids and the
  correlation id, no personal data) and retried by the cron; it does not change the result of the creation or status
  refresh. A shipment that could not be marked, or that Sylius refused, goes to the end of the queue, so it does not block
  the others; it is retried within the 7-day window and is never excluded from it. Single failures do not change the
  command's exit code, a phase that was cut short gives [code `3`](#automatic-order-status-checks). The plugin keeps no log
  table of its own: whether a shipment is already shipped is decided by its state in Sylius. `polkurier:diagnose` and
  "Integration health" warn (`auto_ship.backlog`) when a shipment has waited to be marked for more than 3 hours, also when
  the shop blocks "Ship" on purpose (e.g. until the order is paid). The warning ends by itself 7 days after the event:
  the shipment must then be marked by hand.
- **Copies of the production database.** An environment with a copy of the database, a real `MAILER_DSN` and the cron
  on will mark shipments and e-mail real customers, running the shop's listeners too; the 7-day window limits the scale.
  On such environments turn the cron off or set the rule to "Never" before turning it on.

### Automatic order status checks

The status of created orders (and the waybill number, if Polkurier assigns it later) is checked by the command
`polkurier:shipments:sync-statuses`. Run it from cron every 15 minutes as the application user:

```cron
*/15 * * * * www-data cd /var/www/shop && php bin/console polkurier:shipments:sync-statuses --no-interaction --env=prod
```

- One order is checked at most once an hour (less often when it is older), until it is cancelled, reaches 45 days
  or its delivery is confirmed by two control readings (24 and 72 hours after the first "delivered" status). The manual "Refresh status" in the panel works independently of the command.
- A run lasts at most `status_sync.time_limit` seconds, checks at most `status_sync.batch_limit` orders
  and sends at most `status_sync.requests_per_minute` requests per minute. A second run started while the
  first is in progress ends immediately. On the `mock` transport the command checks only simulated orders, with no network traffic.
- A 429 response or five consecutive connection errors pause calls to the given API host until the end of the run;
  an authentication error pauses the given channel and environment (check the account credentials in the panel). Orders
  of a paused host or channel do not take the places of the others: the run fetches further orders of the other
  channels and environments instead, so the "Due" counter may then exceed `batch_limit`. Code `3` in every run with a
  warning about the same channel usually means wrong account credentials of that channel.
- After the status checks the same run applies the channels' [order state rules](#marking-the-sylius-shipment-as-shipped)
  (the "Order state rules" section of the output: counters Due, Shipped, Refused by Sylius, Busy, Failed, E-mail failed)
  and then sends the [status e-mails](#shipment-status-e-mail). Both phases also run with the status sync disabled,
  never call the API; single failures do not change the exit code, a phase that was cut short gives code `3` (below).
  `--dry-run` only counts them, `--channel` narrows them, `--environment` does not.
- The `status_sync.time_limit` setting accepts 10–3600 s, while the `--time-limit` option accepts 1–3600 s.
- Options: `--limit=N` (1–1000), `--time-limit=S` (1–3600), `--channel=CODE`, `--environment=sandbox|production`,
  `--dry-run` (only counts the orders to check per channel and environment; no API calls and no writes).
- Exit code: `0` for every ordinary finish (also a time limit, disabled synchronisation, a run in progress),
  `1` when the list of orders to check could not be read from the database (also with `--dry-run`), the result of a status
  check could not be saved or the lock store is unavailable (details on the `polkurier` log channel), `2`
  for invalid options, `3` for an incomplete run:
  - the run stopped a host (429 rate limit or a series of failures) or a channel profile (authentication failure) —
    orders of that host or profile were not checked;
  - the order state rule phase was cut short: the list of shipments could not be read, marking can no longer work in this
    process (closed entity manager) or there were 3 failures in a row;
  - the status e-mail phase was cut short: a failure of the send log or 3 failures in a row;
  - the lock store was unavailable at the start of one of these two phases.

  Single failed checks, markings and e-mails keep the code `0`. On `3` from the rule or e-mail phase look at its section
  of the output and at the `polkurier` log channel. Permanently failing shipments (e.g. a shop listener throws) that cut
  the phase short — 3 failures in a row or a closed entity manager — keep signalling `3` at each run for up to 7 days,
  until you mark them as shipped by hand or fix the listener.
- Every run is saved in the `polkurier_status_sync_run` table (time, reason for ending, counters,
  paused hosts; rows older than 30 days are deleted on the next write). The order status card in the panel
  shows the last run and warns when no run has finished for 3 hours — this usually means there is no cron.
- An order that Polkurier reports as cancelled (status `A`, e.g. cancelled in the Polkurier panel) is only marked by the plugin
  as "needs attention" and no longer checked. The "Move to history and return to draft" button in the status
  card moves it to the history of cancelled orders and restores the shipment draft (without an API call).
- Instead of cron you can use the Symfony Scheduler: the task `RecurringMessage::every('15 minutes', new RunCommandMessage('polkurier:shipments:sync-statuses --no-interaction'))`
  in the shop application's schedule (requires `symfony/scheduler` and a running `messenger:consume`). The plugin does not
  register a schedule of its own. `RunCommandMessage` throws by default on a non-zero exit code, also on `3`; if a
  an incomplete run should not fail the message, use `new RunCommandMessage('…', throwOnFailure: false)`.

#### Capacity

One run checks at most `P = min(batch_limit, time_limit × requests_per_minute / 60)` orders, and per hour
`P × 60 / cron interval in minutes`. An order delivered after T days costs about `24 × T + 3` checks (an undelivered
one up to about 200 within 45 days), so keep about 30% headroom:

| Settings | Checks per hour | New orders per day (delivery in 2 days) |
|---|---|---|
| cron every 15 min, `batch_limit` 200 (default) | 800 | about 375 |
| cron every 5 min, `batch_limit` 200 | 2400 | about 1100 |
| cron every 5 min, `batch_limit` 500, `requests_per_minute` 125, `time_limit` 240 | 6000 | about 2800 |

When capacity runs short, raise in this order: `batch_limit` (up to `time_limit × requests_per_minute / 60`), the cron
frequency, and only then `requests_per_minute` — the Polkurier limit is counted per IP address of the shop, shared with
the panel and the checkout. `polkurier:shipments:sync-statuses --dry-run --limit=1000` shows the size of the queue.
`polkurier:diagnose` warns (`status_sync.backlog`) when orders have waited for their check for more than 3 hours or
when the last three runs ended at their time limit with orders left unchecked; the same check and the "Not reached"
column (orders listed by a run that it did not get to before its time limit) are on the "Integration health" page.

### Installation settings

The settings below apply to the whole installation.

<!-- polkurier-config-reference:start -->
```yaml
# config/packages/polkurier_sylius.yaml
polkurier_sylius:
    transport: mock               # mock (default) | http — http connects to the real API
    order_submission:             # creating orders (create_order) in the real API
        enabled: true             # false switches order creation off for the whole installation; mock always simulates
        application_id: 'ea51f8ec-e0e6-4681-8a6d-ca4e98907b9d' # external_application_id sent with every create_order: 1–50 letters, digits or hyphens, constant per installation
    timeouts:
        connect: 5                # s, 0.1–30, not more than total
        total: 30                 # s, 1–55
    rate_limit:
        limit: 250                # requests per host in the window, 1–500; the API limit is 500 / 60 s per IP address, so limit × 60 ≤ 500 × interval (with interval 1 at most 8)
        interval: 60              # s, 1–3600, sliding window
        cache_pool: cache.app     # PSR-6 pool for the lock state after a 429
        lock_factory: lock.factory
    status_sync:                  # the polkurier:shipments:sync-statuses command (cron)
        enabled: true             # false: the command does nothing; manual refresh in the panel keeps working
        requests_per_minute: 60   # 1–250; together with rate_limit at most half of the limit: rpm × interval ≤ 30 × limit
        batch_limit: 200          # orders per run, 1–1000 (default --limit)
        time_limit: 240           # s, 10–3600 (default --time-limit); shorter than the cron interval
    checkout:                     # API calls from the shop checkout (pickup point, map token)
        timeouts:
            connect: 2            # s, 0.1–10, not more than total
            total: 8              # s, 1–15; the customer waits and the session is locked meanwhile
        cache_pool: cache.app     # PSR-6 pool for confirmed points (15 min) and map tokens (3 h)
        shop_budget: 100          # calls from the shop in the rate_limit.interval window, 1–500, strictly less than rate_limit.limit (the rest stays for the panel)
        account_budget: 60        # calls of a single Polkurier account in the same window, ≤ shop_budget; when omitted: 60 % of shop_budget (min. 1), so that one account does not starve the others; 0 disables the account limit
        client_lookups:           # API calls (cache misses) triggered by one client IP address
            limit: 20             # 1–1000; per IPv4 address or IPv6 /64 prefix
            network_limit: 100    # 1–5000, not less than limit; aggregated per IPv6 /56 prefix (256 /64 prefixes); IPv4 has no aggregate limit
            interval: 600         # s, 60–86400
        negative_cache_ttl: 120   # s, 0–900; how long to remember "the point does not exist"; 0 disables
        cart_attempts:
            limit: 30             # point actions (map, selection) of one cart in the window
            interval: 600         # s, 60–86400
    carrier_catalog:
        cache_pool: cache.app     # PSR-6 pool for fetched carrier lists (per account, 30 days)
        stale_after: 86400        # s, 60–2592000; after this time the panel asks to refresh the list
    pickup_windows:
        auto_fetch: true          # the shipment draft fetches courier pickup hours itself when opened (cache 30 min, 300 s pause after a failure); false: only the "Fetch pickup windows" button
    update_check:
        enabled: true             # notice about a newer plugin release (Packagist, at most once per 12 h); false: no traffic to repo.packagist.org
    bulk:
        max_shipments: 50         # 1–200; most shipments on the "Bulk shipping" page and order numbers in one combined label or protocol
        label_group_size: 20      # 1–200; orders in one combined label file (one get_label call), at most max_shipments; a larger group is split into several files
        time_budget: 30           # s, 10–300; after this a bulk run starts no further order (the one in flight finishes within the time from "Server timeouts")
    additional_point_services: {} # recipient point services outside the built-in table: {SERVICE_CODE: MAP_PROVIDER}
    default_urls:                 # proposed profile URLs; allowed only with the same scheme and port
        sandbox: 'https://api-sandbox.polkurier.pl'
        production: 'https://api.polkurier.pl'
    additional_allowed_hosts: []  # additional API hosts: 'host' or 'host:port' (1–65535), without scheme and path; without a port only 443/80
    allow_insecure_http: false    # http:// only for additional_allowed_hosts (a local development server)
    encryption:
        key_path: '%env(resolve:SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH)%' # key file encrypting the API tokens
    points_map:                   # points map widget in checkout, per API environment
        sandbox:
            script: 'https://maps-sandbox.polkurier.pl/assets/dist/points-map.bundle.js'
            stylesheet: 'https://maps-sandbox.polkurier.pl/assets/dist/points-map.css'
            base_url: 'https://maps-sandbox.polkurier.pl'
        production:
            script: 'https://maps.polkurier.pl/assets/dist/points-map.bundle.js'
            stylesheet: 'https://maps.polkurier.pl/assets/dist/points-map.css'
            base_url: 'https://maps.polkurier.pl'
    admin_points_map:             # points map in the admin: shipment draft (ADR-0012) and sender (ADR-0037)
        enabled: false            # true: "Choose on the map" at the draft's recipient point and the sender's drop-off point (map host script in the admin session); false: typing the point id only
```
<!-- polkurier-config-reference:end -->

The block between the markers is guarded by a test in the development repository
(`tests/Unit/Documentation/ReadmeConfigurationDriftTest.php`, not part of the Composer package):
the key tree and the default values must match `src/DependencyInjection/Configuration.php`. When you change the
configuration, fix both places.

- **A shop behind a reverse proxy or load balancer:** the `checkout.client_lookups` limit recognises the client by
  `Request::getClientIp()`. Configure `framework.trusted_proxies` (and `trusted_headers`), otherwise all clients
  share the proxy address and its limit (`php bin/console polkurier:diagnose` warns when `trusted_proxies` is empty). IPv6 addresses are
  counted per /64 and in aggregate per /56 (`client_lookups.network_limit`); the `mock` transport is not limited.
  After a connection timeout to the API, point lookups of the given account pause for 30 seconds without calls.
- **Distributed traffic (bots):** the `checkout.client_lookups` limits stop a single client and a single network,
  and `shop_budget` and `account_budget` protect the API limit. Traffic from many IP addresses at once can still
  exhaust the shared pool and switch off pickup point lookups for all customers until it refills; the plugin cannot
  tell such traffic from ordinary customers. Protection against it belongs to the shop edge: a WAF, a CDN or a request
  limit on the reverse proxy for the checkout routes.
- **Default account budget (changed in 0.2.0):** `checkout.account_budget` when omitted is 60 % of `shop_budget`. A shop with a single
  Polkurier account can therefore use only that much in checkout; set `account_budget` explicitly or `0` to disable the account limit.
- **Several application servers:** the `cache_pool` options (also `checkout.cache_pool`) and `lock_factory` must point to a store shared by all
  servers (e.g. Redis). The default `cache.app` and `lock.factory` are local — each server would count the limit separately,
  and the lock after a 429 response would not cover the others.
- **After a 429 response** the plugin pauses traffic to the given API host for at least 60 s; every following refusal
  doubles the pause, up to 900 s at most, and a random delay of up to a few seconds is added to the pause so that several installations
  behind one IP address do not come back at the same time. The `Retry-After` header of the response can only lengthen the pause:
  the longer of the values (the growing pause and `Retry-After`) applies, and `Retry-After` itself is capped at 3600 s.
  After the pause one trial request passes: its response closes the circuit breaker, and the next refusal opens it
  for longer. When the state store is unavailable, the call is rejected before it is sent. This applies to all
  shop channels, because Polkurier counts the limit per IP address. An outage of the store configured in
  `rate_limit.cache_pool` or `rate_limit.lock_factory` (e.g. Redis down) therefore stops Polkurier API calls until it is
  back: in the admin, in the status cron and in checkout, where only responses remembered earlier in
  `checkout.cache_pool` keep working. This is deliberate — without shared state the plugin cannot keep the per-IP
  limit. Give this store the same availability as the shop database.
- **The `carrier_catalog.cache_pool` pool** stores four kinds of data: fetched carrier service lists (separately for each
  account, 30 days; after `stale_after` the panel asks for a refresh, but the older list is still used), fetched
  courier pickup hours (30 minutes, and after a failed fetch a 300 s pause without automatic retries), the result of the
  check for a newer plugin release (`update_check`, 12 h after a success, 1 h after a failure) and the memory of whether
  bank account verification is available on the Polkurier account (30 days, with a 300 s pause after a failed read).
  It is not a durable database: after the pool is cleared the service list has to be fetched again with the **Fetch services** button
  (the service status in mappings then shows "not verified"), and the other entries are rebuilt on use.
  On production point to a durable, shared pool (e.g. Redis); the default `cache.app` stays the default.
- **Points map:** the map token works only on the map host of its environment, which is why `points_map` has separate
  addresses for sandbox and production (`script` and `stylesheet` can also be a path on the shop host, e.g. a copy of the files;
  http only with `allow_insecure_http`). The widget files have no version in the name and send no CORS headers,
  so the plugin loads them without `integrity` (SRI). The widget appears only on the `http` transport; the `mock` transport
  shows simulated points instead.
- **Content Security Policy:** if the shop sends a CSP header, allow for the checkout page and — with `admin_points_map`
  switched on — for the shipment draft and sender edit pages (the map host is
  `maps.polkurier.pl` or `maps-sandbox.polkurier.pl`, depending on the environment):

  | Directive | Sources |
  |---|---|
  | `script-src` | map host (or only `'self'` when the widget files are hosted by the shop) |
  | `style-src` | map host, `https://fonts.googleapis.com` (the widget adds the Roboto font); possibly also `'unsafe-inline'` |
  | `font-src` | `https://fonts.gstatic.com` |
  | `connect-src` | map host (the points query with cookies, preceded by a CORS preflight) |
  | `img-src` | `https://tile.openstreetmap.org`, `https://www.polkurier.pl` (icons), `data:` |

  `'unsafe-inline'` in `style-src` and `data:` in `img-src` are not yet confirmed by Polkurier — check the
  browser console after enabling the policy. The plugin's scripts use no inline code and come from the shop's own
  domain (`script-src 'self'`). Carrier logos come
  from the shop's own domain (`img-src 'self'`).
- **Privacy:** after the **Choose a point on the map** click the customer's browser connects directly to the Polkurier
  map host (which sees the client's IP address and the typed search phrase) and to the OpenStreetMap servers
  (map tiles), Google Fonts (the font) and `www.polkurier.pl` (icons). Take this into account in the shop's privacy
  policy. The host list describes the map widget as of November 2026 and may change on the Polkurier side.
  Before the click the checkout page connects to none of these hosts.
- **Notice about a newer plugin release** (`update_check.enabled`, default `true`): when a shipment draft is opened, the
  panel asks Packagist in the background (`https://repo.packagist.org/p2/polkurier/sylius-plugin.json`, a plain GET
  without any shop data, fixed `User-Agent`) and shows a notice when a newer release exists; the result is cached
  (12 h after a success, 1 h after a failure), and the draft page and "Integration health" read the cache only. With the
  `http` transport the server must therefore be able to reach `repo.packagist.org:443` (HTTPS) — allow that host in the
  outbound firewall or disable the feature. Versions other than stable `X.Y.Z` (a branch, a pre-release, the development
  repository) are not checked; the `mock` transport sends nothing.
- **Logs** go to the Monolog channel `polkurier` and contain no logins, tokens or recipient data.
  An error shown in the panel has a correlation ID that finds the entry in the log.
- **Symfony profiler:** in an environment with the profiler enabled (`dev`, sometimes staging) form data, including the typed
  API token, goes in plain text to `var/cache/<env>/profiler`. Do not type production tokens in such an
  environment; production (`APP_ENV=prod`) does not collect this data.
- **Outgoing proxy:** the plugin's HTTP client does not inherit the `framework.http_client` options but — like every Symfony
  client — uses the environment variables `HTTPS_PROXY`/`HTTP_PROXY`/`NO_PROXY`. If the server sets them,
  requests to the Polkurier API (with the token in the body) go through that proxy; TLS is established end-to-end (CONNECT),
  but the proxy sees the destination host and the request times. Add the API hosts to `NO_PROXY` if the traffic should not go through it.
- **Admin panel pages:** the plugin sends no CSP header of its own on admin panel pages (except `sandbox` for the downloaded
  PDF label). The templates use no `|raw` or inline scripts. Static plugin files from the shop domain are loaded by two
  pages only: the shipment draft (`bundles/polkuriersyliusplugin/admin-shipment-draft.js` for the parcel-row focus,
  always; `checkout-pickup-point.js` for the points map, with a pickup-point service and the map switched on) and the
  sender edit page (`checkout-pickup-point.js`, only with the map switched on).
  **The points map in the admin is off by default** (`admin_points_map.enabled: false`). Once it is on, a click on
  **Choose on the map** loads the widget script from the Polkurier map host into the admin page, without `integrity`
  (SRI) — that code runs in the administrator's session. A compromised map host or a replaced file would get access to
  the admin panel (CWE-829), so switching the map on is a deliberate decision. Limit the risk: keep the map off (a point
  is typed by its id and confirmed with the button), host the widget files in the shop (`points_map.*.script` and
  `stylesheet` as a path), or send the CSP header from the table above on the admin pages. With a strict CSP the map
  does not open, the card shows a message and typing the point id still works. The map host sees the admin's IP
  address; the map script loads only after the click (ADR-0012, ADR-0037). In checkout the map cannot be switched off —
  it is the customer's only way to choose a point; there the risk is limited to the checkout page.

## Working with shipments

The administrator performs all actions on the Sylius order page, in the shipment card. Every Sylius shipment has its
own draft and at least one Polkurier order (more are created by an [additional parcel](#working-with-shipments),
step 11); an order with several shipments therefore has several independent drafts, and every created
Polkurier order has its own label button. Creating, cancelling, downloading a label and refreshing the
status are separate, explicit actions (POST forms with a CSRF token); an order is not created by itself after the order is placed.
Displaying the draft page or the order page creates or changes nothing in Polkurier — the exception is the
automatic fetching of courier pickup hours when a draft is opened (`pickup_windows.auto_fetch`, read-only).
`create_order` carries the constant `platform` field identifying the plugin (`pl.polkurier.sylius`), so orders are
attributed to the Sylius plugin in Polkurier.

1. **Draft.** In the shipment card click **Open the Polkurier draft** (for a shipment already marked as shipped:
   **Prepare the Polkurier order**). The draft is computed from the order and the channel configuration: the service
   from the shipping method mapping, the [sender](#senders), the recipient, parcels ([parcel template](#parcel-templates)),
   cash on delivery from the payment method, the pickup point chosen by the customer and the
   [shipping defaults](#shipping-defaults). The plugin allows creating an order
   only for an order in the "new" or "fulfilled" state and a shipment in the "ready" or "shipped" state; in other states
   the draft is read-only. The **Problems** section lists missing data and errors; an order can be created only when
   there are no errors (warnings do not block; an unpaid order without cash on delivery needs a confirmation, step 4).
2. **Editing.** The draft form lets you change, among others, the service, sender, recipient street, parcels (**Add parcel**),
   cash on delivery, insurance, additional services and carrier fields, the [label address](#label-addresses) and courier pickup
   (**Fetch pickup windows**, **Save pickup**) and the recipient's pickup point (**Check and save point**; the point is
   checked with Polkurier). With a pickup-point service, **Choose on the map** opens the Polkurier points map (the same
   widget as in checkout); the chosen point is checked and saved like a typed one. On the `mock` transport a list of
   simulated points replaces the map. The map (and the simulated list) is off by default; `admin_points_map.enabled: true`
   switches it on (see "Admin panel pages" in [Installation settings](#installation-settings)). **Save draft** saves the changes; **Restore** (next to a section) and **Reset to order values**
   go back to the order data. Changed sections are marked "Edited". The additional (paid) services are: two recipient
   SMS notifications (after dispatch and when out for delivery; both need a Polish mobile number and are not available
   for UPS), courier brings the label, weekend delivery (InPost parcel locker only, from Thursday 18:00 to Friday 18:00),
   return of documents, bringing the delivered parcel, Saturday delivery, phone notification for the recipient, tires,
   delivery to hands and handle with care. The draft offers only the services the carrier reports as available; the
   carrier list does not report the SMS services, so Polkurier decides. When an order with cash on delivery has several
   shipments, the COD amount has to be entered by hand for each of them (otherwise the draft has the error "The order has several
   shipments; each would get the full order total. Enter the amount of this shipment…").
3. **Quote.** **Save and quote** (or **Quote** on a read-only draft) asks Polkurier for the price of the saved
   draft; **Compare prices** quotes it with every service of the account (indicative prices), and **Pick** next to a service
   puts it into the draft. A quote is available when the draft has complete data.
4. **Creating an order.** **Save and create order…** (the button appears only when the draft has no errors and creation
   has not been switched off with `order_submission.enabled: false`) opens a confirmation page
   with a summary of what will be sent and an environment warning ("PRODUCTION: this creates a real, paid order in Polkurier.").
   The **Create order** button sends the request once; the plugin never retries it
   automatically. For a shipment already marked as shipped in Sylius you additionally have to tick a confirmation that the
   parcel was not sent another way, and for an unpaid order without cash on delivery that the courier collects nothing
   (the draft then shows a red alert with the payment method). After creation the **Polkurier shipment** page shows the order number, waybills,
   price, tracking link and attempts (with the correlation ID). The plugin does not change the state of the shipment or the
   order in Sylius unless the channel has a [rule](#marking-the-sylius-shipment-as-shipped) turned on; it saves the waybill in the Sylius shipment's tracking field only when it is empty and does not
   overwrite another number (with a different number the Sylius number stays, and the **Save number in Sylius** button saves the number
   from Polkurier when the field is empty). The only exception is the waybill of a cancelled order of the same shipment — see step 7. When Sylius ships the shipment ("Ship") with an empty tracking field, e.g. from
   a form opened before the order was created, the plugin puts the waybill there before the save, so it also reaches the
   shipment e-mail. A number typed in the form is never changed. With the winzou state machine adapter this works only for
   the form in the admin panel.
5. **Label.** **Download label (PDF)** on the order page or in the order's shipment card downloads the file on
   demand. The plugin stores nothing: every click is a separate Polkurier call, and the file goes to the
   browser with the headers `Cache-Control: private, no-store` and `Content-Disposition: attachment`. Only PDF is
   supported — when the carrier returns another format (e.g. ZPL), the plugin refuses and PDF has to be set for the carrier
   in the Polkurier panel. The button is available only for an order in the "Created" state. A label that Polkurier does not
   return (a cancelled order, an order of another account, a label not ready yet) ends with an "unavailable"
   message. Next to it, **Download protocol (PDF)** fetches the handover protocol of that order from Polkurier the same
   way (on demand, nothing stored, "Created" only). Polkurier issues a protocol only for an order with a waybill number;
   without one the plugin asks to refresh the status. The protocol holds sender and recipient data, so the same rules as
   for the label apply. A protocol for several orders at once is on the "Bulk shipping" page (section **Handover
   protocol**).
6. **Status.** The **Status in Polkurier** card shows the last known status (`O`, `P`, `OC`, `WP`, `D`, `Z`, `W`, `A`
   with descriptions in the panel language). **Refresh status** checks it immediately (at most once per 60 s for one order); otherwise
   the cron refreshes statuses ([Automatic order status checks](#automatic-order-status-checks)).
7. **Cancelling.** **Cancel order** opens a confirmation page: tick "I confirm that I want to cancel this Polkurier
   order." and click **Cancel the Polkurier order**. A cancellation in Polkurier may not reach the carrier
   (e.g. the parcel has already been collected), and the funds may not be refunded — check the result in the Polkurier panel. After a
   confirmed cancellation the order goes to the history ("Cancelled Polkurier orders"), and the shipment returns to
   a draft and can be sent again. Cancelling does not change the shipment state in Sylius (nor does it undo a shipment already marked as shipped).
   The waybill of the cancelled order is removed from the Sylius tracking field at once, unless the shipment is already
   shipped — then it stays (a shipped shipment does not lose its number), and the new order of the shipment replaces it:
   at creation, at a check in Polkurier, at a status refresh, in the cron or with the **Replace with the Polkurier number**
   button (the order page then says "The Sylius shipment holds the waybill of a cancelled order of this shipment"). Only a
   number identical to the waybill of a cancelled, non-simulated order of this shipment is replaced; a number typed by hand
   stays. The plugin does not send the Sylius shipping e-mail again; if the customer got it with the old number, send it
   again with the Sylius icon "Resend the shipment confirmation email" next to the shipment. The change goes to the
   database without Doctrine events, so integrations that copied the number at "Ship" see it only by the shipment's
   `updated_at`.
8. **Uncertain result (order).** After a timeout or an error after the request was sent the plugin does not know whether the order was created:
   the shipment gets the state **Unknown**, and creating it again is blocked. Use **Check in Polkurier**
   (it checks `get_orders`; a found order stays attached to the shipment, the next check is possible after
   30 s). If the order is not in Polkurier, **Release the order** opens the page **Release shipment for a new attempt**:
   after a recent (up to 15 min) unambiguous check it is enough to click **Release shipment**; without it you have to
   tick the declaration "I checked the Polkurier panel and the order with this external id is not there." and
   "I understand that this may create a duplicate order.". A **Sending** state older than 120 s is treated like "Unknown".
9. **Uncertain result (cancellation).** The state **Cancellation unknown** requires **Check the cancellation** or, when
   that does not settle it, **Resolve manually**: find the order in the Polkurier panel and record whether it is cancelled or
   still active ("Save the decision"). A wrong choice will make the shipment diverge from Polkurier.
10. **Order cancelled in Polkurier.** Status `A` detected on refresh is moved to the history with the button
    **Move to history and return to draft** (without an API call); details in the section on automatic status checks.
11. **Additional parcel.** When a shipment already has a created order and one more parcel must be sent (a forgotten
    item, a second box, an exchange), click **Send an additional parcel** on the order page. The Polkurier API cannot
    add a parcel to an existing order, so a separate order is created, **paid separately**; the number of orders of
    one shipment is not limited. Two explicit steps protect against creating them by accident:
    1. **Preparation.** The **Send an additional parcel** page shows the order that stays active (its label, status
       and cancellation keep working on its page) and the consequences. After ticking "I understand that a separate,
       billed order will be created and the current one stays active." and clicking **Prepare the additional parcel**
       (POST, CSRF, no API call) the plugin detaches the existing order from the draft and opens a new shipment
       draft. Available only for an order in the "Created" state: uncertain states (steps 8 and 9) must be settled
       first, and an order cancelled in Polkurier moved to the history (step 10). With `order_submission.enabled: false`
       the preparation is refused. Detaching cannot be undone; it is recorded in the operation log.
    2. **Creation.** The new draft keeps the choice whether to order a courier, but the pickup day must be chosen again.
       You edit and create the draft as usual (steps 2–4), but the confirmation page lists the live
       orders of the shipment and requires ticking "I confirm creating an additional order next to the ones listed.".
       The confirmation is bound to that set of orders: an old form does not create an order after the set changed. When
       the request is identical to a live order, the page shows a red warning (no block).

    The new draft inherits the sender, recipient override, pickup point, service, address on the label, additional
    services, carrier fields and description. **Reset** are: parcels (fill them in again), cash on delivery with its
    bank account, insurance and courier pickup. Cash on delivery is **off** by default and, once switched on by hand,
    requires an amount. Insurance of the "order value" is skipped with a warning (a fixed amount works as before).

    The first order stays active: it has its own page (**Other orders of this shipment** → **Open**) with label,
    status and cancellation; the status cron refreshes every live order with a separate `get_orders`. The tracking
    field of the Sylius shipment (`tracking`) keeps the number of the oldest live, non-simulated order and is not
    promoted after that order is cancelled; the numbers of the other orders are visible in the panel (state "other
    number"), and the customer gets them only through [tracking in the customer account](#customer-shipment-tracking)
    if you enable it.

    Alternative when the carrier has **not yet picked up** the shipment: cancel the order (step 7) and send it again with
    several parcels in one draft (**Add parcel**) — one order, one fee.

The list of API call attempts per shipment: **Polkurier → Operation log** ([Diagnostics](#diagnostics)). Actions on a
shipment require the administrator role; the scope of permissions: [Compatibility policy](#compatibility-policy).

### Quick action on the order list

On **Sales → Orders** (and on the order list of a customer) every order with a shipment worth opening has a truck icon
in the actions column. It leads to the Polkurier shipment page: the draft or the order (ADR-0026).

- The icon colour is the state: green — order created (also an additional parcel draft next to live orders), azure —
  operation in progress, orange — uncertain outcome, red — unreadable state, grey — draft. The tooltip shows the state,
  the order number, the number of additional orders ("+N more") and the simulation marker.
- The draft icon appears when the order and the shipment allow creating an order (the same states as on the order
  page) **and** the shipping method is mapped to a service in the order's channel or a draft already exists. Open the
  shipment of an unmapped method (service chosen in the draft) from the order page.
- The order icon is always shown, whatever the Sylius states. Cancelled orders without a Polkurier order and orders
  without a shipment have no icon.
- An order with several shipments gets a menu with an entry per shipment.
- The list creates nothing and calls no API: it is only a link. The state of all rows of a page comes from one SQL
  query.

To remove the action from the list (e.g. with a custom order grid or renamed Sylius tables), add a grid mutator to the
shop (the bulk action "Polkurier: ship selected" is removed the same way:
`removeAction(OrderListShipmentActionMutator::BULK_ACTION, 'bulk')`):

```php
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentActionMutator;
use Sylius\Component\Grid\Attribute\AsGridMutator;
use Sylius\Component\Grid\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Mutator\GridMutatorInterface;

#[AsGridMutator(grid: 'sylius_admin_order', priority: -10)] // negative priority: after the plugin's mutator
final class RemovePolkurierOrderListAction implements GridMutatorInterface
{
    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder->removeAction(OrderListShipmentActionMutator::ACTION, 'item');
    }
}
```

### "Polkurier" filter on the order list

**Sales → Orders** (and the order list of a customer) has a **Polkurier** filter (ADR-0038). There is no separate
column — the truck icon in the actions column shows the shipment state.

- Filter values (`criteria[polkurier]=…`):

  | Value | Orders |
  |---|---|
  | To send (`to_send`) | a draft: new order, ready shipment, method mapped in the channel or a draft exists, nothing sent yet |
  | Order created (`created`) | at least one created Polkurier order not cancelled by Polkurier (delivered ones included) |
  | Delivered (`delivered`) | a Polkurier order with the carrier status "delivered" |
  | Needs attention (`attention`) | uncertain result, stalled sending or cancelling, order cancelled by Polkurier, delivery problem, return |
  | No order (`none`) | no shipment of the order has a live Polkurier order |

  With several shipments one matching shipment is enough. The filter does not tell sandbox from production.
- The state is the effective one, as on the shipment page: sending or cancelling stalled for more than 2 minutes is an
  uncertain result. The truck icon uses the same state: red — order cancelled by Polkurier or unreadable state,
  orange — uncertain result, delivery problem, return.
- Cost: the filter adds only an `EXISTS` condition to the grid query's `WHERE` — no joins, sorting and pagination
  untouched — and only once a value is chosen.

To remove the filter (the action stays), add a grid mutator to the shop with a negative priority, so it runs after the
plugin's mutator:

```php
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\OrderListShipmentFilterMutator;
use Sylius\Component\Grid\Attribute\AsGridMutator;
use Sylius\Component\Grid\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Mutator\GridMutatorInterface;

#[AsGridMutator(grid: 'sylius_admin_order', priority: -10)]
final class RemovePolkurierOrderListFilter implements GridMutatorInterface
{
    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder->removeFilter(OrderListShipmentFilterMutator::FILTER);
    }
}
```

### Bulk shipping

On **Sales → Orders** tick the orders (checkboxes in the first column, also "select all") and click **Polkurier: ship
selected**. The **Bulk shipping** page opens (ADR-0028): review, confirmation and result in one place.

On the order list the plugin lets the column headers wrap so the extra checkbox column fits.

- The page writes nothing and calls no API. Rows are grouped per channel, with an environment and account banner;
  each shows a summary of the order (service, recipient city and country, parcels, cash on delivery, insurance, pickup).
- Row kinds: **ready** (ticked), **ready with warnings** (tick deliberately), **incomplete** (draft errors, link to the
  draft), **single only** (unpaid without cash on delivery, shipment already sent, an additional order next to live
  ones — they need the acknowledgement on the draft page), **created**, **pending or uncertain**, **not applicable**
  (no service mapping, Sylius states that close the draft). The courier pickup is set in each draft; a draft without a
  required pickup date is "incomplete". After fixing a draft, the **Back to bulk shipping** button on the draft page
  returns to the same selection (remembered in the session as ids only).
- **Ship selected** creates the orders one after another, the same way as the single button (same locks, request
  fingerprint and account check). A refused or rejected row does not stop the others. An uncertain outcome, a timeout,
  a 5xx error or the rate limit (429) stops the run; an authentication or configuration error skips the further rows of
  that channel; a refusal caused by the cash-on-delivery payout account skips the further cash-on-delivery rows of that
  channel. The run never retries an uncertain outcome — resolve it on the shipment page (section "Check in Polkurier").
- After `bulk.time_budget` seconds (default 30) the run starts no further order; the rest stays "not started" with a
  **Ship the rest** button. One selection covers at most `bulk.max_shipments` shipments (default 50, one list page). The
  waybill number goes into the Sylius shipment as with a single order.
- **Labels:** the labels section gives one merged PDF per Polkurier account for orders that are created, have a waybill
  and are not cancelled. The page shows how many orders and parcels the file should contain. Polkurier may silently
  leave out an order without a label (e.g. a waybill deleted at the carrier) and orders the pages by carrier, not by
  selection — compare the number of labels with the number of parcels. When any selected order cannot be fetched, the
  plugin refuses the whole file instead of leaving it out silently. Labels of selected orders are also available from
  **Polkurier → Polkurier shipments** (action **Polkurier: labels and protocol of selected**). One file holds at most
  `bulk.label_group_size` orders (default 20, but not more than `bulk.max_shipments`): a larger account group is split
  into several files with separate buttons (50 orders make 3 files), because the time of one `get_label` grows quickly
  with the number of waybills. Measurement on the Polkurier test API (2026-12-14, sandbox, sample labels, indicative
  lower bounds): 1–10 waybills under 0.4 s, 25 waybills 0.5–1.8 s, 50 waybills 17–23 s (2 MB file). Polkurier processes
  the waybills one by one, and downloads a label missing from its store from the carrier during the request and keeps
  it, so retrying the same waybills is usually faster. When the combined label request fails after it was sent (network
  error or an uncertain outcome, more than one order), the message suggests trying again in a moment or selecting fewer
  orders.
- **Handover protocol:** the section below the labels gives one PDF protocol per Polkurier account for the same orders
  as the labels (created, with a waybill, not cancelled) — the list the courier signs. Polkurier groups the protocol by
  carrier and sender address itself, usually several orders per page, so the file is not split by
  `bulk.label_group_size`, only above `bulk.max_shipments`. Measurement on the Polkurier test API (2026-12-15, sandbox):
  50 orders 0.7 s (571 KB), 150 orders 1.6 s (1.3 MB). The rules are those of the labels: the whole file is refused when
  any order does not qualify, the page shows the expected number of orders and parcels (Polkurier may silently leave an
  order out, so compare the rows of the protocol), and the file is not stored and has the same headers.
- **Server timeouts:** in the worst case one "Ship selected" request lasts
  `bulk.time_budget + 2 × (timeouts.total + 2 × 3 s)`. After the budget the run starts no further order, but the one in
  flight makes up to two API calls (the pickup window check and `create_order`), and each can wait for the API host
  guard (up to 3 s before and after the call). With the defaults that is about 102 s, with the largest values
  (`time_budget` 300, `timeouts.total` 55) about 422 s. The server limits must be higher: nginx `fastcgi_read_timeout`
  or `proxy_read_timeout`, Apache `ProxyTimeout`, PHP-FPM `request_terminate_timeout`, and behind Cloudflare the 100 s
  limit (fixed, so lower `bulk.time_budget`). `max_execution_time` is not the constraint here: on Linux it counts CPU
  time, and the action raises it anyway. The plugin cannot see the proxy or FPM limits; `polkurier:diagnose` always
  reports the computed time (the `bulk.request_time` check).
  - **A proxy timeout does not stop the run:** PHP keeps working and the result is stored in the session. The browser
    shows an error, but when you reopen the "Bulk shipping" page for the same shipments within 15 minutes you see a
    banner "The result of the last bulk send for these shipments is available" with a link to the result. Closing the
    browser tab does not stop the run either.
  - **A killed process** (`request_terminate_timeout`, out of memory, FPM restart) leaves the row "in progress", which
    after 120 s is read as uncertain ("Check in Polkurier"). The run lock expires after `time_budget + 180 s` only in
    stores that expire keys (Redis, DBAL, Memcached); a file lock (`flock`) and a semaphore are released together
    with the process.
- The review page builds the draft of every shipment: with 50 shipments that is a few hundred SQL queries, a few
  seconds. "Ship selected" builds the review only for the ticked rows: with 2 of 10 ticked, 58 queries instead of 82.
- An order whose submission threw an unexpected exception is shown as uncertain ("Check in Polkurier"), not as
  skipped: the exception may have happened after a successful `create_order`. The run stops, as with any uncertain
  outcome.

Removing the bulk action from the order list — a grid mutator as in "Quick action on the order list"
(`removeAction(OrderListShipmentActionMutator::BULK_ACTION, 'bulk')`); from the shipments list — a mutator of the grid
`polkurier_sylius_admin_polkurier_shipment` (`removeAction(PolkurierShipmentGrid::BULK_ACTION, 'bulk')`).

### Polkurier shipments list

**Polkurier → Polkurier shipments** is an overview of the Polkurier shipments of all channels (newest first). Actions
are done on the shipment page, which the order number in the list links to; the only action on the list is the
combined label of the selected orders ("Bulk shipping").

- Columns: channel, environment, **State**, **Polkurier order number**, waybills, **Polkurier status**, last and next
  status check, and **Simulated** (a shipment from the `mock` transport).
- States: **Draft**, **Sending**, **Created**, **Unknown**, **Cancelling**, **Cancellation unknown**, **Cancelled**;
  what to do in the uncertain states — steps 8 and 9 above.
- Filters: channel, environment, state, Polkurier status, simulated, creation date range, **Order number** and
  **Polkurier order number**. Both numbers match only the exact value, not a fragment.
- Every order is its own row: a shipment with an additional parcel has several rows with the same order number
  (a detached order opens its own page, step 11).
- The list does not show recipient data.

## Going to production

By default the plugin does not connect to Polkurier (`transport: mock`) and creates no real orders. Before going live
on production check, in order:

1. **Transport and order creation.** `polkurier_sylius.transport: http`. Creating orders is then active right away
   (`order_submission.enabled: true` by default); `false` switches it off for the whole installation. After switching from `mock` to `http` the simulated points saved in open
   carts are no longer valid ([Pickup point at checkout](#pickup-point-at-checkout)).
2. **The channel's production profile and token.** In **Polkurier → Polkurier API accounts** fill in for every channel the production
   profile (API address, login, token), and check it with the **Test production profile** button or with the command
   `bin/console polkurier:connection:test --channel=CODE --environment=production`.
3. **Switching the environment.** The plugin never switches the environment by itself: choose production in the channel settings
   and tick the confirmation when saving. From that moment actions on shipments create and cancel real, paid orders.
   Drop-off point confirmations count in one transport and environment only, so confirm them again
   ([Senders](#senders)).
4. **The encryption key.** The key file lies outside the repository and the database, but is covered by the backup (without it the tokens
   cannot be read); a separate plugin key is recommended instead of the Sylius payment key
   ([Encryption key and rotation](#encryption-key-and-rotation)). Changing the key after tokens have been saved requires the command
   `polkurier:encryption:rotate-key`. The file permissions (e.g. `chmod 600`) are checked by `polkurier:diagnose`.
5. **Several application servers.** `rate_limit.cache_pool`, `rate_limit.lock_factory`, `checkout.cache_pool`
   and `carrier_catalog.cache_pool` must point to shared stores (e.g. Redis). Check
   `bin/console polkurier:diagnose --require-shared-stores`: a local store is then an error (exit code `1`).
   Also on a single server point to a durable catalog pool so that clearing the application cache does not wipe the service lists.
6. **Trusted proxies.** Behind a reverse proxy or load balancer set `framework.trusted_proxies` (and `trusted_headers`);
   otherwise the per-client checkout limits see only the proxy address. The default checkout limits: `shop_budget: 100`,
   `account_budget` 60 % (that is 60), `client_lookups` 20 per IPv4 address or IPv6 /64 prefix and 100 in aggregate per /56 prefix
   in a 600 s window, `cart_attempts` 30 in 600 s ([Installation settings](#installation-settings)); adjust to the shop's traffic.
7. **Crons.** Statuses: `polkurier:shipments:sync-statuses` every 15 minutes and retention: `polkurier:retention:purge` once a
   day ([Automatic order status checks](#automatic-order-status-checks),
   [Data retention](#data-retention)). Without cron statuses are not refreshed (the status card warns after 3 hours),
   and recipient data is not deleted.
8. **Logs.** The Monolog channel `polkurier` with file rotation ([Logs and rotation](#logs-and-rotation)).
9. **Points map.** The map widget files are loaded without `integrity` (SRI), because they have no version in the name and send no
   CORS headers, so the widget code comes from the Polkurier map host (a TLS connection) without hash verification. If the
   shop sends a CSP header, allow the map host and the other sources from the table in the "Content Security Policy" item
   of the section [Installation settings](#installation-settings). You can also host the widget files on your own server
   (`points_map.*.script` and `stylesheet` as a path on the shop host), remembering to update them. The admin map
   (`admin_points_map.enabled`) is off by default: switching it on loads the same script into the administrator's session.
10. **Address on the label.** On the label of the first order of each carrier, check the street with the house and flat
    number (the plugin sends separate `street`, `housenumber` and `flatnumber` fields; how each carrier composes them
    is not confirmed). With the first order also download the protocol (**Download protocol (PDF)**) and check that it
    lists that order (the `get_protocol` contract is confirmed on the sandbox).
11. **Outbound traffic.** The server must be able to reach the API host of the channel's profile (HTTPS) and — for the notice
    about a newer plugin release — `repo.packagist.org:443`; if the outbound firewall does not allow it, set
    `update_check.enabled: false` ([Installation settings](#installation-settings)).
12. **Final check.** `bin/console polkurier:diagnose`, `bin/console polkurier:connection:test --channel=CODE`
    for every channel, and a first order on the sandbox account before switching to production.

## Diagnostics

### Admin panel

In the **Polkurier** section of the Sylius panel:

- **Operation log** — a read-only list of API call attempts per shipment (operation, result, error category,
  codes, `correlation_id`), without personal data and without free text from the API response;
- **Integration health** — a summary view: transport (`mock` / `http`), environment and account per channel, the last
  status synchronisation run, paused API hosts, the notice about a newer plugin release;
- **Polkurier shipments** — an overview of Polkurier shipments with their state and status
  ([Polkurier shipments list](#polkurier-shipments-list)).

### Console commands

Run the commands as the application user (like `www-data`); messages and logs are in English.

| Command | Purpose |
|---|---|
| `polkurier:shipments:sync-statuses` | checking order statuses from cron (options and exit codes: [Automatic order status checks](#automatic-order-status-checks)) |
| `polkurier:diagnose [--require-shared-stores] [--fail-on-warning]` | a check of the installation configuration, including the kind of lock stores and cache pools (local / shared / unknown), the `framework.trusted_proxies` setting (a warning when empty), the payment methods marked as cash on delivery in each channel (`cod.<CHANNEL>`, a warning when there are none) and whether the saved tokens are readable with the current key (`encryption.tokens`). With `--require-shared-stores` a local store is an error — use it on an installation with several application servers. Exit code `0` or `1` on errors; with `--fail-on-warning` also on warnings (an "unknown" result does not count). On a fresh installation, before the first `sync-statuses` run, the status sync check is a warning; a status sync backlog (`status_sync.backlog`, see "Capacity"), overdue marking of shipments as shipped (`auto_ship.backlog`) and overdue or given up status e-mails (`status_email.backlog`) are also warnings. When the sync runs or these counters cannot be read, the check is an error. The `bulk.request_time` check reports the longest time of a bulk send request and reminds about the proxy and PHP-FPM limits; it warns only in a web request, when `max_execution_time` is above zero, lower than that time and cannot be raised. The `plugin.version` check reports the installed and the latest known version from the cache (no network traffic) and is always OK, so it never breaks `--fail-on-warning` |
| `polkurier:connection:test --channel=CODE [--environment=sandbox\|production]` | a connection test of the channel's saved profile (`heartbeat`, `test_auth_api` — read-only); without `--environment` the channel's active environment. On the `mock` transport the result is marked as a simulation. Exit code `0` (success), `1` (test failed), `2` (invalid options, unknown channel or a channel without Polkurier settings) |
| `polkurier:retention:purge [--days=N] [--dry-run]` | retention of recipient data and read attempts (see [Data retention](#data-retention)) |
| `polkurier:encryption:rotate-key --new-key=PATH [--dry-run]` | re-encrypting the tokens with a new key (see [Encryption key and rotation](#encryption-key-and-rotation)) |

The full list of options and exit codes: `bin/console <command> --help`.

### Logs and rotation

The plugin logs to the Monolog channel `polkurier` (without logins, tokens and recipient data). An example of a separate file
with rotation in the shop application's `config/packages/prod/monolog.yaml`:

```yaml
monolog:
    handlers:
        polkurier:
            type: rotating_file
            path: '%kernel.logs_dir%/polkurier.log'
            level: info
            max_files: 14
            channels: ['polkurier']
```

For alerts it is enough to watch: a non-zero exit code of the `polkurier:shipments:sync-statuses` cron (`1` or
[`3`](#automatic-order-status-checks)),
`polkurier:diagnose --fail-on-warning` run periodically, and entries from the `warning` level on the `polkurier` channel
(e.g. a separate Monolog handler with `level: warning` and `channels: ['polkurier']` that sends a notification).

The ordinary `main` handler in the shop may still write this channel; if you do not want duplicates, add
`channels: ['!polkurier']` to it. The log does not rotate itself — without `rotating_file` (or `logrotate`) the file grows without end.

### Working with `correlation_id`

An error shown in the panel (e.g. "The order could not be created") has a correlation ID. The same ID
is in the `correlation_id` field of the log entry and in the Operation log. You find the entry like this:

```bash
grep 'CORRELATION_ID' var/log/polkurier-*.log
```

A log entry contains the operation, channel, environment and error category, but no recipient data or token.

### Data retention

Orders remember recipient data (the request snapshot, an overridden address, the recipient fingerprint), and every API operation
started from the panel or by a submission leaves a row in `polkurier_shipment_attempt` (the automatic status checks of the cron
write no row). `polkurier:retention:purge` removes them after the retention period:

- **anonymises** orders nobody handles or checks for more than N days — cancelled ones (counted from the cancellation),
  created ones with a final status (counted from the last status change) and other created ones whose status was not
  checked for the whole period (counted from the last check, without one from the creation of the order); a created
  order qualifies when no check is scheduled or the scheduled check is overdue by more than N days, so retention also
  works without the status cron; the link to the shipment, the order number and the status stay; an order cancelled in
  Polkurier (status `A`) that awaits acknowledgement in the panel loses only the request snapshot, the overridden
  address stays for re-shipping until someone acknowledges it;
- **clears the overridden recipient address and the recipient fingerprint of a draft** not changed for more than N days
  (counted from the last save); the draft, parcels, sender, description and pickup point stay, and the draft page shows
  the address of the order again;
- **deletes** read attempts (`status_sync`, `get_orders`, `get_label`, `get_protocol`) older than N days, except attempts of orders
  that are still open;
- **never touches** the attempts `create`, `cancel`, `release` and `resolve`, shipments in the sending, uncertain,
  cancelling or uncertain-cancelling state, or the content description and the additional carrier fields.

The history of cancelled orders keeps neither the snapshot nor the overridden address from the moment of cancellation.

N is `--days` (90 by default, range 30–3650); the work goes in batches of 500 rows with a short pause after every full
batch. `--dry-run` only counts.
Exit code `0` (success), `1` (the database rejected a step — the counters include batches committed earlier, details
in the `polkurier` channel log), `2` (invalid `--days`). An example of a once-a-day cron:

```cron
30 3 * * * www-data cd /var/www/shop && php bin/console polkurier:retention:purge --no-interaction --env=prod
```

Deleting a Sylius shipment through Doctrine (also together with its order) deletes its Polkurier draft in the same
transaction when it is the shipment's only row in `polkurier_shipment`, is in the `draft` state and has no attempt in
`polkurier_shipment_attempt`. A shipment with an order trace (a submission attempt, an order created, cancelled or
detached) still cannot be deleted (the `RESTRICT` foreign key) — this is a deliberate protection of the order history;
those rows go only through retention. Raw SQL bypasses this: before `DELETE FROM sylius_shipment`, delete the draft
itself, e.g. `DELETE FROM polkurier_shipment WHERE shipment_id = :id AND state = 'draft' AND NOT EXISTS (SELECT 1 FROM
polkurier_shipment_attempt a WHERE a.shipment_id = :id)`, after checking that the shipment has only that one row in
`polkurier_shipment`.

### Encryption key and rotation

API tokens are encrypted with the Halite key file pointed to by `polkurier_sylius.encryption.key_path` — by default the same
file Sylius uses to encrypt payment data. Keep the file outside the database and copy it together with database
backups: without it the tokens cannot be read.

Changing the key (`polkurier:encryption:rotate-key`):

1. Generate a new key **in a separate file** (`sylius:payment:generate-key` always writes to the payment key file,
   so do not use it here):

   ```bash
   php -r 'require "vendor/autoload.php"; ParagonIE\Halite\KeyFactory::save(ParagonIE\Halite\KeyFactory::generateEncryptionKey(), "config/encryption/polkurier.key");'
   ```

2. Check: `bin/console polkurier:encryption:rotate-key --new-key=config/encryption/polkurier.key --dry-run`.
3. In a maintenance window (with no editing of API accounts in the panel) run the same command without `--dry-run`. All tokens are
   encrypted again in one transaction — either all or none.
4. Set `polkurier_sylius.encryption.key_path` to the new file and run `bin/console cache:clear`. Until then
   the application will not read the tokens (there is no decryption with two keys).
5. If the old key was the Sylius payment key — **do not delete it**; Sylius still needs it.

The command changes neither the configuration nor the key files, and refuses when the new path is the current key, the file contains the same
key or is not a key, or when any token cannot be decrypted with the current key (then first
`polkurier:diagnose` and typing the token again). It prints only counters. Exit code `0`, `1` (refusal or an error
rolled back entirely), `2` (missing `--new-key`).

## Compatibility policy

The plugin follows [Semantic Versioning](https://semver.org/): incompatible changes only in a new major
version, new features in minor versions, fixes in patch releases. Steps after an upgrade and incompatible changes:
[`UPGRADE.md`](UPGRADE.md) (in Polish).

**Supported environment (1.x):** PHP ^8.4, Sylius ^2.3, a MySQL or MariaDB database. PostgreSQL and other platforms are not
supported — the plugin migrations abort with a message instead of being silently skipped. The Sylius schema must use the
standard table names (`sylius_*`): the plugin migrations create foreign keys to those tables (among others `sylius_channel`,
`sylius_shipment`, `sylius_shipping_method`), and the adapters query them by name.

**The plugin's public API in 1.x**, covered by the SemVer guarantee:

- the `polkurier_sylius` configuration keys and their default values ([Installation settings](#installation-settings));
- console commands (`polkurier:*`), their options and exit codes;
- admin panel route names (`polkurier_sylius_admin_*`);
- the plugin's Twig hooks (including the `polkurier_pickup_point` hookable);
- the database schema, changed only by the plugin migrations (tables with the `polkurier_` prefix).

**Outside the guarantee:** the plugin's PHP classes are internal and may change even in a patch or minor version. The ports
of the application layer (`Polkurier\SyliusPlugin\Application\Port`) are experimental extension points: you can
implement them, but their signatures may change in a minor version, which will be described in `CHANGELOG.md`. The types that appear in the signatures of these ports (query and result
objects) follow the same policy as the ports themselves.
The shop Twig functions (`polkurier_sylius_order_tracking`, `polkurier_sylius_order_tracking_for_email`,
`polkurier_sylius_customer_pickup_points`, `polkurier_sylius_customer_pickup_points_for_email`,
`polkurier_sylius_customer_pickup_point_brand`), the paths of the e-mail templates
(`@PolkurierSyliusPlugin/shop/email/_tracking.html.twig`, `@PolkurierSyliusPlugin/shop/email/_pickup_point.html.twig`) and the service ids of the port
adapters (e.g. `polkurier_sylius.protocol_provider.http`) are experimental in the same way.
The text of messages in the panel, in logs and in command output is not part of the API.

**Order events (experimental).** After an order is created, cancelled or detached and after its status changes, the
plugin publishes objects from `Polkurier\SyliusPlugin\Application\Port\Event` through the Symfony event dispatcher:
`ShipmentCreated`, `ShipmentCancelled`, `ShipmentDetached` and `ShipmentStatusChanged` (subscribe by class, e.g.
`#[AsEventListener(event: ShipmentCreated::class)]`). They carry only identifiers and codes, no personal data; read
the Sylius order number through `shipmentId`. An event is published after the write and after the shipment lock is
released, synchronously and at most once: a crash between the write and the publication loses it, so an integration
that needs certainty should reconcile with the database. A listener exception is caught and logged (the exception
class only) and does not undo the operation. Listeners also run in the cron commands and in bulk shipping — keep them
fast or hand the work to your own queue. The events follow the same policy as the ports.

**Admin panel permissions.** The plugin requires the `ROLE_ADMINISTRATION_ACCESS` role (access to the Sylius panel) and stops its
checks there: every panel administrator can perform all plugin actions — change Polkurier accounts and tokens, create
and cancel orders, download labels — for any channel. Sylius has no per-channel permissions, and the plugin does not
add them (this is the "full administrator" assumption). If the shop has administrators limited to selected channels,
treat access to the plugin as access to all channels.

## Upgrading

Steps after `composer update polkurier/sylius-plugin` (and incompatible versions): [`UPGRADE.md`](UPGRADE.md).
Changes between versions: [`CHANGELOG.md`](CHANGELOG.md). Both files are written in Polish. Update only this package (`composer update polkurier/sylius-plugin
--with-dependencies` if needed), not the whole project. Going back to the previous version is described in the
"Wycofanie aktualizacji" (rollback) section of [`UPGRADE.md`](UPGRADE.md): roll the migrations back before changing the package.

Check the version after the update (`composer show polkurier/sylius-plugin`): when a dependency in `composer.lock` is too
old, Composer may keep the previous plugin version without an error. Update that dependency together with the plugin, e.g.
`composer update polkurier/sylius-plugin polkurier/polkurier-sdk` for `1.2.0`. Install a release with migrations in a
maintenance window: until the migrations have run, the shop may fail outside the plugin pages too, e.g. when a cart is emptied.

## Uninstalling

> **Warning: irreversible data loss.** Dropping the tables deletes the channels' Polkurier accounts (encrypted tokens),
> shipping method mappings, senders, parcel templates, bank accounts, label addresses, shipping defaults, cash on delivery
> payment method marks, the links between shipments and Polkurier orders, the history of attempts
> and of synchronisation runs. Back up the database before you start. This does not cancel the orders in Polkurier themselves.

1. Disable the crons with `polkurier:shipments:sync-statuses` and `polkurier:retention:purge` and any Scheduler task.
2. Roll back the plugin migrations, from the newest to the oldest. The versions are listed by
   `bin/console doctrine:migrations:list` (namespace `Polkurier\SyliusPlugin\Migrations`); for each:

   ```bash
   bin/console doctrine:migrations:execute --down 'Polkurier\SyliusPlugin\Migrations\VersionRRRRMMDDGGMMSS'
   ```

   The plugin migrations have `down` methods, but the rollback aborts when a `polkurier_*` table contains data. After a database
   backup run them with the variable `POLKURIER_ALLOW_DESTRUCTIVE_DOWN=1` (only the value `1`). The migrations work only on
   MySQL/MariaDB. Do not use `doctrine:migrations:migrate first` — it would also roll back the Sylius migrations.
3. Remove the configuration import (`config/packages/polkurier_sylius.yaml`), the routes import
   (`config/routes/polkurier_sylius.yaml`) and the entry in `config/bundles.php`.
4. `composer remove polkurier/sylius-plugin`, then `bin/console cache:clear`. Remove the public assets directory
   `public/bundles/polkuriersyliusplugin/` (checkout script, carrier logos) if `assets:install` did not remove it.
5. If any `polkurier_*` table remains (e.g. after a manually rolled back migration), drop it only after
   checking `SHOW TABLES LIKE 'polkurier\_%'`. The encryption key file is shared with Sylius payments —
   do not delete it.

## After restoring the database from a backup

A restored database also rolls back the `polkurier_*` tables, while the orders created in Polkurier since the backup stay in
Polkurier. The plugin matches them with the database only through the `external_order_id` stored in the shipment row
([Working with shipments](#working-with-shipments), step 8): an order without a row in the restored database is unknown to it
and **will not be linked automatically**. Proceed in this order:

1. Disable the crons with `polkurier:shipments:sync-statuses` and `polkurier:retention:purge` and any Scheduler task, and set
   `polkurier_sylius.order_submission.enabled: false` (clear the cache), so that no action creates an order on outdated
   data. Shipments marked by the [channel's rule](#marking-the-sylius-shipment-as-shipped) after the backup are back to "ready";
   the first cron run marks them again (and sends the Sylius e-mail) if the event is within the 7-day window.
2. In the Polkurier panel review the orders created since the backup was taken and compare them with the shipments in
   **Polkurier → Polkurier shipments**. An order that is not on the list has to be handled in the Polkurier panel; the plugin will not
   recreate it or attach it to a Sylius order.
3. Resolve shipments restored in the state **Sending** or **Unknown** with **Check in Polkurier** (step 8). A shipment
   restored as a **Draft** whose order was created after the backup does not know about it: creating it again would
   produce a duplicate, paid order, so check it in the Polkurier panel first.
4. Only after the comparison switch `order_submission.enabled` and the crons back on. The statuses of the restored
   orders are refreshed by the regular `polkurier:shipments:sync-statuses` run. A similar situation (returning to a database
   backup while orders were created in the meantime) is described in the section "Wycofanie aktualizacji" of
   [`UPGRADE.md`](UPGRADE.md) (in Polish).

## Troubleshooting

| Symptom | Cause and action |
|---|---|
| The order status card warns that no run has finished for 3 hours; statuses do not change | The cron is not running (or runs as the wrong user / in the wrong environment). Run `bin/console polkurier:shipments:sync-statuses --dry-run` by hand, check the cron entry and `status_sync.enabled` |
| Statuses stop refreshing, the log shows a 429 response or a paused host | The API limit circuit breaker pauses the host for at least 60 s (up to 15 min on consecutive refusals) for all channels of the shop; the Polkurier limit is counted per IP address. Wait; reduce `status_sync.requests_per_minute` if the same IP address serves other systems |
| The service list in the mapping is empty or "not verified" after clearing the cache | The fetched carrier lists live in the `carrier_catalog.cache_pool` pool (`cache.app` by default), which disappears with the application cache. Click **Fetch services** again; on production point to a durable, shared pool (e.g. Redis) |
| An entry of `polkurier_status_email` stays in the state `sending` | The process was interrupted between the reservation and recording the result; a `sending` entry is not retried any more, so the e-mail for that status will not go out (the plugin prefers no notification to a duplicate). To inspect: `SELECT id, external_order_id, status_code, attempts, created_at FROM polkurier_status_email WHERE state = 'sending' ORDER BY created_at;`. Do not change the state by hand unless you are sure the e-mail was not sent: changing it to `failed` allows it to be sent again and the customer may receive a duplicate. Entries older than 90 days are deleted by the sync run itself |
| The Sylius shipment was not marked as shipped despite the channel's rule | Check in turn: the rule and its moment in the shipping defaults of the order's channel; the order created (not simulated) and, for "after the order is created", with a waybill; the event after the rule was saved and no older than 7 days; the Sylius shipment in the "ready" state; a working cron. `bin/console polkurier:shipments:sync-statuses --dry-run --channel=CODE` counts the shipments to mark; the cause of a failure (e.g. an exception of a shop listener) is in the `polkurier` log channel under the correlation id |
| The connection test is always "success", but nothing reaches Polkurier | The `mock` transport (the default) — results are simulated. Set `polkurier_sylius.transport: http` and clear the cache |
| Saving a token in the panel ends with an encryption error | The key file is missing or unreadable (`polkurier_sylius.encryption.key_path`, by default `SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH`) or the `sodium` extension is missing. Generate a key: `bin/console sylius:payment:generate-key`; check the read permissions for the application user |
| Saved tokens cannot be read after a server or key change | A different key was used than the one used when saving. Restore the original key file from the backup or type the tokens again |
| A 429 limit and diverging limits with several application servers | `cache_pool` and `lock_factory` must point to a shared store; check `polkurier:diagnose --require-shared-stores` |
| The shipping step shows the pickup point block for every method | The plugin assets are missing: `bin/console assets:install` |
| No carrier logo next to the shipping methods | Tick **Carrier logos at checkout** in the channel's shipping defaults; only methods mapped to a service of a known brand get a logo |
| A broken image is shown instead of the carrier logo next to a shipping method | The plugin assets are missing after an upgrade: `bin/console assets:install`; the server must send `.svg` files as `image/svg+xml` |
| After updating `symfony/ux-live-component` the panel does not react to clicks | Rebuild the shop frontend (e.g. `yarn build`) |

When reporting a problem, include the error's `correlation_id` and the plugin version; do not paste tokens or recipient data.

## Development

The plugin is developed and tested in Polkurier's private development repository. The repository
`Polkurier/polkurier-sylius-plugin` contains releases only; issues and changes are not made in it
directly.

## License

MIT — `LICENSE`. Parts derived from the Sylius Plugin Skeleton: copyright Sylius Sp. z o.o. (MIT).

Carrier logos (`public/carrier-logos/`) are trademarks of their respective owners, included with permission only to
identify the carrier in the shop checkout; they are not covered by the MIT licence (`public/carrier-logos/NOTICE.txt`).
