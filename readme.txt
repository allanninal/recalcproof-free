=== Recalcproof Renewal Shipping and Tax for WooCommerce Subscriptions ===
Contributors: allanninal
Tags: woocommerce, subscriptions, shipping, tax, renewals
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Recalculates each automatic renewal at your current shipping and tax rates, just before the card is charged. Preview first, limits you set, every change logged.

== Description ==

A WooCommerce subscription copies the shipping and tax it was sold with onto
every renewal, for as long as it runs. Change your shipping zones, your
courier's price or a tax rate, and every existing subscriber keeps paying the
old amount while you pay the new one.

Recalcproof shows what each renewal would cost at today's rates, and the paid
edition recalculates each automatic renewal just before the card is charged,
showing you every change before it makes one.

= Free, and paid with a 14-day trial =

**Free edition:** every renewal due in the next 7 to 60 days priced at today's
shipping and tax, what would differ, by how much and why; the gateways and
shipping methods that can be recalculated, with "Test this method"; the price
rises your customers may need to be told about, with each state's window, and
how many subscriptions have no earlier price to compare with; New York
pro-rata refunds that fall due when a customer cancels; and the log. It changes
no subscription, order or price, sends no email and runs nothing in the
background: to change a renewal, you edit the subscription
yourself. Free to download from
[GitHub](https://github.com/allanninal/recalcproof-free/releases/latest),
updated from there.

**Paid edition:** adds what acts. Recalculation at renewal within your limits,
approvals and pins, your store policy and exclusions, customer notices and the
hold on a rise they were not told about, grandfathering, the daily checks, the
line on the customer's account page and `wp recalcproof`. Every paid plan
starts with a 14-day trial that needs no card.
[Pricing and the trial](https://www.allanninal.dev/recalcproof/).

A duty a law may put on you is never behind the paid edition: the free one
shows the price rises it can see in the next 30 days and by when the customer
has to be told, and records the New York refunds it can see. It does not tell
or refund anyone for you.

= What it does =

What follows is the paid edition, except where it says otherwise.

* **Previews every upcoming renewal** (free too). What each would charge at today's
  rates: the stored total, the new one, the difference and the reason, for the
  next 7, 14, 30 or 60 days. Nothing changes until you switch Live on.
* **Recalculates at renewal, within your limits.** A maximum increase per
  renewal, as an amount or a percentage, a daily limit across all renewals, and
  products or shipping methods to leave alone. A renewal over a limit waits for
  your approval, and an approval covers only the numbers you saw. Decreases go
  through.
* **Never edits your subscriptions.** Only the renewal order changes. Turn
  Recalcproof off and every subscription is exactly as WooCommerce
  Subscriptions left it.
* **Tells the customer first, if you want.** An optional email, 7 days before a
  renewal that costs more by default (1 to 30), sent through WooCommerce's own
  emails, with how to cancel. Customers in California are told at least 7 days
  ahead and in New York at least five business days ahead, whatever the
  setting. With notices on, no renewal is raised without one, and a customer is
  never charged more than they were told.
* **Pins.** Promise one customer their price, and Recalcproof leaves their
  renewals alone. Or set any subscription to keep its sign-up amounts.
* **Says what the customer will pay.** The subscription screen and the
  customer's My Account page show the next renewal at today's rates, where it
  will change, and so does WooCommerce Subscriptions' own reminder before an
  automatic payment.
* **Checks your shipping methods against checkout** (free too). "Test this method" prices
  a few of your subscriptions the way Recalcproof does and the way checkout
  does. If another plugin makes them disagree, that method is left alone.
* **Logs everything** (reading and CSV export are free). Old and new totals, which line moved and why, for every
  renewal it changed or chose not to. Download it as CSV.
* **WP-CLI.** `wp recalcproof` previews, scans, pins and exports. Recalculating
  one unpaid renewal, approving and switching modes are dry runs until you add
  `--commit`.

= Price changes =

The free edition lists each rise due in the next 30 days, compared with the
customer's last paid order, with the state rule and the window for telling
them. A first order that was a free trial, or discounted only at sign-up, is
not an earlier price: those subscriptions are counted on their own line until
they pay a renewal. The paid edition also does the telling. Whatever raised what a subscriber pays for their items or shipping (you in
the subscription editor, a bulk-price plugin, a quantity change), Recalcproof
compares it with what they last paid and:

* **Tells them in their state's window.** Customers whose billing or shipping
  address is in California, New York, Minnesota, Virginia, Colorado or
  Connecticut are emailed in the window that state's automatic-renewal law
  sets for a price change; everyone else on your notice lead time when
  customer notices are on. The email lists what went up and how to cancel, and
  each one is kept, with its text, on the Notices tab.
* **Holds a rise they were not told about in time.** That renewal is charged
  what they last paid, once; the subscription keeps its new price for the next
  renewal, which is told in time. In Live with Stripe. Elsewhere, or when a
  product or quantity changed rather than a price, the renewal is charged and
  you are warned on the Upcoming tab, in the log and on the subscription.
* **Grandfathering.** Keep chosen subscribers (by subscription, or by product
  and sign-up date) on what they pay now until a date. Before it ends, each is
  emailed in their window, wherever they live.
* **New York's choice.** The New York email has an "Accept the new price"
  link (paid). A New York customer charged a rise without accepting who cancels
  within 14 days is listed under "Refunds due" with the pro-rata amount (free
  too). Recalcproof never refunds by itself. It cannot see a rise on a renewal
  with no earlier paid order at the recurring price, a cancellation made while
  it was not active, or an acceptance taken outside its link.
* **WP-CLI.** `wp recalcproof price-changes` lists the rises in upcoming
  renewals and what each will meet; `--notices` and `--send` run the daily
  emails.

The state rules are read from each statute and listed with their citations in
the plugin's code. They are not legal advice, and Recalcproof does not make a
store compliant: it times and records the notices you choose to send.

= What it checks =

A daily check prices every renewal due in the next 30 days and reports (in the
free edition, the same check runs when you press "Run a check now"):

* Shipping has changed since sign-up
* Tax has changed since sign-up
* Free shipping no longer qualifies
* Shipping method no longer offered
* Renewals Recalcproof could not price

The last one matters most: a renewal Recalcproof could not price is never
reported as "no change".

= What it will not do =

It refuses rather than guesses. Each of these is left exactly as it was, with
the reason shown:

* Shipping methods other than Flat rate, Free shipping and Local pickup: Table
  Rate Shipping, live carrier rates (UPS, FedEx, USPS, DHL), and flat rates
  priced by weight.
* Stores that enter prices including tax.
* Subscriptions with more than one shipping package, switched subscriptions,
  and payment schedules it does not recognise.
* PayPal Standard, and any gateway that sets the amount on its own side.
* Third-party tax services, and subscriptions in a currency other than the
  store's when a multi-currency plugin is active.
* Manual renewals, which WooCommerce already reprices at checkout.
* A subscription whose free shipping no longer qualifies: Recalcproof does not
  pick a paid method for it. That is your call.
* Staging copies: nothing is applied or emailed from a copy of your store.

Live recalculation starts with Stripe. Other gateways that allow amount
changes get Preview until each passes its own test.

== Installation ==

1. Install and activate the plugin. WooCommerce Subscriptions 9.3, 9.4 or 9.6 is
   required. 9.5 has not been tested: on it, and on any version not listed,
   recalculation is paused and renewals charge as WooCommerce Subscriptions would.
2. Open **WooCommerce → Recalcproof**.

The free edition is ready at once: press "Run a check now", or open the
Upcoming tab. To install it, download `recalcproof-<version>.zip` from the
latest release on GitHub and upload it under Plugins.

The paid edition starts in Preview, with the store policy set to keep the sign-up amounts,
so installing it changes no renewal. Choose a policy and limits on the Policy
tab, watch the Upcoming tab, and go Live when the numbers look right.

== Screenshots ==

1. Overview: what your next 30 days of renewals would collect at today's rates.
2. Upcoming: every renewal, what it would charge, and why.
3. Policy (paid): what to recalculate, your limits, customer notices, and Go Live.
4. The subscription screen: the next renewal at today's rates.

== External services ==

Recalcproof contacts the external services below.

**Freemius** — `api.freemius.com`, `wp.freemius.com`

Licensing, the trial and updates, provided by Freemius, which is also the
reseller. On activation it asks whether you want to opt in; decline and it
sends nothing beyond an anonymous activation record. Opt in and it sends your
site URL, admin email and WordPress and PHP versions, so licences can be issued
and updates delivered. It never receives subscription, order or customer data.

Their [terms of service](https://freemius.com/terms/) and [privacy
policy](https://freemius.com/privacy/).

**GitHub** — `api.github.com` (free edition only)

The free edition checks for updates by asking GitHub for the latest release of
allanninal/recalcproof-free, at most once every twelve hours, and downloads the
new version from `github.com` when you choose to update. The request carries
nothing about your store beyond what any web request does (your server's IP
address and a WordPress user agent). The paid edition does not contact GitHub;
it updates through Freemius.

GitHub's [terms of service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service)
and [privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

Recalcproof does not call your payment gateway. It changes the renewal order
before WooCommerce Subscriptions asks the gateway to charge it, so the gateway
charges the order as it finds it. Customer notices are sent through
WooCommerce's own email system, from your store.

== Licensing and privacy ==

The paid edition is sold through Freemius (freemius.com), which is also the reseller and delivers it. The free edition is published on GitHub. There is no wordpress.org listing.

Every plan starts with a 14-day trial that needs no card. Plans differ by the number of sites the licence covers, not by what the plugin does.

When a trial or licence ends, Recalcproof goes back to the free edition: it still prices your renewals, lists the price rises and shows the log, while recalculating, holding, emailing, the daily jobs and WP-CLI stop. Renewals are charged at the amounts stored on each subscription, as if Recalcproof had never been installed, including any you had grandfathered or pinned: check the Notices tab. Your settings and log are kept. None of it is deleted.

Updates arrive in your WordPress dashboard: for the paid edition through Freemius while the licence is active, for the free edition from GitHub.

No order or customer data leaves your server. The log, the scan history and the record of notices sent are kept in your database.

Recalcproof is released under the GPL, version 2 or later, like WordPress itself.

== Frequently Asked Questions ==

= Doesn't WooCommerce Subscriptions already do this? =

No. A renewal order is built from the subscription, which holds the shipping
and tax from the day it was sold, and nothing recalculates them for an
automatic renewal.

= What does the free edition do? =

It presents and changes nothing. See "Free, and paid with a 14-day trial"
above. Its price comparison uses the last paid order, so a subscription that
has not paid an order yet cannot be compared.

= Which payment gateways? =

Live recalculation with Stripe. Other gateways that allow amount changes get
Preview first and move to Live one at a time.

= What if rates rise again after a customer was told? =

They are charged the amount in their notice. If today's tax alone would take
even that higher, the renewal is left at its stored amount and the next notice
tells them the new one.

= What if a renewal fails and is retried? =

A retry charges the renewal as it already is. To recalculate an unpaid
renewal at today's rates, choose "Recalculate at today's rates" in its Order
actions.

= Does it make my store compliant with automatic-renewal laws? =

No. It sends price-change notices in the windows six state laws set, holds a
rise that was not told in time, and keeps the record. What a law requires of
your store as a whole, and the wording of your emails, are for your own
lawyer.

= What happens if I deactivate it? =

Renewals are charged at the amounts stored on each subscription. Nothing needs
undoing, because Recalcproof never changed a subscription.

== Changelog ==

= 1.2.2 =
* Fixed: apostrophes were missing from plain-text emails. The "Next payment, at today's rates" row in WooCommerce Subscriptions' emails read "todays", and the paid edition's two customer notices dropped apostrophes from names, products and your own heading or added text ("O'Brien" arrived as "OBrien"). HTML emails were not affected.
* Fixed: the PHP error log no longer fills with "Array to string conversion" warnings on renewals the paid edition has recalculated or held. Amounts and behaviour are unchanged.

= 1.2.1 =
* Works with WooCommerce Subscriptions 9.6. With 1.2.0 on 9.6, recalculation was paused: every renewal charged its stored amount and the screens said the version had not been tested.
* WooCommerce Subscriptions 9.6 names the amount in its automatic renewal and free trial reminders, and it is the subscription's stored amount. Where Recalcproof will recalculate the renewal, the paid edition adds a sentence to that reminder giving the amount at today's rates. It adds nothing where the stored amount is what will be charged.
* Fixed: where the paid edition was about to hold a price rise the customer had not been told about, My Account could still show the next payment at the new price. It now shows no figure there.
* Tested with WooCommerce Subscriptions 9.3, 9.4 and 9.6, on both order storage types. 9.5 has not been tested, so recalculation stays paused on it.

= 1.2.0 =
* Fixed: a first order that was a free trial, or discounted only at sign-up, is no longer treated as the earlier price. With customer notices for price changes on and Live, 1.1.0 could hold the first renewal after a free trial at 0.00 for a customer in a state with a notice rule. Baselines already taken from such an order are dropped.
* New York refunds due are detected in both editions, including a rise the paid edition could only warn about.
* The price rise list says how many subscriptions have no earlier price to compare against.
* Deleting the plugin now removes the grandfathering option too.
* A free edition. Without a trial or licence Recalcproof now works as the free edition instead of showing a locked screen: every renewal due priced at today's shipping and tax, why each would or would not change, the gateway and shipping method checks, the log with CSV export, and the price rises due in the next 30 days with the date each state expects the customer to be told. It changes no subscription, order or price and sends no email.
* The free edition is published on GitHub and updates from there.
* Recalculating, limits, approvals, pins, customer notices and the price hold, grandfathering, the daily jobs, My Account's next-payment line and WP-CLI are the paid edition, with the same 14-day trial.

= 1.1.0 =
* Price changes: a rise in what a subscriber pays for their items or shipping since they last paid is emailed in their state's window (California, New York, Minnesota, Virginia, Colorado, Connecticut), or on your lead time when customer notices are on, with how to cancel. Every email is kept with its text.
* A rise the customer was not told about in time is charged at the previous price once, in Live with Stripe, and warned about elsewhere.
* Grandfathering: keep chosen subscribers on their price until a date, with a notice in time before it ends.
* New York: an "Accept the new price" link, and a "Refunds due" list for customers who cancel within 14 days of a raised charge they did not accept.
* Customers in Minnesota, Virginia, Colorado and Connecticut are now told at least a day before a renewal that costs more.
* `wp recalcproof price-changes`.

= 1.0.1 =
* Customer notices follow the customer's state. A customer whose billing or shipping address is in California is emailed at least 7 days before a renewal that costs more, and in New York at least five business days before (New York public holidays counted), whatever the store's setting; neither is emailed more than 30 days ahead. A notice that could not go out in time leaves that renewal at its stored amount, and the next one is told in time.
* The notice says how to cancel, with a link: Remindproof's cancel page when Remindproof is active, otherwise the subscription in My Account.

= 1.0.0 =
* First release.
* Recalculates automatic renewals at today's shipping and tax, just before the card is charged, with Stripe. Other gateways that allow amount changes get Preview.
* Preview mode, limits per renewal and per day, approvals, pins, and a per-subscription policy.
* Optional customer notices before a renewal costs more; never charged more than the notice said.
* A daily check of the next 30 days of renewals, and "Test this method" against checkout.
* Every renewal logged, changed or not, with a CSV export.
* Tested with WooCommerce Subscriptions 9.3 and 9.4, on both order storage types.
