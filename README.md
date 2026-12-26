# Parcelpoint

[![CI](https://github.com/vovaddk/parcelpoint/actions/workflows/ci.yml/badge.svg)](https://github.com/vovaddk/parcelpoint/actions/workflows/ci.yml)

**Nova Poshta branches and parcel lockers for WooCommerce. One order never gets two labels, and an outage of the carrier
never blocks the checkout.**

Nova Poshta is the largest parcel carrier in Ukraine, and most parcels there go to a branch or a locker, not to a door.
Parcelpoint lets customers pick that point at the checkout, shows the live price and creates the shipping label from the
order.

> **This is an unofficial extension and a portfolio project.** It is not affiliated with, endorsed or supported by Nova
> Poshta. It has only ever talked to the stand-in in this repository, **never to the real API**. Read
> [What is assumed](#what-is-assumed) before you point it at a real account.

WordPress 6.8+ · WooCommerce 10.0+ · PHP 8.1+ · both order storages (HPOS and posts) · no runtime dependencies · no build
step · English and Ukrainian

![Choosing a branch in the Checkout block](docs/checkout-block.png)

## Try it

You need Node 22 or later. The demo runs in [WordPress Playground](https://developer.wordpress.org/playground/), without
Docker, PHP or a database server.

```bash
git clone https://github.com/vovaddk/parcelpoint.git
cd parcelpoint
npm ci
npm run demo
```

The first start downloads WordPress and WooCommerce and takes a few minutes. The shop is ready when the terminal says so.

1. Put a [notebook](http://localhost:8089/product/notebook/) into the cart and go to the
   [Checkout block](http://localhost:8089/checkout/) or the [classic checkout](http://localhost:8089/classic-checkout/).
   Search for `Львів` or `Lviv`.
2. Open the order in the [admin area](http://localhost:8089/wp-admin/admin.php?page=wc-orders) (`admin` / `password`) and
   create the label.
3. Break the carrier on <http://localhost:9420/>: down, slow, garbage, too many requests, or "lost", where the label is
   created and the answer never arrives. Then try both again.

Ctrl+C stops the demo and its data is gone. Other ports: put `PARCELPOINT_PORT=8889` and `MOCK_PORT=9421` into a file named
`.env`. The shop listens on all network interfaces, so do not run it in a network you do not trust.

<img src="docs/checkout-classic-phone.png" width="300" alt="The classic checkout on a phone with a parcel locker chosen"> <img src="docs/label-form.png" width="260" alt="The panel in the order with the form for a new label"> <img src="docs/label.png" width="260" alt="The panel with the finished label">

## How it works

### One order, one label

The API has no idempotency key. Send the same request twice and you pay for two labels. So the shop has to be careful
on its own:

```mermaid
stateDiagram-v2
  [*] --> Sending: claim the row
  Sending --> Failed: refused, or broke off before the request
  Sending --> Created: number received
  Sending --> Uncertain: timeout, lost connection, unreadable answer
  Uncertain --> Created: found in the carrier's list
  Uncertain --> Failed: not in the list after 5 minutes
  Uncertain --> Deleted: a person has checked the cabinet
  Failed --> Sending: try again
  Created --> Deleted: deleted by the shop or the carrier
  Deleted --> Sending: new label
```

- **A row with a unique order ID is the right to send.** A double click, two managers and the bulk job all compete for it in
  one SQL statement. Whoever loses does not send.
- **Doubt is written down before the request, not after.** If PHP dies in the middle, the row already says that a label may
  exist.
- **Only a clear refusal takes the doubt back.** After a timeout nothing new is requested until the carrier's own list was
  searched for the reference of this order. A background job does that, and there is a button for the impatient. A list that
  breaks off or a match without a number is not taken for "not found".
- **Nobody gets stuck.** If the carrier never gives a clear answer, a person can look into the business cabinet and tell the
  shop that there is no label. That counts only for what this person has seen: a label found since then stays.

### The checkout does not depend on the carrier

- **City and branch search runs on the shop's own tables.** The directory is downloaded once a day by Action Scheduler, page by
  page. A broken download continues where it stopped. The new directory replaces the old one only when it is complete.
- **The live price has three seconds.** After that the customer sees your fixed price, and for a minute nobody else waits for
  the carrier. Prices are cached for 12 hours per city, weight, size and value.
- **The server checks the point again** when the order is placed: that it exists, is open, and takes the weight and size of the
  parcel. If the chosen point changed in another tab, the customer is asked and not surprised.

### One picker, everywhere

The Checkout block, the classic checkout, the order screen and the settings share [one script](assets/picker.js) without
a framework: two comboboxes that work with arrow keys, screen readers and thumbs. Points that cannot take the parcel are
shown with the reason and cannot be chosen.

### Orders

- Labels from the order screen, or for many orders at once with a bulk action in the background.
- The label opens as a PDF through the shop, so that the API key never reaches the browser.
- Every 30 minutes the parcels under way are looked up. New statuses go into the order notes. A collected parcel completes
  the order and a refused one puts it on hold (both can be changed). Cancelled and refunded orders are left alone.
- Customers see the tracking number in their account and in emails.

### Security and privacy

- Every action checks a nonce and the right to edit that order.
- The API key belongs into `wp-config.php`. A key saved in the settings is never printed back, neither on the screen nor in
  the WooCommerce REST API.
- Requests and answers are never logged. A log line holds the method, the duration and the error text of the carrier, from
  which the key, phone numbers and email addresses are removed.
- Shipments are part of the WordPress tools for exporting and erasing personal data, and there is a text for the privacy
  policy.
- Deleting the plugin removes its tables, options, order data, shipping methods and jobs, also when WooCommerce is
  switched off.

## Use it in a shop

Copy the folder to `wp-content/plugins/`, activate it and add the key of your business cabinet to `wp-config.php`:

```php
define( 'PARCELPOINT_API_KEY', '…' );
```

Choose the sender and the branch you ship from under **WooCommerce → Settings → Shipping → Nova Poshta**, then add the
method to a shipping zone. Make the phone field of the checkout required: the carrier does not take parcels without it.

![The settings](docs/settings.png)

Another carrier can be plugged in with the filter `parcelpoint_carrier` and a class that implements
[`Carrier`](src/Carrier/Carrier.php).

## What is assumed

The official documentation refuses automated readers, so the client was written from what several open-source clients of
API 2.0 agree on. The stand-in was written from the same reading, which means that **the tests prove the logic of the
plugin, not that the real API behaves like this**. Check these points first with a real account:

- An answer with `success: false` means that no label was created.
- A new label appears in `getDocumentList` within five minutes, with our reference in `InfoRegClientBarcodes`, and the
  list ends with an empty page.
- `getCities` and `getWarehouses` can be read for the whole country, 500 rows at a time.
- Parcels to lockers are sent as `WarehouseWarehouse`, like those to branches. One source uses `WarehousePostomat`.
- The limits of a point are the ones in its own record (`TotalMaxWeightAllowed`, `PlaceMaxWeightAllowed`,
  `ReceivingLimitationsOnDimensions`). A limit of `0` means "not stated", not "nothing fits".
- The sender pays. The API refuses "recipient pays" for lockers, so it is not offered.
- The address for printing labels, which contains the key. It is only ever called from the server.

## Working on it

| Path | |
| --- | --- |
| `src/Domain/` | Rules without WordPress: parcels, limits, phone numbers, search text, statuses |
| `src/Carrier/` | The interface, and Nova Poshta behind it |
| `src/Directory/` | Cities and points: download, exchange, search |
| `src/Checkout/` | Shipping method, prices, both checkouts, search routes |
| `src/Shipment/` | Labels and tracking |
| `src/Admin/` | Settings, order panel, order list |
| `mock/` | The stand-in for the carrier, with an invented directory and faults on demand |

You need PHP 8.1 or later and Composer for this part.

```bash
npm ci && composer install
npm run lint:js && npm run lint:php    # ESLint, WordPress coding standards
npm run stan                           # PHPStan level 8
npm run test:unit
npm run test:sqlite                    # integration tests on real WordPress and WooCommerce with SQLite; run the demo once before
npm run test:integration               # the same and the rest on MariaDB, needs Docker
npx playwright install chromium && npm run test:e2e    # starts the demo if it is not running
npm run i18n                           # rebuild languages/ after a change of texts
```

`npm run docker:demo` starts the demo on Apache and MariaDB instead, `npm run docker:remove` deletes it.

The integration tests run twice, with orders in their own tables and with orders in posts. One of them starts several
processes that ask for the same label at once. It needs MariaDB and is skipped on SQLite.

### What has been tested

On one Windows computer, on 26 December 2026:

| Check | Result |
| --- | --- |
| ESLint, PHPCS, PHPStan level 8, translation up to date | passed |
| 42 unit tests | passed |
| 76 integration tests on SQLite, WordPress 7.2 and WooCommerce 11.4.1, with each order storage | 75 passed, 1 skipped |
| The same on WordPress 6.8 and WooCommerce 10.0.4 | 75 and 74 passed, 1 and 2 skipped. PHPUnit still ends with an error code, because of a warning from the SQLite plugin and three PHP 8.5 deprecations in WooCommerce |
| 12 browser tests on the demo shop: Chromium on a desktop and in phone size, with axe on the picker | passed |

GitHub Actions repeats the static checks, the browser tests and, on MariaDB 11.4, all 76 integration tests: with PHP 8.3,
WordPress 7.2 and WooCommerce 11.4.1, and with PHP 8.1, WordPress 6.8 and WooCommerce 10.0.4. Nothing is skipped there, so
the test with parallel requests runs too. The first run failed on the older versions and showed that an unwritable log could
stop a checkout. That is fixed and has a test.

**Not tested:**

- **The real API.** See above.
- **The Docker demo** (`npm run docker:demo`). Only its database, the stand-in and the test container run in GitHub Actions.
- Real phones and screen readers, Safari and Firefox, multisite networks, other themes and other checkout plugins.

## Limits

- **Hryvnias only for live prices.** Shops with another currency show the fixed price.
- **No cash on delivery through the carrier.** The order panel warns about it when an order is paid that way.
- **Address rules are per country in WooCommerce.** Street, city, region and postcode become optional for Ukraine. Orders with
  another shipping method are still refused without the ones your shop requires, but these fields are not marked as
  required. A setting turns this off.
- **One parcel per order.** Its size is estimated by piling the items on their largest side. The manager
  can correct it before the label is made.
- **To the door is not supported**, only branches and lockers.
- **A label that shows up at the carrier later than five minutes after a timeout** would be missed, if somebody then
  asks for a new one. Before every new attempt the list is searched once more, which makes this window small, not zero. Web servers
  whose clocks differ by minutes make it larger.
- **WP-Cron needs visitors.** On a quiet shop run Action Scheduler from the system cron.
- **SQLite is for the demo.** The promises about parallel requests are meant for MariaDB and MySQL.

## License

[GPL-2.0-or-later](LICENSE). Nova Poshta is a trademark of its owner. This project uses the name only to say which carrier it
works with.
