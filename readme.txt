=== TCGiant Sync ===
Contributors: tcgiantteam
Tags: ebay, woocommerce, sync, inventory, tcg
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 3.53.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync your eBay TCG listings to WooCommerce automatically — and push WooCommerce products back to eBay as new listings. Import products, map categories, keep inventory in sync, and create listings in both directions.

== Description ==

TCGiant Sync bridges your eBay store and WooCommerce, enabling automatic import and synchronization of trading card game (TCG) product listings.

**Free Features:**

* Connect to eBay via secure OAuth 2.0
* Import up to 50 active eBay listings to WooCommerce
* Automatic product mapping and category organization
* Real-time inventory synchronization
* Live sync dashboard with status monitoring
* Activity logging for troubleshooting
* **Push to eBay** -- create new eBay listings directly from WooCommerce (single product or bulk)
* **Unified "eBay Listing" tab** -- guided step-by-step flow: Item Type, Category, Condition, Push
* **Category auto-suggestion** -- eBay suggests the best leaf categories from your product title
* **Visual card selectors** for Item Type (Trading Cards / Coins) and Condition (Graded / Ungraded)
* **Pre-push readiness checklist** validates category, condition, policies, images, and title length
* Per-product eBay Category and Condition overrides
* **Per-product Listing Type & Duration** — choose Fixed Price or Auction, with duration from 1 day to GTC, per product or as global defaults
* **eBay auctions stay on eBay** -- a product on a running auction shows its opening or current bid with a link to the auction, and cannot be bought on your website; importing auctions you start on eBay is a setting of its own
* **Per-product Shipping Policy** — override the default fulfillment policy on individual products
* **"All Other" item type** — list non-collectible products (electronics, clothing, etc.) with simple conditions, no grading required
* eBay ConditionDescriptor support — Graded (PSA, BGS, SGC, CGC, etc.) and Ungraded conditions for Trading Cards and Coins categories
* Business Policy management (Shipping, Returns, Payments) with one-click fetch
* **eBay listing templates** -- design the description around your product's own, from five starters or your own HTML, with a preview of exactly what eBay gets; convert your WP-Lister templates

**Pro Features (requires license key):**

* Unlimited product imports
* Priority support

== Installation ==

1. Upload the `tcgiant-sync` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Ensure WooCommerce is installed and active.
4. Navigate to **TCGiant Sync** in the admin menu.
5. Click **Connect to eBay** to authorize your eBay account.
6. Select your store categories and start syncing!
7. To push listings to eBay, configure Export Defaults in Settings (Category ID + Business Policies), then use the **Push to eBay** button on any product.

== Frequently Asked Questions ==

= Can I push WooCommerce products to eBay? =

Yes! Open any product and click the **"eBay Listing"** tab. Follow the guided 4-step flow: choose Item Type, select a Category (or let eBay auto-suggest one from your title), set the Condition, then review the readiness checklist and click Push. You can also bulk-push from the WooCommerce Products list.

= What is the "eBay Listing" tab? =

The eBay Listing tab is a unified product panel that replaces the old "Grading & Condition" and "TCGiant Sync" tabs. It walks you through 4 steps: (1) Item Type, (2) Category, (3) Condition, (4) Push to eBay. Each step uses visual card selectors instead of dropdowns, and includes a readiness checklist to catch issues before you push.

= What are eBay Business Policies? =

Business Policies are eBay's system for managing reusable Shipping, Return, and Payment settings across your listings. Your seller account must be enrolled to use the Push to eBay feature. Most accounts are enrolled automatically — if not, you can enroll at bizpolicy.ebay.com.

= Does this plugin require WooCommerce? =

Yes. WooCommerce must be installed and active for TCGiant Sync to function.

= How many products can I sync for free? =

The free tier supports up to 50 active synced products. Upgrade to Pro for unlimited imports.

= Is my eBay data secure? =

Yes. TCGiant Sync uses eBay's official OAuth 2.0 sign-in, by way of our relay. The eBay developer keys stay on the relay and never reach your site. Your shop's eBay tokens are stored in your WordPress database with the plugin's other settings, and are never shown on the plugin's screens.

= How does inventory sync work? =

When a product sells on either eBay or WooCommerce, the plugin automatically adjusts stock levels on the other platform to prevent overselling.

= Will a staging copy of my shop change my eBay listings? =

Not if TCGiant Sync can tell it is a copy. A copy of your shop carries your eBay connection with it, so TCGiant Sync decides on every site whether it is the live shop, and a site it treats as a copy sends nothing to eBay: no stock changes, no new, revised, ended or relisted listings, no picture uploads and no tracking numbers. It still reads from eBay, so imports carry on. A notice on the TCGiant Sync screens says when a site is being treated as a copy, and why.

A site is treated as a copy when any of these is true:

* WordPress's environment type (WP_ENVIRONMENT_TYPE) is local, development or staging. Many hosts set this on their staging sites for you.
* Its address is localhost, a private network address, a machine name with no domain, an address of a local development tool (DDEV's .ddev.site, Lando's .lndo.site, Docksal's .docksal.site), or ends in .local, .localhost, .localdomain, .lan, .test, .example, .invalid or .internal.
* A subdomain in front of your own domain is staging, stage, stg, dev, development, test, testing, uat or preprod (a number after it counts too, as in staging2), or starts or ends with staging, stage, stg, dev or test and a hyphen, as in staging-yourshop or yourshop-stg. Your own domain name is never looked at, so webdev-supplies.com and test.co.uk are live shops, while dev.yourshop.com is a copy.
* It is a Kinsta env- address or a WP Engine environment whose name ends in stg or dev.
* Its address is in a first folder with one of the words above, as in yourshop.com/staging.
* Since 3.31.0: it is not at the address your eBay account was connected at, or at one an administrator has since confirmed with "This is my live shop". TCGiant Sync remembers the address your shop was at when you connected eBay - or, for a shop connected before 3.31.0, the address it was at when it was updated - so a copy anywhere else is kept off eBay, whatever its address looks like: a host's temporary address such as Cloudways' cloudwaysapps.com or GoDaddy's myftpupload.com, a backup restored under another domain, or a name you choose yourself.

That last rule cannot catch a copy made before your live shop was updated to 3.31.0: such a copy remembers its own address when it is updated.

A staging copy that was updated before your live shop and is then copied over it is put right without asking when it was at a host's temporary address (Cloudways, Flywheel, Pressable, GoDaddy, InstaWP, WordPress.com, Pantheon, Kinsta or WP Engine) or was WP Staging's copy in a folder of your shop: your live shop takes its own address back at its first page load. That leaves two things the rule cannot catch. A copy of such a staging copy made at a domain of its own looks exactly like your live shop after the push, so it sends changes too; so does a copy, at a domain of its own, of a shop that lives on a host's temporary address and was connected to eBay before 3.31.0. And two that need the button. A shop that lives on a host's temporary address is not put right by itself when a staging copy is pushed over it: press "This is my live shop" after the push, as the notice and the email ask. A copy of a shop that lives in a folder, made at the root of its domain, is caught, but so is a real move out of a folder. Nor can the rule catch a copy at the same address as your live shop, or one whose address is changed only in its wp-config.php. On a copy like that, set WP_ENVIRONMENT_TYPE to staging, or add define( 'TCGIANT_SYNC_IS_STAGING', true ); to its wp-config.php, as soon as you make it.

The decision comes from your site's address as saved in WordPress (or WP_HOME in wp-config.php), so it is the same whether the plugin is running in a page, from WP-CLI or from a server cron job. If your wp-config.php builds WP_HOME from the visiting address, as Bitnami's (AWS Lightsail) does, a WP-CLI run given no --url has no real address to go by and follows what the last admin page load decided. Given --url (or a url in wp-cli.yml), it goes by that address. The address your eBay connection is kept to is always the one saved in WordPress, never WP_HOME, so a visit on another name - your server's IP address, say - is not taken for a move.

= My live shop is being treated as a staging copy. What do I do? =

If it is your address that looks like a copy - a live shop at dev.yourshop.com, for example - an administrator can press "This is my live shop" in the notice on the TCGiant Sync dashboard. That applies to that exact address only: a copy at any other address is judged by its own address again.

If you have moved your shop to a new address, TCGiant Sync keeps it off eBay until you say so, in case it is a copy: a notice on every admin screen names the address your eBay account was connected at and the address now. Press "This is my live shop" there. Nothing your website sold in between was sent to eBay, so check those orders against your eBay listings.

The button cannot overrule WP_ENVIRONMENT_TYPE. If WordPress says your live shop is a staging or development site, change that where it is set: in wp-config.php, or in your host's settings.

You can also decide it yourself in wp-config.php, above the line that says "That's all, stop editing!":

`define( 'TCGIANT_SYNC_IS_STAGING', false );` treats the site as your live shop, whatever its address or environment type.

`define( 'TCGIANT_SYNC_IS_STAGING', true );` keeps the site off eBay, whatever its address.

Only set it to false on the live shop itself. If you then copy the site, the copy takes wp-config.php with it on many hosts, and would send changes to eBay too.

= Does it work with eBay auctions? =

Yes, with one rule: a product on a running eBay auction cannot be bought on your website. Where Add to cart would be, it shows "Auction on eBay" with the opening bid, or the current bid once someone has bid, and a link to the auction. Its website price is the opening bid, which no longer climbs with every bid. A website sale used to take the item at whatever the bidding had reached, and then either sold it twice or ended the auction, which cancels every bid.

Auctions you start on eBay become products only when "Import eBay auctions" is on (Settings, Import Settings). It is off for new shops. It was turned on at the 3.28.0 update for shops that already had products imported from auctions, so theirs keep arriving. Either way, products already linked to an auction keep syncing.

An auction is always one item, so stock changes are not sent to it. When a product runs out:

* An auction with no bids is ended, if "Auto-end listing when stock reaches 0" is on.
* An auction with bids is left running, and the activity log says so. Ending it from here would cancel every bid, and eBay does not allow it at all in an auction's last 12 hours. If the item has gone, end the auction in Seller Hub.

A product you listed at auction from WooCommerce goes back on sale on your website once eBay reports the auction ended unsold, which can take up to an hour. A product imported from an eBay auction does not, because its price is eBay's opening bid rather than a price you set.

= Can I sell at a different price on eBay? =

Yes. Give a product (or each variation) its own eBay price on its eBay tab, or set a rule for all of them in Settings, Push to eBay Settings, eBay Price: a percentage, a fixed amount or both, rounded up to .99 or a whole number if you like. Your website keeps its own price. With "Overwrite Price" on, an import puts eBay's price changes into the eBay price field, or under the rule works the website price back from eBay's, so a marked-up eBay price never becomes your website price.

= Can my products show eBay's condition? =

Yes. Turn on "Show eBay's condition on products" in Settings, Import Settings. Each product imported from eBay gets a "Condition" attribute (eBay's condition, or for a trading card or coin its grade or card condition, such as "Graded - PSA 9") and, when the listing has one, "Condition Notes" (the seller's note), visible on the product page and kept up to date at each sync. They are never sent back to eBay: to send your own condition to eBay, give it a different name. Press Fetch Inventory to fill products imported before you turned it on; a card's grade or a note that eBay's listing pages leave out is filled in the next time that listing is read on its own (Sync Specific Items does it at once). Turned off, they stay as they are and stop updating.

= What types of products are supported? =

TCGiant Sync is optimized for trading card game (TCG) collectibles and coins. It includes full eBay ConditionDescriptor support for graded items (PSA, BGS, SGC, CGC, and 17 other graders) and ungraded items (Near Mint, Excellent, etc. for cards; Uncirculated, Fine to Very Fine, etc. for coins). It works with any eBay listing type.

== Screenshots ==

1. Dashboard overview showing sync status and statistics.
2. eBay connection settings with one-click OAuth.
3. Category filter selector for targeted imports.
4. Live activity log with real-time updates.
5. Push to eBay export settings with Business Policy selector.
6. "eBay Listing" tab showing the unified step-by-step push flow with readiness checklist.
7. Category auto-suggestion pills from product title.

== Changelog ==

= 3.53.0 - 2026-12-08 =
* NEW: Unlinking a product from an eBay listing that is still live now warns you first: the listing stays for sale on eBay (End Listing stops it). While it is live, that product is not pushed as a new listing: the push asks eBay first (one of your daily eBay calls) and is refused until the listing has ended or is linked again, or, if eBay can't be asked, until it can. If eBay has relisted it (Relist in Seller Hub, say), the push is refused too and names the new listing: link the product to that one, or end it. The product's eBay Listing tab names the listing (the relist, once a push has found one) and fills in its number to link it back; Verify says so too.
* NOTE: Products unlinked before 3.53.0 are not covered: they don't know which listing they were unlinked from.
* NEW: Each sold item's bin now shows under it on WooCommerce's order screen, as it was when it sold (older orders show the bin now, marked "(now)"), and on the Listings screen's Sold view; only you see it. "Bin Location Field" (Settings, Import Settings, beside "eBay SKU Maps To") says which product field holds your bins: TCGiant's BIN field unless you choose another. If your bins are in another plugin's field, choose it here.
* FIX: The order screen no longer shows TCGiant Sync's own bookkeeping under each item, and an eBay order's item number reads "eBay item number".

= 3.52.0 - 2026-12-08 =
* CHANGE: Tracking numbers now go back to eBay through eBay's Fulfillment API, not the old Trading call (CompleteSale), which eBay is retiring with the rest of its Trading API on 30 June 2027. When you mark an eBay order Completed with a tracking number, eBay gets it as before and the buyer sees it: for every item in the order when eBay has no shipment for it yet.
* NOTE: Where eBay's new API can be used for the order, a tracking number eBay already holds for it is never replaced. If eBay still shows some items of the order unshipped, your tracking number goes to eBay as another package for those items, beside eBay's. If eBay already shows every item shipped with a tracking number (a label you bought on eBay, say), yours isn't sent, and the order note says so: to add a second parcel, or to correct eBay's number, use Seller Hub. If eBay shows every item shipped with no tracking number (marked as shipped in Seller Hub, say), your tracking number goes the old way, as before, until eBay retires it. If eBay's tracking numbers for such an order can't be read, nothing is sent, and the log says to add the tracking in Seller Hub. If eBay already has your tracking number for the order (you completed the order twice, say), nothing is sent again, and the order note says so.
* NOTE: eBay takes tracking numbers in letters and digits only, so spaces, hyphens and other marks are left out of what is sent ("RM 1234 5678 GB" goes as "RM12345678GB"). The carrier goes by eBay's own name for it ("Royal Mail" as RoyalMail); a carrier eBay does not list goes as "Other", and the order note shows what you stored beside it.
* NOTE: Nothing to set, no reconnect, and it does not count as one of your site's daily eBay calls. If eBay's new API can't be used for the order - eBay refuses it for your connection's permissions, cannot find the order there, or will not take a Global Shipping Program order this way - the tracking goes the old way, exactly as before 3.52.0, and the log says so once a day; the old way can't look for a tracking number eBay holds first, so, as before 3.52.0, yours takes its place. If eBay may have taken the tracking already (it stopped answering, say), the order is read from eBay again rather than the tracking being sent the old way as well. If the order can't be read from eBay at all (eBay not answering, say), nothing is sent, and the log says so: later, set the order to Processing and then to Completed again, or add the tracking in Seller Hub.

= 3.51.0 - 2026-12-04 =
* CHANGE: eBay retires its Trading API, which TCGiant Sync uses for most of its work, on 30 June 2027. Two of its calls go now, needing nothing new from your eBay connection: whether your eBay Out-of-Stock control is on is now asked of eBay's Account API, and the text sent for a product with no UPC, EAN or ISBN ("Does not apply", in the listing site's language) comes from eBay's own published list, with no call at all.
* NOTE: The Out-of-Stock question is still asked at most once a day, and only when a renewal needs it. It no longer counts as one of your site's daily eBay calls, so it is asked even when the day's calls are spent. If eBay refuses it for your connection's permissions, the old Trading call is asked instead, as before, and the log says so once a day. When eBay says the control is off, the log now says so too.
* NOTE: While eBay's old call still answers, an "off" from the new one where eBay last said "on" is checked with the old call first. If the two disagree, "on" is kept (the safe side: those renewals are read in full) and the log says so once a day. If the check cannot be made that day, those renewals are read in full and it is checked again the next day.
* NOTE: Nothing to set, and no need to reconnect eBay.

= 3.50.0 - 2026-12-04 =
* NEW: "Show eBay's condition on products" (Settings, Import Settings; No unless you choose Yes). Each product imported from eBay gets two attributes, shown on its page: "Condition", eBay's condition for the listing ("Used", "New with box"; for a trading card or coin the condition TCGiant Sync knows it by, such as "Near Mint or Better" or "Graded - PSA 9"), and "Condition Notes", the seller's note about it, when the listing has one. They are kept up to date at each sync that reads the whole listing, and a note taken off on eBay comes off the product the next time that listing is read on its own (as Sync Specific Items does); Fetch Inventory adds and updates them but never takes one off, and a card's grade or a note its pages leave out is filled in or updated the next time that listing is read on its own. Whatever "Overwrite Attributes" says, only these two are written; every other attribute follows its rules as before.
* They are never sent back to eBay: a push, Update eBay Listing, Verify, a relist and a listing template send exactly what they did without them, and Re-send to eBay sees no change. A listing that has its own item specific called "Condition" or "Condition Notes" keeps it, as before, and an attribute you made yourself under these names is left alone (eBay's beside it is taken off) - unless it replaced one this setting wrote; to keep your own, give it a different name. The product's sync log says so once.
* Products imported earlier get them at their next change on eBay, or all at once with Fetch Inventory. Turned off, they stay on your products as they are and stop updating. "Condition" can be chosen under Filterable item specifics, to use in your shop's filters.

= 3.49.2 - 2026-12-02 =
* FIX: "Host listing images on eBay?" works again. eBay retired the old way of putting a photo on eBay (the Trading call UploadSiteHostedPictures; its date: 30 September 2026; by late October it answered only with an error, 404), and every upload failed: a push sent the photos from your website instead, a listing whose other photos were on eBay went without its new photos, a new listing whose main photo needed uploading was not sent, and a relist with changed photos was refused, Auto-Relist trying again at every run. Photos now go through eBay's Media API, which replaced it, and the listing gets eBay's address for each photo as before.
* NOTE: Nothing that failed since October is tried again by itself. Push again any new listing that was not sent because its main photo could not be put on eBay, and use Update eBay Listing on any listing that kept its old photos for the same reason.
* NOTE: A photo put on eBay is reused for up to 20 days, as before, but no later than a day before eBay would remove it if no listing used it, which eBay now says; if that is less than a day away, it is reused for an hour. Its picture number is kept as before, so the next sync does not download it back as a new photo; if eBay ever gives an address the number cannot be read from, the push says so in the log, naming it.
* NOTE: Each photo put on eBay counts as one of your site's daily eBay calls, as before, and when the day's calls are spent, photos wait. If eBay refuses an upload because your eBay connection lacks the permission, the log says so in eBay's words: reconnect eBay on the Settings screen.

= 3.49.1 - 2026-11-30 =
* FIX: An order whose buyer closed their eBay account stays erased. When feedback for an order was still waiting to go and the buyer's personal data was removed meanwhile (3.48.0), the note TCGiant Sync added when the feedback went named the buyer's eBay username again. The feedback note now names the eBay order, never the buyer - "TCGiant Sync left positive feedback on eBay for the buyer of eBay order ..." - and so does its log line. No note or log line of the feedback or refund parts names a buyer, an email or an address.
* FIX: An order whose personal data has been removed - by eBay's account deletion, by WooCommerce's Tools > Erase Personal Data, or by its retention settings - now gets no feedback: it is not queued, feedback already waiting for it is let go with one log line naming the order, and nothing is sent to eBay or written on it for feedback. A refund made on eBay for such an order is still recorded on it, as on any order, so your books stay right: the refund and its note name the amounts and the order, never the buyer. Every other order gets its feedback and its refunds as before.

= 3.49.0 - 2026-11-30 =
* NEW: "Every 5 Minutes" (Settings, Auto-Sync Interval), for paid plans. The scheduled sync, which brings eBay's sales, ended listings and changes into WooCommerce, runs every 5 minutes, so a card sold on eBay comes off your website within about 5 minutes instead of 15. On the free plan it is shown but not offered, and a site that has it saved runs every 15 minutes.
* NOTE: Order import follows it: with "Import eBay orders into WooCommerce?" on, eBay orders are imported every 5 minutes too, and every 15 at any other interval, as before. When the interval changes, order import keeps its next run; the sync starts again at once, as at any change of the interval (from Every 15 Minutes to Every 5 it keeps its next run too).
* NOTE: WordPress runs its schedule only when someone visits your site, so a quiet site needs a real server cron, every 5 minutes, for this to happen: your host's cron calling wp-cron.php, or WP-CLI's "wp cron event run --due-now". It uses about 580 eBay calls a day, where Every 15 Minutes uses about 190 (with order import on; about half of each with it off), and up to 3 more for each eBay sale. Orders awaiting payment for over a day can double that, and each further 100 eBay orders a day adds about 290 (about 100 at Every 15 Minutes).
* NOTE: Every call still meets the day's limits, as before: your site's own allowance, the 80% ceiling for every shop together, and eBay's own. When every shop's calls together come near that ceiling (75% of the day's limit), it runs every 15 minutes by itself, order import with it, says so once in the log, and goes back to every 5 once they are clear or the UTC day ends. An order import or order sync that takes longer than 5 minutes is not met by the next one; a run already at work when Every 5 Minutes is chosen is the exception. One that shows no sign of work for 10 minutes is taken over, and stops; one stopped part way (a time limit, an error) lets the next run on time. The sync's own checks already keep its runs apart. Every other interval works as before.
* NOTE: Set Auto-Sync to 15 minutes before installing an older version, which knows no 5-minute schedule. Deactivating TCGiant Sync stores Every 5 Minutes as Every 15 Minutes, so an older version installed meanwhile still syncs, and 5 comes back when 3.49 or later is active again on a paid plan. Uploading an older version over this one without deactivating it skips that: with the sync running every 5 minutes, the older version goes on every 5 minutes without the paid-plan check, the slowing or the guard on order runs; with it running every 15 minutes (slowed, or on the free plan), it schedules no sync at all. Updating back to 3.49 or later puts either right.

= 3.48.0 - 2026-11-30 =
* FIX: When an eBay buyer closes their eBay account, eBay sends every shop a notice, and a shop must then remove that buyer's personal data. TCGiant Sync looked the buyer up by the wrong name, so it very probably never found one: it now finds the orders imported from that buyer by their eBay username. It also passed over any notice that came within 30 seconds of the one before, and eBay sends them in bunches: every notice is now checked.
* FIX: What it removes is now everything personal on those orders, by WooCommerce's own eraser (the one behind Tools > Erase Personal Data): the billing and shipping names, companies, addresses, states, countries, phones and email, the IP address, the link to a customer account, the buyer's eBay name and the customer's note. The items, totals, taxes, status and eBay order ID stay, for your books, with a note saying why the rest went; as the state and country go, reports by region no longer count those orders. The log says which orders it is removing the data from before it starts and how many it did after - never the buyer - whatever your Log Detail, and so does WooCommerce's own log (WooCommerce > Status > Logs). A removal cut off part-way, by a host's time limit say, is finished a few minutes later.
* NOTE: WooCommerce's own data removal also deletes the order's notes: every note on those orders goes, your own included (tracking, refunds, anything you wrote), and WooCommerce's "Personal data removed." and TCGiant Sync's own note take their place.
* NOTE: A shop with no orders imported from eBay looks nothing up: it checks for them at most once an hour. A notice for a buyer you never sold to costs one quick lookup. eBay's "Send Test Notification" (in eBay's developer portal) removes nothing: the log says "eBay's test deletion notice reached this shop". The warning that this shop has no key for the notices (reconnect eBay to get one) is now written at most once an hour.

= 3.47.0 - 2026-11-30 =
* NEW: TCGiant Sync's own pages say when a newer version is out - "TCGiant Sync 3.48.0 is out. You're on 3.47.0." - with Update now (WordPress's own update, for those who can update plugins) and What's new (the release notes). It shows only once WordPress already knows of the newer version, the same news the Plugins page has, and each person can hide it until the next version.
* NEW: Turn on automatic updates, in that notice and in Settings (a Plugin updates card under the eBay connection and licence): off unless you turn it on. When on, WordPress installs each new TCGiant Sync release by itself as it comes out, as it does for any plugin you turn automatic updates on for. It is WordPress's own setting, the one the Plugins page's "Enable auto-updates" link sets, so you can turn it off there or in Settings.
* NEW: The dashboard's System Health shows the plugin's version: "3.47.0, no newer version known", or "3.47.0, 3.48.0 available". WordPress checks about twice a day, and a check can fail, so it never says "up to date".
* CHANGE: Only a published release is ever offered as an update. Before, when GitHub could not be asked for the latest release, the newest tag or the main branch itself could be offered; now nothing is offered until the next check that works.
* NOTE: All of it reads what WordPress already knows, so nothing is sent anywhere: no request to GitHub or eBay is added, except What's new, which fetches the release notes from GitHub when you click it, as the Plugins page's View details does; the update checks themselves are as before. A release that needs a newer PHP or WordPress than your site has is said, without Update now. On a multisite network only a super admin is told, and automatic updates are set in Network Admin, Plugins, as WordPress does.

= 3.46.0 - 2026-11-25 =
* NEW: "When you end a listing on eBay, set its website stock to 0?" (Settings, with "Remove products when their eBay listing sells out?"), No unless you choose Yes. With Yes, a listing you end yourself on eBay - in Seller Hub, or with another tool - while your website still has stock has its website stock set to 0 when the sync brings the end in, so it stops selling on your website too. eBay's own reason for the end decides: never an eBay sale (even one that ended a listing with units left), never a listing TCGiant Sync ends itself (at 0, or with End Listing here), and only listings you end after choosing Yes - nothing that ended before is changed. Once a listing, and never stock added back after you end it: raise the stock after the end and it is not set to 0 (when the sync brings the end in it still lowers the stock to what eBay had left unsold, as before); raise it after the sync set it to 0 and it stays. For a variable product, a raise of any one of its stocks on the listing keeps all of them from being set to 0. Nothing is sent to eBay. A variable product's variations on the listing go to 0 too, and its shared stock, with every variation that sells from it; a variation that keeps its own stock and is not on the listing, or that you disabled, keeps it. With "Keep back from eBay" or "Show at most on eBay", the stock kept back goes to 0 as well. If you end a listing to list it again (Sell Similar, or a new format), its website stock may go to 0 until the sync imports the new listing: matched to the product by SKU, the product then takes the new listing's stock.
* NOTE: It acts when the sync first brings the end in - the delta sync, the full sync, order sync's sale check, the hourly ended-listing check, an import, a stock push (a website sale's, say), or Stock Review's Settle. eBay says why a listing ended only when it is asked about that listing, so while the setting is Yes the delta sync and the full sync read an ended listing with unsold units once from eBay, to see whether you ended it: one eBay call for each listing that ends with units unsold while your website has stock - your own ends, eBay's and relists alike - within the usual daily limits; none for a listing that sold out, one TCGiant Sync ended, a fixed-length listing the full sync sees ran its time, or one with no stock left here. A shop that ends listings and lists them again with Sell Similar every day pays that read for each one, each time, and each product sits at 0 until its new listing is imported. If eBay cannot be asked (the day's calls used up, say), that listing's stock is left as before, and the log says so. A Relist, Push to eBay or Auto-Relist that reaches the ended listing first leaves the stock as before too, and so does any raise of the stock after the end - WooCommerce's own restock of a cancelled, failed or refunded order included. The log names each product set to 0, with what it held before the sync brought the end in, and WooCommerce sends its own out-of-stock email for each, as for any stock that reaches 0. A listing eBay says you relisted is left: its stock follows the relist. A known limit: a stray copy that a push your host stopped part-way left on eBay, ended by you before the sync linked it, is linked to its product when the sync finds it, and can set that product to 0 too.

= 3.45.0 - 2026-11-23 =
* NEW: "Keep back from eBay" and "Show at most on eBay" (Settings, with the stock settings), for stock you also sell elsewhere. eBay is sent your stock less the first, no more than the second, never below 0: with 10 in stock, keeping back 2 shows 8 on eBay; showing at most 5 shows 5. Both are empty unless you fill them in, and empty or 0 is none, so nothing changes until you do. A product's eBay tab can set its own: empty takes the shop's, 0 is none for that product. Each variation keeping its own stock is sent what they leave of its stock; a stock the variations share is buffered once, and each variation is sent that. The bulk edit of eBay fields can set them on many products at once.
* NOTE: They apply to every quantity TCGiant Sync sends eBay of a stock WooCommerce manages: a stock change, a website sale, Send stock to eBay, a new listing, an Update and a relist. Never an auction, which is one item, nor a stock WooCommerce does not manage, nor "Quantity When Stock Is Not Tracked". If they leave 0 for eBay while you still hold stock, the listing is treated as out of stock, as "Auto-end listing when stock reaches 0" says; a new listing, an Update or a relist is not made. A variation they leave at 0 that eBay then removes (Out-of-Stock control off, before it ever sold) keeps its stock here and stays on your website: the log says so once, and Update eBay Listing adds it back once they leave it some.
* NOTE: After each eBay sale under "Show at most on eBay", eBay is topped up again (one push when the import or the sale check takes the sale, as a stock edit's: it waits while the day's eBay calls are near their limit, or while a stock edit's push of the product is on its way) - but with a cap of 1 and Out-of-Stock control off, eBay ends the listing at the sale.
* NOTE: Changing either in Settings sends nothing by itself: each listing takes the new figure at its next stock change, or at once with Send stock to eBay (Bulk actions). Saving a product's own on its eBay tab sends that product's stock, as a stock change would; the bulk edit sends nothing.
* CHANGE: Once eBay has been sent less than your stock, eBay's quantity is no longer read as your stock: the import, the sale check and an ended listing's settle take only eBay's own sales off it, so a sync never brings your stock down to what eBay shows. A quantity changed on eBay (raised or lowered in Seller Hub) is not brought in while it lasts: your stock decides, and its next push sends what the settings leave of it. A listing that sells out on eBay while stock is kept back here is not moved to the trash. The weekly stock check only reports, comparing eBay with what is sent.
* NOTE: A cancelled eBay sale is not put back on your stock while "Keep back from eBay" or "Show at most on eBay" keeps eBay below it: the log says so, and you add the unit back by hand if you have it. A listing linked again - after Unlink, by SKU, or a Sell Similar copy the import matches by SKU - starts afresh: its first import takes eBay's figure as your stock, as any link does, so check the stock after one.

= 3.44.0 - 2026-11-20 =
* CHANGE: A variation you enable again in WooCommerce has its stock sent to eBay, as a stock change of it would send it: one sharing its variable product's stock gets the shared stock again (until now it stayed at 0 on eBay until the next stock edit), and one keeping its own stock gets its own. A variation you disable is sent 0 on eBay the same way, unless it is the listing's only variation with stock and still has stock of its own here (or, sharing its product's stock, the shared stock). However you enable or disable it - the variation's Enabled box, the variations' bulk action "Toggle "Enabled"", or WooCommerce's REST API - the usual rules of a stock change apply, and the log says what each queued.
* NOTE: A variation set to 0 on eBay before it had ever sold is removed by eBay when Out-of-Stock control is off. Enabled again, it is sent its stock if TCGiant Sync last heard that Out-of-Stock control is on; otherwise nothing is sent until the next import of the listing tells: still listed, its stock is sent then; gone, the product's edit screen says so, and Update eBay Listing adds it back.
* CHANGE: A variation you disabled that keeps its own stock is no longer sent that stock on eBay. Disabling it, its next stock change, or Send stock to eBay reads eBay and, while eBay still shows it with stock, sends it 0, once; after that it is left out. As for one sharing its product's stock (3.43.0), it is never set to 0 while it is the listing's only variation with stock and still has stock of its own here: it is then kept no higher than that stock, never raised, and the log says what to do. When its own stock runs out, it goes to 0 as any variation does, by the same rules.
* FIX: The import no longer turns a disabled variation keeping its own stock back on, and no longer sets its stock to eBay's 0: only eBay's own sales of it come off, so the stock you keep for it here stays yours - enabled again too, until its own figure is back on eBay. One that leaves the eBay listing with stock here keeps it and stays disabled. The import still turns back on a variation an import took off your website itself, before 3.32.0 too, once eBay lists it again.
* CHANGE: Send stock to eBay (Bulk actions) now sends a disabled variation keeping its own stock too, as its stock change does; until now it was named as not on eBay.

= 3.43.0 - 2026-11-19 =
* CHANGE: Buyers of eBay orders no longer get WooCommerce's emails as well as eBay's. eBay already emails the buyer of an eBay order about the purchase, the payment, the shipping and any refund, and the address an eBay order gives is eBay's. A new setting with the order settings, "Send WooCommerce's emails to eBay buyers?", is No, on new installs and updates alike: WooCommerce's emails to the customer - Processing, Completed, On hold, Failed, Cancelled and Customer note, and the review request and fulfilment emails where those WooCommerce features are on - are not sent for orders imported from eBay. To send them, set it to Yes.
* NOTE: What you send by hand still goes: Order details (WooCommerce only ever sends it by hand), a note to the customer added on the order screen or through WooCommerce's app or REST API, and an email sent again from the order screen or the app - with WooCommerce's "Deferred emails" on or off. Where "by hand" ends: another plugin's resend button, and a deferred note sent more than an hour late, are held back; any REST client adding a note to the customer or using "send email" (a fulfilment service, Zapier) counts as by hand and reaches the eBay buyer. Emails to your shop (New order, Cancelled order, Failed order) go as WooCommerce's own email settings say, website orders are not affected, and the Refunded order email stays off for eBay orders, as since 3.37.0. It applies to every order imported from eBay, even with order import off. TCGiant Sync's log says once a day when an email was held back, naming the email and the order; WooCommerce's own log (WooCommerce, Status, Logs) notes each as not sent, its "email type is disabled" - that is this setting, not WooCommerce's email settings.
* CHANGE: A variation you disabled in WooCommerce, whose stock its variable product keeps for all its variations, is no longer sent that shared stock on eBay. While eBay still shows it with stock, the next change of the shared stock sends it 0, once, so it stops selling on eBay as it has on your website, and eBay never shows more of it than the shared stock holds; after that it is left out, and the log names it. Enabled again, the next stock edit, or Send stock to eBay, sends it the shared stock - but with eBay's Out-of-Stock control off, eBay removes a variation set to 0 before it has ever sold: enable it and Update the listing (push the product to eBay) to add it back, and the import leaves it enabled meanwhile and says so once. It is never set to 0 while it is the listing's only variation with stock - that would leave the listing nothing to sell - and is then kept no higher than the shared stock, and the log says what to do. When the shared stock runs out, every variation goes to 0, as before. With Out-of-Stock control off, a listing whose only stock left is in disabled variations ends when its last enabled variation with its own stock sells out.
* FIX: The import no longer turns such a variation back on. A disabled variation whose stock its variable product keeps stays disabled when its eBay listing is imported again, unless the import itself took it off your website when eBay dropped it, and eBay lists it again.
* CHANGE: Send stock to eBay (Bulk actions) does what a stock change of a variable product does: its shared stock is sent whenever any of its variations takes it, a disabled one included, which that push sets to 0 as above; the notice names such a variation. A disabled variation keeping its own stock is still not sent.

= 3.42.0 - 2026-11-19 =
* NEW: On Stock Review's list of stock changes that never reached eBay, a row has a "Send stock to eBay" button while its product is still on that row's eBay listing. Once the cause is fixed, it sends that product's stock, as WooCommerce has it now, to that listing - the push Send stock to eBay (Bulk actions, 3.40.0) queues, with every one of its rules: at 0 eBay is read first, up to 200 pushes a day on the free plan, nothing while "Send website stock changes to eBay?" is No. For a variable product keeping a stock its variations share, each of its variations keeping its own stock is sent too, and each push counts. A notice at the list says what was queued.
* NEW: A row whose product has moved to another eBay listing, is no longer on eBay or on your website, whose stock its variable product now keeps, whose variations now keep their own stock, or whose stock cannot be sent to that listing (a variation with no SKU, say), says so in place of the button: check that row's listing in Seller Hub.
* NEW: While the push a row's button sent waits, the row says "Sent again" with the time, waiting for eBay; while another push of the product waits (a stock change still being tried, say), it says a push is waiting, with no button. Once eBay takes it, the row leaves the list, as a row already did after any later push of the product eBay took. Once no push waits and the row is still there, the button is back, and the log says why.

= 3.41.0 - 2026-11-18 =
* NEW: Your Pro licence is now checked with TCGiant's own licence server, at tcgiant.com, in place of Lemon Squeezy, which stops on 31 March 2027. There is nothing to do: the next check sends the key and activation this site already holds, the server takes them as they are, and Pro stays on. No key to type again, nothing to activate again.
* NEW: The server's answers are signed, and the plugin checks each signature with a key built into it. Only a signed answer about this key, this site and this check can take Pro away, or, when the server cannot be reached, Lemon Squeezy saying the key has expired or is disabled. Anything else - no answer, an error page, a bad signature - changes nothing, as since 3.36.0.
* CHANGE: When Lemon Squeezy is asked, only its word that the key has expired or is disabled takes Pro away. "Not found", or any other "not valid", now changes nothing: Lemon Squeezy is closing, and may forget its keys before it stops answering. Activating a key with Lemon Squeezy still needs it to say the key is activated.
* NEW: If the server cannot be reached, its last signed answer is trusted for up to 7 days. After that, a Lemon Squeezy key is checked with Lemon Squeezy directly, as before, while Lemon Squeezy still answers. Activating and deactivating a key go to the server, and to Lemon Squeezy only when the server cannot be reached.
* NEW: The licence card on Settings says who gave the last answer, TCGiant's licence server or Lemon Squeezy, and until when its signed answer holds. Re-check asks the server to ask Lemon Squeezy again at once, so a renewal shows straight away.
* NOTE: From 1 April 2027 the plugin never asks Lemon Squeezy directly; anything the server cannot answer then changes nothing. A lifetime key is never taken away by Lemon Squeezy saying it has expired, only by a refund (disabled).

= 3.40.0 - 2026-11-16 =
* NEW: "Send stock to eBay", a bulk action on Products, All Products (Bulk actions) and on TCGiant Sync, Listings (Bulk Actions). It sends each chosen product's stock, as WooCommerce has it now, to its eBay listing as a stock change of the product would - the same push, the same request to eBay - and nothing else: no price, title or other field. Use it when eBay shows a different quantity and WooCommerce's stock has not changed: after an edit in Seller Hub, while "Send website stock changes to eBay?" was No, or after a push eBay refused (Stock Review lists those). Since 3.39.0 a stock save that changes nothing no longer sends it; this does.
* NEW: It costs about one eBay call a listing, sent in the background. At 0, eBay is read first: a listing, or a variation, that eBay already shows at 0 is left alone. Otherwise it goes on as a stock change to 0: with "Auto-end listing when stock reaches 0" on, the listing is ended (an auction only if nobody has bid); with it off, eBay is set to 0, and the listing is ended if eBay will not take 0 (Out-of-Stock control off). A variation at 0 ends the listing only when it is eBay's last with stock and eBay will not take 0. A stock a product keeps for its variations is read, set four variations a call, and read again. A variable product sends each enabled variation that keeps its own stock, and the stock it keeps for its variations once.
* NEW: On the free plan, Send stock to eBay sends up to 200 pushes a day (UTC; each listing, or each variation keeping its own stock, is one); the rest are named, to send tomorrow. The Listings page shows today's count beside the action, and the notice says it after. No limit on a paid plan.
* NEW: Not sent, and named in the notice and the log (up to five of each): a product not on eBay (a disabled variation included), one whose stock WooCommerce does not manage, an auction with stock (one item: there is nothing to send), a listing that has ended (relist it), one whose push is already on its way, and one you cannot edit. With "Send website stock changes to eBay?" at No, or no eBay connection, nothing is sent and the notice says why. The notice names the products at 0, and those whose listing will be ended. A push eBay refuses is tried again, and once today's eBay calls are used up, a push above 0 waits until tomorrow, as a stock change's push does. A staging copy sends nothing.
* NOTE: Where TCGiant Sync said to change the stock or Update the listing to send a quantity eBay shows wrongly - the log line after stock saves that changed nothing - and in the bulk edit's words and Stock Review's list of pushes eBay refused, it now names Send stock to eBay.

= 3.39.0 - 2026-11-13 =
* NEW: Bulk edit of eBay fields, in WooCommerce's own Bulk Edit. On Products, All Products, select products, choose Bulk actions, Edit: an "eBay (TCGiant Sync)" group sits beside WooCommerce's own fields, with Item type, eBay category (from your category list, or an ID typed), Graded or Ungraded, Professional grader, Condition (for All Other items), Listing type, Listing duration, Shipping policy, eBay price, No UPC, EAN or ISBN, and 3.38.0's Subtitle, Condition note, Second category, Buy It Now price, Reserve price, Brand and MPN. WooCommerce's filters, search and selection pick the products, as for its own fields: a bulk edit changes the products ticked on one page of the list, and Screen Options sets how many a page shows. The Listings page links to it, "Edit eBay fields in the products list", which opens the products list filtered to products listed on eBay (from its Ended and Sold views, to those whose listing ended).
* NEW: Every field starts at "No change", and a bulk edit that leaves the group alone changes nothing of TCGiant Sync's on any product. A text or a price is Set to or Clear; a list is one of its choices or "Clear the product's own", which takes the product's own setting away, so the shop's goes (or eBay's own, for an imported listing that keeps its values); the item type's is "None (clear)". Each value is saved exactly as the product's eBay tab saves it, with the same limits and cleaning: a subtitle cut to 55 characters, a price as eBay takes one.
* NEW: A value a product cannot take is skipped for that product, and said: an auction's Buy It Now or reserve price on a variable product, or on one whose format is not Auction after the edit; Auction on a variable product, or where the product's listing duration after the edit is not an auction's (set Listing duration with it); a duration its format does not take; a grader of another item type, or on an item not set to Graded; Graded or Ungraded on an All Other item, and the condition list on anything else; an eBay price on a variable product, whose variations have their own; a second category that is the product's own eBay category. The fields apply in their order, so setting Listing type to Auction in the same edit lets an auction's prices and duration go with it. An item type changed to Trading Cards or Coins clears the other type's grader, grade and ungraded condition, as the eBay tab does, and a category set to the one a product already has leaves it, and its name, as they are. A price that is not one, or an ID that is not an eBay category, changes nothing anywhere. A notice after the edit says how many products changed, field by field, and which were skipped and why, with their IDs, and the log has one line for each bulk edit.
* NOTE: The group sends nothing to eBay: a product linked to an eBay listing takes the change at its next push or Update. WooCommerce's own Stock field sends a stock it changes, as any stock change does; at No change it sends nothing, unless the product's last stock change or website sale never reached eBay: then its stock is sent (see the FIX below). eBay charges for a subtitle, a second category (a second insertion fee, and the listing's upgrade fees again) and a reserve price on each listing that has one: a subtitle or second category when a fixed-price listing is updated with it, or a listing is relisted or listed new with it; a reserve price when an auction is listed or relisted, never at an Update. Filling one in on many products charges it for each, and on some eBay sites a Good 'Til Cancelled listing pays for its subtitle again at each monthly renewal; the group says so. The listing template and "Send my shop defaults to eBay on Update" keep their own bulk actions on the products list. A grade, a cert number, a coin's year, a UPC, EAN or ISBN number and typed item specifics belong to each item, and stay on its eBay tab.
* FIX: A bulk edit, or any other stock write that leaves a product's stock as it was, no longer sends the stock to eBay again. WooCommerce's own Bulk Edit writes every selected product's stock again, even with Stock at No change, and TCGiant Sync sent it to each linked listing that tracks stock: one eBay call a product, so a bulk edit of 300 products cost 300 calls, and a product at 0 had its listing ended where eBay still showed stock. A stock that changes - on the product screen, in a quick or bulk edit, through REST or a CSV import, by a website sale - goes to eBay as before, as does one whose last push never reached eBay (a website sale not yet on eBay, or a product Stock Review lists). On a shop where another plugin filters the stock, as a stock-location plugin does, every stock write goes to eBay as before. If eBay shows a different quantity while WooCommerce's has not changed, a write that changes nothing no longer sends it: change the stock, or Update the listing (or Bulk actions, Push to eBay); for a website sale, the order screen's "Push to eBay". The weekly stock check logs listings whose quantity differs, and changes nothing. The log has one line a request counting the stock saves left as they were.

= 3.38.0 - 2026-11-12 =
* NEW: More listing options on a product's eBay tab: a Subtitle (up to 55 characters), a Condition note (up to 1,000 characters on the item's wear or flaws), a Second category (chosen as the main one is, from eBay's categories), Brand and MPN, and for an auction a Buy It Now price and a Reserve price. Every one is empty until you fill it in, and an empty field sends nothing, so your listings go to eBay exactly as before until you do. A listing imported from eBay keeps its own subtitle, condition note and the rest.
* NEW: A filled field goes with a new listing, Verify, an Update and a relist (Bulk Relist and Auto-Relist too). A live auction's Update sends none of them, as it never changes the opening bid: eBay refuses most changes to an auction once it has a bid or is within 12 hours of its end. It keeps the Brand and MPN the auction was listed with: they go again exactly as listed, so eBay sees no change, and a value changed since goes with a new listing. Brand and MPN go as item specifics, by the names the eBay category gives them (eBay Motors' "Manufacturer Part Number" too), in place of an attribute of the same name. An Update sends them only with the product's other item specifics, as eBay replaces all of a listing's item specifics with those sent and the two alone would take off any others it has; a relist keeps the item specifics the listing had. A variable product whose variations differ by Brand or MPN sends it in each variation, not at item level too. The condition note is not sent with a New condition or a card's condition descriptors, which eBay ignores it for.
* NEW: eBay's auction price rules are kept. A new listing, or its Verify, is refused before eBay with a Buy It Now price not above the opening bid and the reserve price, or a reserve price not above the opening bid. A relist leaves out a reserve price above the ended listing's, or one that listing did not have, and a Buy It Now price not above the reserve it carries or less than its site's share above the opening bid (30% on eBay US, eBay Motors and eBay Australia, 40% elsewhere), and says so in the log: the relist still goes, Auto-Relist's included, with the ended listing's own Buy It Now if it had one.
* NEW: If eBay refuses a relist - Bulk Relist, Auto-Relist or a push's - while it carries any of these fields, it goes once more at once without them, as before 3.38.0, and the log names the fields and eBay's words. Later relists leave them out until you change one, so a value eBay will not take on a relist never keeps a listing down; when the relist without them was refused too, so the refusal may not have been about them, for a week only. A product unlinked from its listing, or copied with WooCommerce's Duplicate, starts afresh.
* NEW: Emptying a field takes it off the listing at its next Update or relist, but only a value TCGiant Sync sent; a value eBay had of its own stays, and so does one eBay said it removed. A Buy It Now or reserve price stays on a listing that has it until it ends, a live auction's Update takes nothing off, and a listing relisted on eBay itself keeps what it carried. If eBay will not take a subtitle or second category off a listing, the log says so, and the next Update sends your other changes without trying again; for a subtitle, it says how to take it off once a pending Best Offer is answered.
* NEW: WooCommerce Brands as eBay's Brand (Settings, Push to eBay; off unless you turn it on). Each product's brand from WooCommerce Brands goes to eBay as the item specific Brand, where its Brand field is empty and its item specifics have no Brand already: the Brand field, and an attribute or item specific named Brand, always win. One brand goes by its name, a brand with one under it by the one below; a product with several brands that are not one line sends none, and the log says so. It follows the Brand field's rules: a new listing, Verify and an Update with the product's other item specifics send it; a relist does not, and a live auction's Update keeps the Brand the auction was listed with. Turning it on changes the item specifics of every product with a brand at its next push or Update. eBay charges no fee for Brand. Without WooCommerce Brands on the site (part of WooCommerce from 9.6), it does nothing.
* NOTE: eBay charges for a subtitle, a second category (a second insertion fee, and the listing's upgrade fees again) and a reserve price, at amounts set by your eBay site, and does not refund them when you remove one. On some eBay sites (eBay US and eBay Germany among them) a Good 'Til Cancelled listing pays for its subtitle again at each monthly renewal. The eBay tab says so under each, and Verify shows eBay's own fees for a new listing before you push (not for an Update), and eBay's warning when it would drop the subtitle, condition note or second category in that category.

= 3.37.0 - 2026-11-11 =
* NEW: Leave positive feedback for eBay buyers, with the order settings: Off (the default), When eBay says the order is paid, or When the order is marked Completed here. Each imported eBay order that reaches the moment you choose gets positive feedback on eBay for its buyer, once for each item of the order, with your comment (Feedback comment, up to 80 characters; "Great buyer, thank you!" when left empty). It goes in the background, one eBay call for each item and one to read the order from eBay first, and the order gets a note. Nothing is sent for an order eBay says is unpaid, cancelled or refunded, for one that is cancelled, refunded or failed here, or past eBay's 60 days for feedback. A staging or development copy sends none and queues none, so a copy later made the live shop sends nothing for the orders completed on it. Only orders paid, or marked Completed, after you choose it get feedback: nothing goes for older ones. Feedback cannot be taken back once it is left.
* NEW: Feedback you already left by hand in Seller Hub is left as it is: eBay's "already left" answer counts as done. If eBay refuses feedback for any other reason, the log says why, and it is tried again on two later runs at most, then left with one more line. Feedback waits while eBay calls are short - when this site has used half of its own for the day, when all shops together have less than a quarter left, or when today's figure is not known - and never goes before a stock update. After Emergency Stop, feedback waits until you let it go again: save the order settings, or press Resume Import or Fetch Inventory. The Import from eBay page and Settings say so while it waits.
* NEW: Record eBay refunds on WooCommerce orders, with the order settings, on by default. Every six hours the plugin asks eBay which orders changed, and records each refund you made on eBay on the WooCommerce order imported from it: eBay's amount, never more than is left to refund, once each, with an order note. A full refund sets the order to Refunded. Nothing is sent to eBay or the buyer - WooCommerce's "Refunded order" email is not sent for an eBay order - no stock changes, and no order is ever created. A refund eBay has not completed yet is recorded once it has. The first check reads the last two days, so turning it on records no old refunds, and a check never reads more than 29 days back. It costs one eBay call each time for most shops, waits while eBay calls are short, and if eBay refuses it, tries again less and less often - every 6 hours at most - saying so once.

= 3.36.0 - 2026-11-11 =
* FIX: A Pro licence no longer drops to the free tier because Lemon Squeezy, which sells and checks the licences, gave an unclear answer, nor because a check of a previous key finished just after a new key was activated, or a check finished just after a Re-check had found the licence valid. Until now any reply but "valid" - a busy signal, a server error, an error page, an empty reply - marked the licence expired at its next check, so one bad minute at Lemon Squeezy put a paying shop on the free tier. Now only a clear answer that the key is not valid does that. Anything else changes nothing, and the check is tried again in an hour, then less often, up to every 6 hours. A shop an unclear answer put on the free tier before this version gets Pro back at its first check after updating.
* FIX: A licence's renewal date passing no longer ends Pro on its own: it makes the plugin check with Lemon Squeezy, and Pro stays on until it answers, for up to 14 days. After that the site goes to the free tier until the licence can be checked, and a notice says so, with a Re-check button. A licence with no renewal date never drops for want of an answer.
* FIX: The licence is checked in the background, about once a day, also on a site nobody opens the admin of, and no admin page waits on Lemon Squeezy any more. It used to be checked during the page, for up to 15 seconds, and on every admin request once a licence read expired. An expired licence is checked every 6 hours, so a renewal brings Pro back by itself.
* FIX: New eBay listings the free limit held back while a shop was on the free tier - during a lapse, say - are now written down, the newest 2,000, and imported when the shop moves to Pro, by activating a key or by a check that finds the licence valid again: 100 at a time, within the day's eBay calls. Before, the hourly sync never read them again, and its log counted them as "skipped (category filter)". It now says "held back by the free licence limit".
* FIX: The licence card on Settings tells "could not be checked, still Pro" apart from "expired", and from this site's activation of the key being released at Lemon Squeezy - which entering the key again fixes, not renewing. It has a Re-check button, and says when no check has finished for 3 days, which means Action Scheduler or WP-Cron is not running on the site. Fetch Inventory is no longer greyed out at the free limit: it still updates the products you have, and only new listings wait. The Import screen counts the listings held back.
* NEW: The licence card's details show the licence's renewal date, and which Lemon Squeezy store, product and variant a key belongs to, for support.

= 3.35.0 - 2026-11-11 =
* NEW: Filterable item specifics, on the Settings screen. The item specifics imported from eBay - Brand, Set, Grade and the rest - are saved on each product as attributes of its own, which WooCommerce's filters (the Product Filters block, the Filter Products by Attribute widget) cannot use. The new section lists the item specifics your products have, with how many products have each and how many different values it has. Tick the ones your customers should be able to filter by: each becomes a global attribute (Products > Attributes) - yours of the same name, or a new one - on every product that has it, with the same value, in the same place on the product page, seen or hidden as it was. Products already imported are converted in the background, and imports and syncs from then on keep it so. Nothing changes until you tick one, nothing is sent to eBay, and what a push sends does not change.
* NEW: With Brand ticked, eBay's Brand can also go into WooCommerce Brands (WooCommerce 9.6 and later), for products that have no brand yet. A brand you have set is never replaced. It has a box of its own, ticked by default.
* NEW: Item specifics that name one item - Card Name, Card Number, Certification Number, UPC, EAN, ISBN, MPN and the like - are not offered, nor any with more than 2,000 different values; one with over 200 is offered with a warning. Item specifics used for variations are left as they are. On a product whose value WordPress would store differently as a filter value (with "&", "<" or ">", or extra spaces), or that holds more than one value separated by "|", that item specific stays as it is, and the log says which products.
* NEW: Taking a tick off turns that item specific back into each product's own attribute, wherever TCGiant Sync converted it; a global attribute you set yourself is never touched. The global attribute and its values stay in Products > Attributes, for you to delete if you want - take the tick off first: deleting a global attribute that is still ticked takes that item specific off every product that has it, and a push then no longer sends it.

= 3.34.0 - 2026-11-11 =
* NEW: Re-send to eBay, on the Listing Templates screen. Until now a listing already on eBay kept its old description after you picked or changed a template, until its next push, which sends the title, price, item specifics and photos again too. Re-send to eBay counts the listings whose description would change, by template, and sends them the new description and nothing else: one eBay call a listing. Press Test on 5 first: it sends five and shows each with its link on eBay and what eBay said. Once all five come back OK, Re-send all sends the rest in the background, a batch at a time, and the box shows how far it has got. Saving the template again locks Re-send all until you test again. Listings whose template you took away go back to the plain description the same way.
* NEW: The box counts what is left out, and why: listings ended on eBay, variation listings and auctions (they get the template at their next push), on another eBay site or on eBay Motors, whose site is not known yet, claimed by two products, refused by eBay today, sent a description in the last 24 hours, over eBay's 500,000 characters, already holding a design of their own, coming out differently each time, whose description cannot be made, whose category's item specifics this site does not have just now, that a push would refuse, and those held for a push: never pushed from this site, a title that is not the one the listing has on eBay, or a product saved since its listing was last sent. It says how many are held only because they were saved since, which a push or a bulk push puts right, sending the template too. Products not on eBay are listed at the end. Listings at quantity 0 that eBay keeps alive are sent last. Counting asks eBay nothing; Count again does it now. Once a template is published, one has been sent, or you have pressed Count again, it also happens by itself after any template change. Before any of these, nothing is counted or logged.
* NEW: Re-sends count against your daily bulk-push limit (Template settings), one a listing, and go at most a twelfth of it in any two hours. They wait while eBay calls are short - when this site has used half of its own for the day, when all shops together have less than a quarter left, or when today's figure is not known - and carry on the next day. Stop ends a Re-send all, and so does Emergency Stop. If eBay refuses a listing's new description, it keeps its old one and is tried again on up to 3 later days, then marked as needing attention until a push of it goes through. eBay's warnings on a description it took are in the log and beside Test on 5's OK.
* FIX: What a listing was last sent with a template now records a hash of the product's own facts that reach eBay outside the description - its title, item specifics, condition, photos and price - which Re-send to eBay compares, so a product changed since its last push is held for a push. What 3.27.8 to 3.33.0 recorded came out different every time, and nothing used it. For those listings, and for listings last sent the plain description, the product counts as unchanged only when it has not been saved since its last push - a sale or a sync saves it too - so at first most are held for a push. A listing only ever imported, never pushed from this site, is always held: push it once, and it can be re-sent after that.
* FIX: With "Import listings from: All eBay sites", the default, a sync now records which eBay site a linked listing is on even when the import's category filter leaves it out, as it already did with "only my Primary eBay Marketplace". A listing pushed before 3.27.5 had no site recorded, and Re-send to eBay leaves such a listing out: the next full sync (weekly, or Fetch Inventory now) records it. A linked listing found this way to be another eBay site's copy is then pushed with the plain description, as the shop's other listings on other eBay sites already are; nothing else changes for the shop.

= 3.33.0 - 2026-11-09 =
* NEW: Shop Categories, a new screen under TCGiant Sync. Choose which category of your eBay shop each WooCommerce category goes in, and a push puts each product there. Until now every pushed listing went in Other in your eBay shop. A choice covers the categories inside it, unless one of them has a choice of its own, and a product in several goes in two at most, the deepest first. Match by name fills the empty rows where a category's full path, or a name found only once on each side, says which it is, and saves nothing until you press Save. A category with subcategories cannot be chosen: eBay would put the listing in Other. If eBay ever refuses a listing for its shop category and nothing else, and plainly made nothing, the listing goes once more without it, and that category is left out for an hour, or until you Save or press Refresh from eBay, and its row says so. If your eBay account has no Store, the page says so, nothing is sent, and a button clears your choices.
* NEW: A new listing, Verify, Check with eBay and an Update of a listing you pushed now say which shop category the listing goes in. So an Update moves a pushed listing to its chosen category, even if you moved it on eBay by hand. An imported listing that keeps eBay's values stays where it is. Listings already on eBay move at their next Update: to move them all, select them and choose Push to eBay. A Push that makes a new listing in place of an ended one, or relists an ended imported auction, puts it in the chosen category too. Relist on the Listings screen and Auto-Relist are unchanged: they keep the category the listing has. If eBay accepts a listing but warns about its shop category, the log, Verify and Check with eBay now say so in eBay's own words.
* FIX: Once you have a choice on Shop Categories, an import tells apart two shop categories of the same name under different parents. It looks first at your choices, then for a WooCommerce category at the same full path, and for a new product, where your eBay shop uses a name twice, it finds or makes each level under its parent, and logs each category it makes. An existing product is never moved to a category made for it. Before, both landed in one WooCommerce category. A shop with no choices imports exactly as before.
* FIX: With "Overwrite Categories & Tags" on and a choice on Shop Categories, a sync no longer changes the categories of a product whose next Update sends it a shop category: the website leads, so a product you moved on your website is not moved back. An imported listing that keeps eBay's values keeps its product's categories when the listing is already in the shop categories that product maps to. Before, a sync dropped your other website categories, and could swap a product between two categories that share a shop category. Tags are updated as before.
* FIX: A Full Sync reads your eBay shop's categories afresh when "eBay Custom Store Categories to Import" names them, and when they cannot be read, what it found is kept for a minute, not an hour. Load eBay Categories on Settings reads eBay each time you press it.

= 3.32.1 - 2026-11-05 =
* FIX: A product you reuse for a new item - new photos, a new price - now goes back on eBay with its new photos when it is relisted, by Relist on the Listings screen or by Auto-Relist. Until now a relist sent eBay no photos, so the listing went back up showing the item that sold, and the next sync brought that item's photos, still in your Media Library, back onto the product: in place of the new ones with "Overwrite Images" on, behind them with it off. A relist now sends the product's photos whenever they are not the photos its listing had, in the same order, the same way a push sends them, and the next sync knows them and downloads nothing. A photo you edited in WordPress counts as a new photo, and so does one put on eBay by upload whose file was replaced since; a file replaced in place on any other photo is not noticed. When they are the same, the relist is sent as before, with no extra eBay call. With "Host listing images on eBay?" on, a photo not yet on eBay is uploaded, as for a push.
* If eBay relists the item but its answer never reaches your site - a timeout, say, or the same request sent again - the next sync downloads none of the new listing's pictures and leaves the product's photos as they are. With "Host listing images on eBay?" on it knows them by number; otherwise it leaves them on eBay, and Image Cleanup names the product, as after a push whose pictures could not be matched.
* If one of a product's photos cannot be put on eBay beside the others, or its main photo cannot go, the product is not relisted, rather than relisted with the old photos: the log says why, and Update eBay Listing lists it with its photos as they are now. So is a product that shows copies of its own photos that a sync downloaded from eBay before 3.30.4, which a relist would have put on eBay: the log names the copies, so remove them from the product's photos, then use Update eBay Listing. Auto-Relist leaves such a product until its photos change, for a week at most; a photo that could not go only for the moment - eBay's call limit, the eBay token, eBay out of reach - is tried again at its next run. A listing with variations is sent the product's photos only; each variation's own pictures stay as they are on eBay.
* Relist on the Listings screen now ends each step after a product whose photos changed, or once the step has used its time, so a large selection takes more steps. One product with many photos to upload can still take longer than your host allows.
* Image Cleanup: the list of products that no longer show a photo of their own still attached to them now says that a product reused for a new item can be on it only because an earlier item's photo is still attached to it, and to leave it as it is if its photos are right. The list of products that may show copies of their own photos now says to deal with them before you push or relist them.
* The log's "API budget" line at the start of a full sync and of each batch of its scan now gives the calls left against the limit they are counted against: your site's own daily allowance when that is what runs out first, otherwise the share TCGiant Sync keeps to of the calls every shop shares (80% of eBay's daily limit, 40,000). A site with an allowance of 10,000 that had made 3 calls read "9997/50000", and a site with no allowance that had made 5, "39995/50000"; they now read "9997/10000" and "39995/40000".

= 3.32.0 - 2026-11-05 =
* FIX: A product whose variations use one of your global attributes (Products > Attributes) - a Color you gave a product yourself and pushed to eBay, say - no longer has its variations made again at every sync. The sync looked for each variation by WooCommerce's own name for the attribute rather than its label, never found it, and made a new one, which your website showed as "Any Color", while yours were set to private and out of stock. One it found by its SKU lost its color the same way. Each variation now keeps its value in your global attribute and is found again. At its next sync, a product this already happened to gets its own variations back with eBay's stock, and the ones the sync made are set to private and out of stock.
* FIX: The attributes a listing's variations are made of, such as Color or Size, are now kept in step with eBay whatever "Overwrite Attributes" says. At No, the default, a value eBay added - a new size, say - never reached the product, so your website could not offer that variation. Each value eBay's variations sell is now added to the product's attribute of that name, so a value you take off a product here comes back at its next sync while its eBay listing still sells it. "Overwrite Attributes" still decides the item specifics, as before.
* NEW: "Add eBay's new variation values to global attributes?" in Settings (Import Settings, Data Mapping), No unless you choose Yes. When eBay sells a variation with a value your global attribute does not have, Yes adds the value to the attribute. At No your global attributes stay as they are: the variation is kept up to date, but your website does not offer it until you add the value yourself, and the log says which. A value the attribute already has is used either way. No global attribute or value is ever renamed, changed or removed, and products new from eBay keep eBay's values in attributes of their own, as before.
* Variations are now found by label and value whatever the case or spacing, and by what eBay called them at their last sync. A variation keeps your global attribute's value when you have renamed it (Red to Crimson, say) or eBay spells it otherwise ("X Large" for X-Large), and the log says so once; it is never given eBay's text instead, which your website could not offer, and no second value is added beside yours. A value changed on eBay is followed, and two of eBay's values never share one of yours. "Rosé" and "Rose" are different values. The stock checks find variations the same way.

= 3.31.1 - 2026-11-05 =
* Your site's own daily allowance of eBay calls is now kept by TCGiant Sync itself, between renewals of its eBay token. Until now only the TCGiant connection service held a site to it, when the token was next renewed, up to two hours later, and a site near its allowance could make thousands more calls in that time, out of the allowance every TCGiant Sync shop shares. Once your site's own calls for the day (UTC) reach the allowance the service last gave it, its syncs, scans, look-ups and relists wait until 00:00 UTC, and the log says it is your site's own allowance. A sale on your website still reaches eBay, as before: its stock update goes, and so do a push you start, anything going to 0, and marking an eBay order shipped. And a sale on eBay still reaches your website: the order import and the ordinary sync's read of eBay's changes go on past the allowance, by up to 200 calls more that day (a tenth of a larger allowance), while the allowance every shop shares has room. A change on eBay that needs its listing looked up on its own waits until 00:00 UTC. Where the service gives no allowance, nothing changes.
* "eBay Prices Include Tax" now starts on Auto in a new install. A shop that used an earlier version keeps what it had. If yours is on eBay UK, Germany, France, Italy, Spain or Australia, WooCommerce calculates tax and your prices are entered without it, and the setting is still No, a notice offers Auto, once. Auto adds your WooCommerce tax rate to each eBay price, so your eBay prices rise by your VAT rate (GST in Australia) at each listing's next Push, Update or relist. Answer it with Use Auto or Keep No, or change the setting yourself; either way the notice goes for good. On eBay US and Canada nothing is added, whichever you choose. In a new install on those six eBay sites, with WooCommerce calculating tax on prices entered without it, the first import from eBay takes the tax off eBay's prices to make your website prices, so they are what you would enter: eBay's 12.00 is 10.00 here at 20% VAT. Where no price in whole pennies gives eBay's exactly, the next push or relist moves that eBay price by a penny.
* A fixed-price listing relisted by TCGiant Sync - Relist on the Listings screen, or Auto-Relist - now goes back up at the eBay price a push would send, when it is not the price eBay last had and it changed here since: its price, its own eBay price, the eBay price rule or tax. Until now a relist kept eBay's old price until the listing's next Update. When nothing changed here, the relist is sent as before, so a price you set on eBay itself is kept - one TCGiant Sync has not read yet, and one it has read but, with "Overwrite Price" off, does not copy to your website. A price under 0.99 that TCGiant Sync would send as it is keeps eBay's too. A listing with variations is the same, each variation on its own. An auction's opening bid is never changed by a relist.
* Product identifiers: TCGiant Sync no longer asks eBay's GetCategoryFeatures which identifiers a category requires. eBay has deprecated that call, and its live service now answers it with nothing TCGiant Sync can read. A category's requirement comes from its item specifics, which every push already reads, and, where they do not say, from eBay's own refusal, which TCGiant Sync remembers for the category for a week and answers with "Does not apply", as since 3.30.3. What was kept of the old answers is deleted at the update. One eBay call a week for each category is saved.

= 3.31.0 - 2026-11-05 =
* FIX: eBay orders nobody has paid for no longer arrive as Processing. "Import eBay orders" brought every eBay order in as Processing - the status a shop ships - whether or not the buyer had paid, and never looked at an order again, so one the buyer paid for later stayed as it was, and one the buyer cancelled stayed Processing too. An unpaid order now arrives as Pending payment, and an order already imported follows eBay: when the buyer pays it becomes Processing, when it is cancelled it becomes Cancelled, and when the buyer asks to cancel it is On hold until you answer on eBay. Each run asks eBay about the orders it imported that are still waiting for payment, or whose buyer asked to cancel, for up to 30 days. A paid order that is cancelled on eBay after its first day stays Processing here, as before: cancel it here too. An order whose status you changed by hand is left as you set it, with a note saying what eBay now says. WooCommerce's new-order email for an unpaid eBay order now comes when the buyer pays.
* New orders are found exactly as before: each run reads the orders made on eBay in the last 24 hours, so an order whose import fails is tried again at every run that day, and switching "Import eBay orders" back on imports what was made in the last day, as it always has. Following the open orders costs at most 2 more eBay calls a run, for up to 200 orders; a run makes at most 22.
* FIX: A sale that eBay gives a new order number when the buyer pays - an auction win, a Best Offer, Buy It Now without immediate payment - or when the buyer combines it with others into one invoice, is no longer imported a second time. Whichever read sees the new number first matches it by its items to the order TCGiant Sync imported and still follows, gives that order eBay's new order number (the one tracking is sent under), and moves it on with eBay. Orders combined into one invoice stay one order here each. Until now each became a second Processing order. If only some of a new order's items are on an order TCGiant Sync follows here, it is imported as before, and a warning in the log names the order to check it against. An order it no longer follows - paid already, imported before this update, or followed for 30 days - is not matched, as before.
* If you cancel an unpaid eBay order here and the buyer then pays on eBay, the order is left as you set it, but a note on it and a warning in the log say the buyer has paid, so it is not left unshipped unnoticed. The same goes for an order you marked Failed or Refunded, or put back to Pending payment.
* Orders imported before this update and made in the last day are brought up to date the same way while they are still Processing. One still Processing whose buyer has not paid goes to Pending payment and is followed from then on, and when the buyer pays WooCommerce sends its new-order emails for it again. One you put On hold yourself is left alone. Older ones are left as they are.
* Your stock is not changed by any of this. As before, WooCommerce takes no stock for an eBay order, whatever its status: the sync keeps your stock from eBay's own quantity, which eBay lowers when an item is bought, paid for or not. So a cancelled eBay order puts nothing back here by itself: your stock follows what eBay puts back on the listing.
* An eBay order waiting for payment is never offered for payment, or for the buyer to cancel, in their account on your website. It is paid for, and cancelled, on eBay.
* NEW: TCGiant Sync now remembers the address your shop was at when you connected eBay. A copy of your shop at any other address - a staging site with a name no rule recognises, a backup restored under another domain, a host's temporary address - sends nothing to eBay until an administrator says it is the live shop: no stock, listing, relist, picture or tracking changes. It still reads from eBay. A shop connected before this update is given the address it is at now, at its first page load after the update. If you move your shop to a new address, a notice on every admin screen says so, with a "This is my live shop" button: press it, and changes go to eBay from the new address. Until then, sales on your website are not sent to eBay, and they are not sent afterwards either: check them, as the notice that follows says. An email goes to the site's admin address too, once for each new address - from a staging copy as well, where nothing needs doing. See the Upgrade Notice.
* A staging copy at a host's temporary address (Cloudways, Flywheel, Pressable, GoDaddy, InstaWP, WordPress.com, Pantheon, Kinsta or WP Engine), or WP Staging's copy in a folder of your shop, updated before your live shop and then copied over it, does not hold your live shop back: at its first page load your live shop takes its own address back, and the log says so. A staging copy on a domain of your own, copied over your live shop the same way, needs the button, and so do a live shop that itself lives on a host's temporary address and moving your shop out of a folder. What this cannot tell apart is in the FAQ, under "Will a staging copy of my shop change my eBay listings?".
* FIX: The day's eBay call count missed calls. A call that eBay was sent again, after an error on eBay's side or a request that timed out, was counted once; one whose request was cut off while it waited for eBay was not counted; and one sent just before midnight (UTC) was counted on the next day. Each request to eBay is now counted as it is sent, on the day it is sent. Every TCGiant Sync shop shares one daily allowance of eBay calls, and each shop's own count is what holds it to its share. A token renewal just after midnight also sent the day before's whole count as the new day's.
* When your site has used its own daily allowance of eBay calls, the log now says so, and that calls resume at 00:00 UTC, instead of saying every shop together has used theirs. Calls that stop an oversell still go, as before.

= 3.30.4 - 2026-11-05 =
* FIX: Photos you pushed to eBay are no longer downloaded back as new photos. A push puts a product's photos on eBay, where each is given a number of its own, and the next sync took those for new photos and downloaded every one again: behind the photos they copy in the gallery with "Overwrite Images" off, in their place with it on. The next push uploaded the copies, and the sync after brought those back too. TCGiant Sync now keeps every number a photo of yours is on eBay under, and the sync knows the photo by it, whatever size eBay gives its address in: the photo is used where it is, and nothing is downloaded.
* With "Host listing images on eBay?" off, eBay makes copies of your photos under numbers of its own, which TCGiant Sync never sees. Each push now records the photos it sent, and the first sync after it matches eBay's copies to them by their places - only while the listing shows as many pictures as the push sent, the product still shows the same photos, and no picture is one TCGiant Sync knows as another photo. From then on they are known by number, for that product, and a photo changed on eBay later comes in. When a sync soon after a push finds only pictures TCGiant Sync does not know, no more of them than the product's photos (after a push this version recorded, than the photos it sent, and one more) - eBay's copies it could not match, or those of a push before this version, such as every push whose uploads eBay's call limit refused on 2026-11-03 - it leaves them on eBay rather than downloading them: they are never downloaded for that product, and Image Cleanup names it. Check such a listing on eBay first: if its pictures are photos you changed on eBay yourself, an images-only sync of its item brings them in. Pictures added to a listing on eBay come in as before, and so does any change made more than 30 days after the product's last push.
* FIX: A product you have pushed keeps its own photos, its main photo and its gallery's order, whatever eBay shows first. With "Overwrite Images" on, the sync made eBay's first picture the product's main photo, and a new listing that had gone up without its main photo showed a gallery photo first. Photos added to a listing on eBay still come in, at the end of the gallery. For a product whose photos came from eBay and that you have never pushed, or only Updated with its eBay photos kept, "Overwrite Images" works as before. And a product's main photo is now only ever eBay's first picture: when that one cannot be downloaded, the next no longer takes its place - unless the product has no photo of its own yet, which takes the first it gets, as before.
* FIX: A new listing no longer goes up without the product's main photo. When the main photo cannot be put on eBay beside the listing's other photos - eBay's call limit reached, its file not on this server, an upload eBay refused, a staging copy - or has no address at all, the push now stops before eBay and says why, so you can push it again later. Verify says the same. A gallery photo that cannot go is left out as before, with its warning, and an Update keeps the listing's photos, as before, also when eBay has relisted an ended listing.
* Products you have pushed that already show such copies are put right once, in the background, after the update: each copy is replaced by the photo it copies, in the same place, or dropped where the product shows that photo already, and its own photo is its main photo again where the main photo was a copy. Nothing else changes: a gallery with no copy in it is left exactly as it is, and a copy is only ever replaced by a photo of that product's own, still in the Media Library with its file. The copies' eBay numbers stay with the photos, so a listing still showing one is recognised. Nothing is deleted and nothing is sent to eBay. The activity log, and Image Cleanup, name the products whose eBay listing shows a different photo first - only a push puts that right; those that may have lost their main photo before, to check; and those that may show copies of their own photos the plugin cannot recognise, downloaded in the week after their last push. Open each of those and remove only a photo that looks the same as one of the product's own photos; keep any that is different, which is the listing's own photo, changed on eBay. Do it before you push them, or the push sends the copies to eBay. The recognised copies, now unused, are counted by Image Cleanup's check with the leftover photos, named apart in its confirm box, and removed only when you press its button.

= 3.30.3 - 2026-11-04 =
* NEW: Product identifiers. A new listing, and Verify, now send eBay each product's UPC, EAN or ISBN. Enter it on the product's eBay tab under Product Identifier (UPC, EAN, ISBN), or in each variation's "eBay UPC, EAN or ISBN" field under Variations. Where that is empty, WooCommerce's own GTIN, UPC, EAN or ISBN field is sent (WooCommerce 9.2 and later). Which one it is is told by its digits - 12 a UPC, 13 an EAN, 13 starting 978 or 979 an ISBN - or chosen on the eBay tab. A 14-digit GTIN is none of the three eBay takes: it is not sent, the product counts as having none, and the log says so once.
* NEW: "Products With No UPC, EAN or ISBN" (Settings, Push to eBay Settings). eBay refuses a new listing with no product identifier in a category that requires one ("The UPC field is missing"). TCGiant Sync now asks eBay which identifiers a category requires and, unless you choose otherwise, sends eBay's own "Does not apply" for a product that has none, in the words of your eBay site - "Nicht zutreffend" on eBay Germany, for example - so the listing goes up. Choose "Do not push it" and such a push is refused before it reaches eBay, saying what is missing. A product ticked "This product has no UPC, EAN or ISBN" on its eBay tab is sent "Does not apply" whatever the setting says.
* If eBay still refuses a new listing, or Verify, because a UPC, EAN or ISBN is missing ("The UPC field is missing"), TCGiant Sync now sends it once more with eBay's "Does not apply" for the identifier eBay named, as the setting allows, and remembers for a week that the category needs one, so the next product there goes up first time. This works even where eBay will not say in advance what a category requires. The log line gives each of eBay's errors with its severity.
* Updates and relists of listings already on eBay send no UPC, EAN or ISBN, as before. An identifier you add to a product that is already listed reaches eBay when you type it into the listing on eBay, or with a new listing.
* The identifier is sent as yours: eBay is told not to replace your title, description, item specifics or photos with those of a product in its catalogue. A UPC, EAN or ISBN you already send as an item specific (a product attribute, or one typed under Item Specifics) is sent as before, and counts as the product's.
* Where eBay cannot say in advance what a category requires, nothing is sent the first time, and eBay's own refusal decides, as above. Asking costs one eBay call a week for each category you list a product with no identifier in - one a day while eBay does not answer it, and none once eBay has refused a listing there for a missing identifier - and one a week for your eBay site's "Does not apply".

= 3.30.2 - 2026-11-04 =
* FIX: A shop that keeps listing new items in the categories it imports no longer pays one extra eBay call in every sync to look up those new listings' categories. For a day, the ordinary sync remembers what it found out about new listings - from that look-up, or from asking eBay about each - and skips the look-up while it keeps finding nothing to leave out. As soon as new listings it asks about one at a time turn out to be ones it leaves out, it looks the rest up together again. Renewals are looked up as before, so the savings of 3.30.1 stay.
* When the weekly full sync cannot start because an earlier full sync stopped part way, with no progress for 30 minutes and nothing of it waiting to run, it is now tried again every hour, as when the ordinary sync turns it away, until the scheduled sync has carried the stopped one on - on a shop syncing twice daily or daily, after its next run. A full sync that is still running counts as that week's, as before, and so does one that finishes while the weekly one waits. If the stopped one is the shop's first full sync, which nothing can carry on, or the scheduled sync has still not carried it on an hour after its next run, it is not tried again: Fetch Inventory starts a new one.
* If eBay keeps refusing the list of listings while its other calls work, the ordinary sync now stops asking for that list after two refusals in a row. When the other calls fail too in the same sync, the list is kept for when eBay is back, as before.

= 3.30.1 - 2026-11-04 =
* FIX: A shop that imports only some categories no longer spends an eBay call on each changed listing it then leaves out, when eBay renews many of its listings at once. eBay's list of changes does not say a listing's category, so the ordinary sync asked eBay about every changed listing it did not remember, only to skip most of them. It remembered a listing's categories for 8 days after a full sync read them, but eBay renews a Good 'Til Cancelled listing once a month, so a shop's monthly renewals cost a call a listing whenever the weekly full sync had not read them in the last 8 days - as on every shop until its first full sync since 3.28.4. On one shop that was over 4,600 calls in a day, for 8 imports, out of the daily allowance every TCGiant Sync shop shares. The ordinary sync now reads eBay's own list of the listings that end at the same times as those changed listings, up to 200 listings a call, for their categories. It reads on through a run of end times only while the changed listings found there save more calls than its pages cost, so each run of end times costs at most one call more than asking about each listing, and a monthly renewal costs a call per 200 listings rather than one each. It asks eBay about a listing on its own, as before, when the listing is already imported here, when it is in a category you import, or when the list did not say everything your import settings judge it by.
* Listings' categories are now remembered for 35 days rather than 8, so a listing eBay renews each month is still known at its next renewal. A listing you move into a category you import is still imported by the next weekly full sync at the latest.
* Which listings are imported is unchanged. A changed listing in a category you import whose category had to be looked up may be imported a moment later in the same sync, once eBay's list has been read. If eBay will not send that list, the ordinary sync says so in the log and asks about each listing as before for the next 6 hours. Once your shop reaches the free product limit, which holds back new listings before their category is asked, nothing more is read this way.
* When the weekly full sync cannot start - the ordinary sync part way through a batch, say - it now tries again every hour, for up to a day, instead of waiting until the next week. Fetch Inventory, or any full sync that starts, ends the retries, and so do Emergency Stop and setting automatic sync to Disabled. A full sync already running when the weekly one is due counts as that week's.
* On a host short of memory, the ordinary sync now carries on through the changed listings it can settle from what it remembers, with no eBay call, instead of stopping after each one; a listing that needs eBay still waits for a fresh request. A batch of thousands of renewals that took a request a listing now takes a handful.
* A full sync whose request was stopped part way through a page now learns that page's listings' categories when it reads the page again.

= 3.30.0 - 2026-11-03 =
* FIX: A full sync now always finishes. One whose listings were all imported as it read them - most full syncs - said "Importing" and was never properly finished: the ordinary sync was not told where to carry on from, and the inventory pruning that follows a full sync did not run. On a new shop the hourly sync started a full sync again, every time, instead of reading only what changed. A full sync is now complete as soon as its last page is read with nothing left to import, or when its last queued import has run. The ordinary sync carries on from when the full sync began, so a sale made while it ran is still read. If the full sync read all your listings cleanly, inventory pruning runs once, and the ordinary sync waits for its first run to finish, for up to two hours, and starts at the next scheduled sync after that. See the Upgrade Notice.
* A full sync held up near its end by the free product limit, or by eBay's call limit, now finishes too, once what it was waiting for has run. The hourly sync and the weekly full sync no longer start over a full sync that is only waiting for eBay's call limit, which cancelled the import eBay had put off, but they wait no longer than a day with nothing happening. A listing whose import eBay keeps refusing with an error that is not its call limit is tried three times and then counted as an error, so one listing can no longer hold the sync up.
* The weekly full sync now runs when the ordinary sync has stopped part way, with no progress for 30 minutes and nothing of it waiting to run. It was turned away for as long as that left "Scanning" behind. The ordinary sync's place is kept. A full sync left unfinished is now finished first, rather than turning the weekly full sync away.
* A full sync whose last import was cut off is finished by the Dashboard or the hourly sync, once it has been quiet for five minutes with nothing left to import. Inventory pruning then waits for the next full sync that finishes on its own, as it does after a full sync that read your listings more than eight days ago.
* Emergency Stop pressed as a full sync reads its last page, or while one of its imports is being held up by eBay, now stops it: that import is no longer queued again. A full sync begun before 3.27 that is finished now leaves the ordinary sync where it was, rather than moving it on to the present.

= 3.29.2 - 2026-11-03 =
* FIX: Suggest Category from Title now asks eBay about the product's title exactly as it is. A title with "&", "#", "+" or "%" in it was cut there, or changed on its way to eBay, so the suggestions were for other words: "Pokemon & Yu-Gi-Oh! Lot" was asked as "Pokemon", "&" and quotes reached eBay as "&amp;" and "&quot;", and a "%" followed by two letters or digits was deleted. HTML tags in a title are still left out.
* A push from a shop on eBay United States now stops before it reaches eBay when its shipping or payment business policy is one eBay keeps for motor vehicles only. The message names the policy and says to choose another business policy, or to press "Fetch / Refresh Policies from eBay" in Settings if you have changed it on eBay, and the product's eBay tab says the same. Until now only an eBay Motors push stopped for it, and any other push went to eBay, which refused it. An eBay Motors push keeps its own message. This covers new listings, Verify, and Updates that send your business policies: listings you pushed, and an imported listing with a shipping policy of its own. An Update of an imported listing that leaves its policies as they are on eBay, and an Update of a vehicle listing already on eBay Motors, go as before.
* TCGiant Sync knows a policy is for motor vehicles only once you have pressed "Fetch / Refresh Policies from eBay" in Settings since 3.28.9. Until then pushes go as before, for eBay to judge. Shops on other eBay sites are not affected.

= 3.29.1 - 2026-11-03 =
* NEW: Choose in bulk whether listings get your shop defaults when you Update them. Tick products on TCGiant Sync's Listings screen, or on WooCommerce's Products list, and choose "Send my shop defaults to eBay on Update", "Keep each listing's own eBay values on Update" or "Decide by who made the listing". The first two make it the product's own choice, whoever made its listing, as if you had ticked or unticked "Send my shop defaults" on its eBay tab and saved it as your decision. So "Keep each listing's own eBay values" holds even for a listing TCGiant Sync does not know the origin of yet, when its next Update finds it was pushed from here. A choice stays until you change it: saving the product, or pressing Push on its eBay tab, with the box left as it shows keeps it. The third takes the product's own choice away, so it goes by whether its listing was imported from eBay or pushed from here. Nothing is sent to eBay: each listing gets it at its next Update. A product with no eBay listing is left as it is.
* On the Listings screen these work through any number of products, also with "Apply to all matching listings", a hundred at a time, and say how many changed and how many already did. On the Products list, up to 500 products are changed at a time, and the notice says how many changed, how many already did and how many were left. Choose the same products again and it carries on past the ones already done.
* NEW: The Listings screen has an Origin column. It says whether each listing was imported from eBay, pushed from here, or is not known yet, and whether its Updates send your shop defaults or keep eBay's own values, by its own choice or by who made it. A new filter beside the type filter lists products by the same. For example, "Judged imported, with a push from here on record" lists the products that count as imported since 3.28.8 although they were pushed from here at some time: listings you may have pushed and Updated since.
* NEW: If the update to 3.28.8 judged products imported that were pushed from here at some time, TCGiant Sync's pages say how many of them have no choice of their own yet, with a link to exactly those on the Listings screen ("Judged imported, with a push from here on record, nothing chosen yet"). Each product you choose for leaves the count, and the notice goes when none is left, or when you dismiss it.
* The "Send my shop defaults" box on a product's eBay tab now changes the product's choice only when you tick or untick it. Saving the product, or pressing Push, with the box left as it shows keeps the choice as it is, including one made in bulk. Ticked or unticked on a listing whose origin is not known yet, the box is kept as your choice, whatever its next Update finds. Otherwise it works as before: a box that agrees with who made the listing stores nothing of its own.

= 3.29.0 - 2026-11-03 =
* NEW: A separate eBay price. Each product, and each variation of a variable product, now has an "eBay price" field: on the product's eBay tab under eBay Price, and in each variation's own prices under Variations. Whatever you type there is what eBay gets, and your website keeps its own price. Leave it empty and the product goes to eBay at its regular price, as before.
* NEW: An eBay price rule for every product without an eBay price of its own (Settings, Push to eBay Settings, eBay Price): the regular price plus a percentage, plus a fixed amount, or both, with an optional rounding up to .99 or to a whole number. Both figures are a markup, zero or more, and can be typed as "10%", "$1" or "1,50". Settings does not save a minus figure, or one it cannot read, and says why. The rounding never lowers the price. With no rule and no eBay prices, every push sends exactly what it sent before.
* A push never sends eBay less than 0.99 from the rule, tax or a product's own eBay price: it stops, and the eBay tab and the log say why. A product with no eBay price and no rule goes at its regular price (less any shipping an import added to it), as before.
* The rule and a product's eBay price are used everywhere a push sends a price: new listings, Updates, Verify, an auction's opening bid, each variation's price, and Best Offer's auto-accept and auto-decline thresholds given as a fraction of the price. An Update never changes a running auction's opening bid to the rule's price or an eBay price of its own, whether the auction was imported from eBay or pushed from here: eBay refuses a new opening bid once there are bids. A new listing gets the rule's price. Relist keeps the price the listing had on eBay.
* With "Overwrite Price" on, an import never writes a marked-up eBay price into your website price. A product with its own eBay price has eBay's price changes put into its eBay price field, and its website price is left alone. Under the rule, the website price changes only when the price on eBay has changed since TCGiant Sync last sent or read it, and then to the website price the rule turns into eBay's (with rounding, the nearest one that gives eBay's price exactly; where none does, the log says what the next push will send). A product new from eBay gets that website price too. Switching the rule on never takes the markup off your website prices: until a listing's eBay price has been sent or read once, it is not taken as a change. That also means a price you change on eBay in that time (up to a week after the update, until the weekly full sync has read every listing) is kept off your website price, and the next push sends the rule's price over it: change prices on your website, or push first.
* Under a rule with a fixed amount, where no website price of 0.99 or more gives eBay's price, or its markdown price (1.98 or less under "plus 1.00"), the import writes neither from the rule: a product keeps its website price and its sale price, a new one takes eBay's prices, and the log says why. A website price is never set to a few cents, and never below its sale price, for want of one. With tax or a percentage alone, a website price under 0.99 is simply eBay's price less the tax or the markup, and the import writes it.
* Switching the rule off, or clearing a product's eBay price, no longer lets an import put the old marked-up eBay price into the website price: while eBay's price is still the one the rule, tax or the eBay price made, the website price is kept, and only a change made on eBay comes back. With no rule, no tax and no eBay price, and none before, imports work as before.
* NEW: "eBay Prices Include Tax" (No, Auto or Yes), for shops whose WooCommerce calculates tax on prices entered without it. On eBay UK, Germany, France, Italy, Spain and Australia, whose buyers see prices with tax in them, Yes or Auto adds your WooCommerce tax rate, for each product's tax class at your shop's address, before the rule; an import takes it off again. On eBay US and Canada nothing is added, whichever you choose: eBay adds sales tax at checkout there. It is No unless you change it, so nothing changes for anyone at the update. Nothing is added when your prices are entered with tax, or to a product's own eBay price.
* FIX: With "Add eBay Shipping Cost to Product Price" on, the shipping cost was added to the eBay price at every push: an import put eBay's price plus shipping into the website price, a push sent that back to eBay as the price, and the next import added the shipping again. TCGiant Sync now records the shipping each import adds, and a push takes it off again, also after you turn the setting off, until the next import writes a price without shipping. A price that grew before this update is not lowered by itself: set it back by hand. A product imported before this update has its shipping recorded at its next import, so it can grow once more if it is pushed before then. Otherwise a shop that only uses this setting imports and pushes as before: with "Overwrite Price" on, the website price is eBay's price plus the shipping it has now, or eBay's price alone once the setting is off.
* The Listings screen's Price column and the eBay tab show the price that goes to eBay, and say how it was worked out when it is not simply the regular price. The Price column shows what it showed before for a shop that uses none of the eBay price settings, also when an import added shipping to its prices. For an auction, the price shown is the opening bid a new listing would get: an Update leaves a running auction's opening bid as it is.
* To set eBay prices in bulk, use WooCommerce's own product CSV import and export: the column is "Meta: _ebay_export_price".
* Settings checks only the figures the chosen rule uses, so "The regular price (no rule)" always saves, whatever is left in the other boxes. Unlinking a variable product also clears its variations' record of the eBay price, and deleting the plugin with its data deletes that record everywhere.

= 3.28.9 - 2026-11-03 =
**eBay Motors Parts & Accessories**
* NEW: You can now push products into eBay Motors Parts & Accessories categories, if your Primary eBay Marketplace is eBay United States. eBay keeps these categories apart from its ordinary ones, and lists them through eBay Motors, so every push into one was refused ("The category is not valid, select another category"). TCGiant Sync now recognises a Parts & Accessories category and lists, checks (Verify), updates and relists it on eBay Motors, as eBay requires. Your marketplace setting does not change, prices stay in US dollars, and stock updates, End Listing and the sync work as before.
* To choose one, use Browse eBay Categories: "eBay Motors: Parts & Accessories" is at the end of the top list. Suggest Category from Title also offers Parts & Accessories categories, named "eBay Motors > ...". A category number typed in is checked with eBay at its first push (three short reads at most, once), and not again for 90 days. If eBay doesn't answer, the push stops and says to try again in an hour, and eBay isn't asked again until then. A category is told by its number alone: a category name left on a product from one chosen earlier decides nothing, and choosing another from the list, or typing one in, clears it.
* The item specifics a Parts & Accessories category requires are read from eBay Motors, and a push without one stops and names it, as for any category. The item condition is checked against the conditions eBay takes in that category: one it doesn't take stops the push, which lists the ones it does, instead of eBay dropping it from the listing.
* Not supported, and stopped with a message saying why: new listings of whole vehicles (cars and trucks, motorcycles, powersports, boats, other vehicles and trailers); a trading card or coin Item Type in an eBay Motors category (set Item Type to All Other); a shipping or payment business policy that is for motor vehicles only (press "Fetch / Refresh Policies from eBay" in Settings for TCGiant Sync to tell which are); and an Update that would move a listing between eBay Motors and another eBay site, which eBay doesn't do (end the listing and push again).
* A vehicle listing already on eBay Motors, imported from eBay say, is updated, relisted and ended exactly as before, whatever category its Update sends, and the log notes that TCGiant Sync doesn't otherwise support vehicles.
* Parts & Accessories listings imported from eBay Motors are updated on eBay Motors, and keep their own details as other imported listings do. An Update goes to the site its listing is on, as the sync recorded it, never to the one its category would choose. In a shop with listings on eBay Motors, a listing whose site was never recorded is read from eBay first, once.
* eBay's own guides differ on which site an Update of an eBay Motors listing goes to. TCGiant Sync sends it to eBay Motors first; if eBay refuses it for the site, it sends it once more to eBay United States. Each listing remembers the way eBay took it, and its later Updates go that way first, so a listing costs one extra call at most, once; a listing eBay hasn't taken an Update for yet tries the way eBay last took one. The log says when a listing switches. Relists the same.
* Parts compatibility (which vehicles a part fits) is not sent. Add it on eBay, where an Update from TCGiant Sync leaves it alone.
* The product's eBay tab says when a product will be listed on eBay Motors, and shows why one can't be.

**Best Offer and GPSR from Settings**
* FIX: "Enable Best Offer on new listings" and the GPSR fields in Settings now reach eBay. Settings said they were not sent yet, and they weren't: only a product's own Best Offer was. They go to the products that use your defaults (ones with no listing yet, and ones you pushed), never to listings imported from eBay, which keep their own.
* Best Offer goes on new fixed-price listings only, as its label says: an Update of a listing already on eBay leaves its Best Offer as it is. It never goes on a listing with variations, which eBay doesn't allow Best Offer on, whether it is set in Settings or on the product; the log says so. The auto-accept and auto-decline prices now go in the fields eBay reads them from. Before, a product's own auto-accept price was sent as eBay's auto-decline price, and its auto-decline in a field eBay doesn't have. A threshold that isn't below the price, or an auto-decline that isn't below the auto-accept, is left out and the log says so, as eBay would refuse the listing for it.
* GPSR goes on new listings and on Updates of listings you pushed, in eBay's own product safety fields: the manufacturer's name and address, and the EU Responsible Person. eBay takes up to 100 characters for a name and 180 for the address.

= 3.28.8 - 2026-11-02 =
* FIX: Updating a listing that was first created on eBay no longer overwrites eBay's own details with your shop's push defaults. An Update sent every listing the default category, condition, business policies, item location, handling time and listing format from Settings, so a part listed as Used became New, a PSA 10 card became an ungraded card in the default category, and the listing's own policies and location were replaced. TCGiant Sync now records each imported listing's own condition and grading, category, business policies, location and handling time whenever it reads the listing, and an Update of an imported listing sends only what the product changes: its title, description, price, quantity, SKU and item specifics, as always, and a category, condition or shipping policy only if you chose one for that product on its eBay tab. The rest stays as it is on eBay.
* An imported listing's photos are left as they are on eBay while the product has exactly the listing's photos, in the same order, and nothing is uploaded for them. Add, remove or reorder a photo, or edit one in WordPress's image editor, and the Update sends the new set, as before.
* An imported listing's details are never filled from your defaults. A condition of the product's own is sent only when it is a whole one: Item Type with Graded and its grader and grade, or Ungraded and its condition, or All Other and its condition (with the listing's own grader or certification number where you change only the grade). An Item Type alone, as Step 1 saves it, is never sent and never stops an Update. A category or condition of the product's own is checked with the other half the listing will have on eBay, as a new listing is, and the Update stops, saying why, if eBay would refuse the pair. A shipping policy of the product's own goes only with the listing's own return and payment policies; on a listing that doesn't use business policies, or doesn't have all three, it is not applied, the Update still goes, and the log (once eBay has taken the Update) and the eBay tab say so. When the Update needs one of the listing's details that TCGiant Sync has not read yet - including a condition of the product's own that needs the listing's to be whole, such as a card condition with no Graded or Ungraded - it reads that listing from eBay first, once, and goes by what eBay says. If that read fails, it does not try that listing again for an hour, and meanwhile the Update stops where that detail decides it; where only a partial condition of the product's own was waiting on the read, the rest of the Update goes without that condition, and the log and the eBay tab say so. A read that finds the listing ended brings in its sales and makes the new listing in its place straight away, or, on an eBay site you don't import, stops, as a relist would. A listing still live on another eBay site is updated as before, and its site recorded. No read is made for an Update stopped anyway (no stock, a listing two products share, a format change eBay won't make) or on a staging copy. The eBay tab says which detail will be read.
* Listings you pushed from WooCommerce are sent exactly what they were sent before, your shop's defaults included.
* To send your shop's defaults to one imported listing, tick "Send my shop defaults ... to eBay with this listing" under Listing Options on its eBay tab. Untick it on a pushed product to keep that listing's own values instead.
* A product from before this version counts as pushed only if its listing carries the push mark 3.28.7 adds, or if TCGiant Sync pushed it and it hasn't been Updated since the push that listed it (and that listing has never been relisted). Every other linked product counts as imported: one never pushed, one created after its eBay listing started, one the import created or linked by its SKU (a shop moving over from WP-Lister included), one linked with "Link to this listing" before this version as well as since, one pushed and then Updated, and one whose listing was relisted. This is decided once for every linked product soon after the update, in small batches from the hourly check and from admin pages at most once a minute, without asking eBay anything, and the log says how many of each it found. A product none of that can tell about - its listing's start date not recorded - is never treated as pushed for want of knowing: its first Update asks eBay once about the listing, decides by the same rules, and only then sends anything; if that still doesn't tell - a relisted listing, say - it is treated as imported, and eBay isn't asked again. If eBay can't be asked, that Update sends only what you set for the product, as for an imported listing, and it asks again at an Update an hour later.
* So products you pushed from WooCommerce before this version and have Updated since, or whose listing has since been relisted - by Auto-Relist, on eBay, or with a new listing in place of an ended one - now count as imported: their Updates leave the listing's own category, condition, business policies and location as they are on eBay. If one of them should keep receiving your shop defaults, tick "Send my shop defaults" on its eBay tab. A product linked with "Link to this listing", or one the sync links by its SKU to a listing it was not following, counts as imported, unless the listing is the one its own push made. Its eBay details are recorded at its next full read: the next weekly full sync, or straight away with Fetch Inventory. Until then an Update leaves those details alone just the same.
* FIX: An Update of an auction imported from eBay no longer sends its opening price, quantity, format or duration. eBay refuses those once an auction has bids, and an imported auction was sent your shop's Fixed Price format and Good 'Til Cancelled duration. An auction you pushed from WooCommerce is updated as before.
* FIX: "Relist on eBay" on an ended imported auction now relists it as the same auction, at its own opening bid, instead of making a Buy It Now listing in your shop's format. Choose a format for the product on its eBay tab to list it differently. An Update that finds the auction ended relists it the same way, with the product's title, description and photos, so your edits go up with it.
* A fixed-price listing whose format was never recorded keeps getting its price and quantity from an Update when your default format is an auction, and a recorded fixed-price listing is sent its real quantity rather than an auction's one, and its own Best Offer setting (unless the auction format is the product's own choice). A listing recorded as StoresFixedPrice gets the product's own Best Offer like any fixed-price listing.
* FIX: A new listing made in place of an ended imported listing now has that listing's category, condition, business policies, location and handling time, as eBay last showed them, instead of your shop's defaults.
* FIX: An imported listing in a shop with no push defaults saved (no default category, location or business policies) can now be updated: those are needed only when a push sends them.
* FIX: When your default card condition in Settings is not one eBay accepts in a card's category, the push now sends its equivalent there and says so in the log: Excellent as Lightly Played (Excellent) in CCG Individual Cards, and Lightly Played (Excellent) as Excellent in the two trading card singles categories; the same for Very Good and Poor. A condition chosen on the product is still sent as it is, with a warning.
* A listing template's returns and handling blocks show an imported listing's own business policies, which its Update leaves on eBay.
* The eBay tab says "as it is on eBay" for the category, condition and business policies an Update leaves alone, and no longer calls an imported listing not ready for want of defaults it does not send.

= 3.28.7 - 2026-11-02 =
* FIX: A push your server stopped after eBay had made the listing, but before TCGiant Sync saved its item number, left a live listing that nothing on your website pointed to, and the next sync imported it as a new product: a copy of the one you pushed. Every new listing a push makes now carries a note on eBay naming your site and the product (eBay's ApplicationData field, which buyers do not see). When a sync finds a listing that no product holds, it reads that note first, and links the listing to the product it names, as the push would have. No copy is made, and the product keeps its own title, description, price and photos. For a product without variations, its stock is what your website holds now, less what eBay sold of that listing that the website has not taken off, so a website sale made in the meantime is never put back on sale; if eBay then shows another figure, eBay is sent it. The log says "Listing ... was created by a push of WC #... that didn't finish; linked it to WC #... instead of importing a copy."
* Only a listing that started after that push began (give or take 10 minutes, for the difference between eBay's clock and your server's) and had not ended before it began is linked to it. An older listing of the same product - the one you unlinked it from, say, or the one a relist replaced - is imported as before, and its sales are not taken off the product again.
* This finds the products the SKU match could not: products with no SKU, shops whose eBay SKU goes to the Bin Location, and products pushed again since.
* Only a product that still says its push did not finish (or is still under way) is linked this way. A product that never pushed - after a database restore, say, when a product number is used again - or one you unlinked after its push finished is left alone, and the listing is imported as before.
* A listing such a push made that sold out or ended before any sync read it is linked too, and its sales come off the product's stock: once, even when "Reduce WooCommerce stock on eBay sale?" already took them off by the product's SKU. Before, nothing was made for it and the product stayed for sale on your website.
* A push that was making a new listing in place of an ended one, and was stopped, is finished the same way: the product moves on to the new listing, as a relist does, with a SKU made from the old item number following it.
* At the next sync after such a link the product keeps its own description, with "Overwrite description" on, as after any push with a listing template or an eBay-only description.
* What this costs: nothing more in normal running. The extra eBay calls are made only while a push of yours has not finished, for ended listings that started after that push began and that the sync would not otherwise have read: at most 10 per background request of the sync (a sync that reads many changes takes several such requests), only for 7 days after the latest push of that product began, and never on a staging copy of your site. Listings past those 10 are not read later.
* It works for listings pushed from this version on. A listing pushed before has no such note: use Link on the product, as before.
* A product linked to another live listing since (pushed again, and that push finished) keeps it. The other listing is imported as before, and the log warns that the product may be listed twice on eBay.
* Nothing else changes for a listing on an eBay site you do not import from (Import listings from), a listing whose note names another site, a product that is in the Trash or no longer there, a product that is neither simple nor variable (an external or grouped product), or a product with variations for a listing without them (or the other way round). A relist still follows the product of the listing it came from. A staging copy of your site at another address never takes the live shop's listings this way.
* Updating a listing never sends the note, so a listing that has one keeps it.
* For a product with variations, the link is made, and the variations take eBay's stock figures at the listing's next import (for a listing that has ended, the lower of eBay's and your website's). So a variation your website sold while the listing was not linked can go back on sale: check those products' stock after the link.

= 3.28.6 - 2026-10-31 =
* FIX: A Good 'Til Cancelled listing that eBay renews each month no longer costs an eBay call and a full save of its product when nothing else about it has changed. eBay reports every monthly renewal as a change, so a shop with 15,000 fixed-price listings spent about 450 eBay calls a day on renewals, and one window of 1,795 of them took 45 runs of the sync. TCGiant Sync now notes what eBay showed for each listing when it last read it in full. A renewal that shows nothing else changed has only its new end date written: no eBay call, and the product is not saved. The same window now takes 4 runs, with no eBay call for the renewals.
* The saving starts for each listing after its next full read: at the latest the next weekly full sync, or straight away with Fetch Inventory.
* Everything else is read in full, as before: a price, title or quantity change that eBay lists as a change, a sale, an ended listing, an auction, a listing with variations. So is a renewal when the product's stock on your website differs from eBay's, a stock change is on its way to eBay, its photos are not downloaded yet (unless you keep eBay-hosted photos), you have changed an import setting since its last full read, or its last full read was more than 90 days ago.
* With "Include shipping in the price" on, every renewal is read in full: the price on your website then depends on the shipping cost, which eBay's list of changes leaves out.
* Once the sync has read changes more than 48 hours late, or had to step over changes it could not read, every listing is read in full once more at its next change. So is a listing your category filter skipped, once the filter takes it again.
* What a renewal read this way cannot see: eBay's list of changes leaves out the description, item specifics, photos, SKU, package size, shipping and business policy details, and the original price shown struck through beside a sale price. A change to one of those, made in the same sync interval as the listing's monthly renewal while the sync is up to date, now reaches the website at the next weekly full sync, with the listing's next price, title or quantity change, or within 90 days, rather than at once. A change to one of those made at any other time is reported by eBay as a change of its own, and is read in full as before. A change eBay does not report as a change at all, if there is one (an edit to a business policy may be one), used to arrive with the listing's next monthly renewal and now arrives at the next full sync.
* A listing of one is recorded this way only while your eBay Out-of-Stock control is off. eBay's list of changes shows 0 and 1 the same way, so with it on, a listing you set to 0 in Seller Hub could look like one still for sale. TCGiant Sync asks eBay for the setting at most once a day, with one call, and only when a renewal needs it. While Out-of-Stock control is on, or eBay cannot be asked, renewals of listings of one are read in full as before. Listings of more than one are not affected.
* The sync log's summary counts these as "renewals (end date moved, nothing else changed)". One run of the sync now looks at up to 500 changed listings, of which up to 40 that need an eBay call, as before.

= 3.28.5 - 2026-10-31 =
* FIX: A new listing for a trading card whose category is not one of the three eBay takes card grading and condition details in, CCG Individual Cards (183454), Non-Sport Trading Card Singles (183050) and Sports Trading Card Singles (261328), is now refused before it reaches eBay, and so are Verify, Check with eBay and "Check push settings only" for it. The product's eBay tab already said such a product was not ready, but a push sent it to eBay without its grading or condition. The message names the three and says to choose one with Browse eBay Categories, or to set the Item Type to All Other. This is for shops on eBay US, UK, Australia and Canada, which file single cards under the same three.
* A push that updates a live listing still sends it without the card details, as before, and the eBay tab now shows that as a warning. So does a push on another eBay site.
* A grader or card condition eBay's table does not list for the category is still sent, with a warning, as the eBay tab says.
* FIX: The coin categories in TCGiant Sync's list (Coins: US, World, Canada, Ancient and Medieval) are parent categories on eBay US, which eBay does not take as a listing's category. A new listing in one of them, Verify, Check with eBay and "Check push settings only" are now refused before anything is sent to eBay, asking you to choose a subcategory with Browse eBay Categories, and the eBay tab says so. A push that updates a live listing goes as before, with a warning on the tab. A shop on another eBay site is not affected.
* FIX: Ticking one of those coin categories in "eBay Standard Categories to Import" imported nothing, because eBay files every listing in a subcategory. It now imports the listings in any subcategory under it. A listing TCGiant Sync learnt about before this version is taken at the next weekly full sync, or straight away with Fetch Inventory.
* FIX: Auto-Relist checks each ended listing with eBay before relisting it, and now leaves alone one you ended in Seller Hub while your website still had stock. The Listings screen says "Ended by you" for it, and you can still relist it yourself. A listing that ended by selling every unit is shown as sold. A listing the sync had already brought in before you updated may still be relisted.
* FIX: Auto-Relist relists up to 50 listings a day. Listings it could not relist, for reasons of their own, could take all 50 places every day, so the others were never reached. It now takes them in turn: listings it has not tried first, then the ones it tried longest ago.
* FIX: A photo with no address on your website and no copy on eBay, such as one deleted from the Media Library but still on the product, was left out of the listing with nothing said. On a listing that is already live, that takes the photo off eBay. The log now names those photos once a push.
* FIX: Verify and Check with eBay said "Push:" in the log for some warnings about photos and grades, when nothing was listed. They now say "Verify:".
* FIX: A listing too long for eBay's 500,000-character description limit could still be sent when a push had to rebuild it, after finding its listing had ended or had been relisted on eBay. Every rebuilt listing is now checked too.
* FIX: The import filter's line about a retired category now names, for each one, the category to tick instead. "Non-Sport Trading Card Games" goes to Non-Sport Trading Card Singles, not CCG Individual Cards.
* The warning for the old "Trading Cards" default (2536) now says that sports cards belong in Sports Trading Card Singles (261328), the only one of the three that takes CSG as a grader.
* A trading card moved into CCG Individual Cards by 3.28.1 is checked against that category's required item specifics. If eBay requires "Game" there, add it as a product attribute.
* FIX: On a site that had WP-Lister for eBay active when it updated to 3.28.0, website stock changes could be sent to eBay if that update was interrupted at the wrong moment. They now stay off until you set "Send website stock changes to eBay?" to Yes.

= 3.28.4 - 2026-10-30 =
* FIX: A shop that imports only some categories ("eBay Standard Categories to Import", or its store categories) no longer spends an eBay call on most changed listings just to learn their category. eBay's list of changes leaves the category out, so the sync asked eBay about each changed listing and then mostly skipped it: on one shop, about 440 calls a day for about 2 imports. TCGiant Sync now remembers each listing's categories from the weekly full sync and from the eBay answers it already gets, and skips a changed listing outside your categories without asking. A listing in your categories, or one it has not learnt about in the last 8 days, is asked about as before.
* A listing you move into one of your categories on eBay is imported at the next full sync, within about a week, or straight away with Fetch Inventory. A listing you push from TCGiant Sync, which sends its category, is asked about again at its next change. Changing which categories you import needs nothing else: the next sync goes by the new ones.
* The sync log's summary counts the listings skipped this way as "skipped (category filter, remembered)".
* FIX: Stock Review's "Look for products that may be the same item twice" listed listings made with eBay's "Sell similar". eBay marks the new listing as relisted from the one it was made from, but while that one is still live they are two items of their own. A pair is now left out once TCGiant Sync has read the older listing from eBay as live after the newer one was listed, as the weekly full sync does for every listing in your categories. A real relist ends the listing it came from, so possible duplicates are still listed, and so is any pair TCGiant Sync cannot be sure of.
* NEW: The dashboard's System Health warns when your site's PHP version may be affected by PHP2Shell (CVE-2026-109618, CVE-2026-109619), a security flaw in PHP itself, not in TCGiant Sync. PHP 8.2.35, 8.3.36, 8.4.27 and 8.5.12 have the fix, and PHP 8.1 and older get no fix from PHP. Some hosts add the fix without changing the version number, so ask your host. The check is made on your site, and nothing is stored.
* On Pro, the usage report now includes your site's PHP version.

= 3.28.3 - 2026-10-30 =
**The Listings screen's Sold view**
* NEW: Listings has a Sold view beside Active and Ended. Sold is a listing that has ended on eBay and has nothing left in stock on your website. Ended is one that has ended with stock still to sell, or on backorder. Each has its count.
* NEW: An ended listing says how it ended, under its status: sold on eBay, out of stock on your website, ended by you, ended unsold, or how many of a listing of several sold on eBay, such as "2 of 5 sold on eBay". This comes from what TCGiant Sync recorded when the listing ended, so a listing that ended before this version says what eBay's final figures show, or nothing. "Out of stock on your website" means eBay did not sell them all and your website has none left: usually a website sale, though a stock change to 0 by hand reads the same.
* The Sold view has no Relist: nothing on it has stock to sell. Restock a product and it moves to Ended. A Relist of every matching listing, on any view, now takes only ended listings that still have stock. Before, it also took live listings and asked eBay about each one, to relist nothing.
* FIX: The Listings counts and lists included products in the trash, drafts never saved and products deleted since. They no longer do, so "All" may be lower than before. A listing still live on eBay whose product is in the trash is no longer on the screen: restore the product to end the listing from WordPress, or end it in Seller Hub. A link to the Ended view saved from an older version no longer shows sold listings; they are under Sold.
* FIX: A Good 'Til Cancelled listing whose renewal date had gone by showed as Ended on the product's eBay tab and in the products list, with "Relist on eBay" on its button and no End Listing. eBay renews those listings every month, so the date on record says nothing once it has passed. They now show as active until a sync reads them again, and the products list shows the date as a renewal date. Listings that run for a set number of days, and auctions, still show as ended once their date passes.

**Auto-Relist**
* FIX: Auto-Relist checks 50 ended listings a day, and took them in the same order every day, sold ones included. Sold listings are never relisted, so a shop with 50 or more of them never had its unsold listings relisted at all. Sold listings are now left out. If you use Auto-Relist, expect it to start relisting ended listings that still have stock, up to 50 a day. See the upgrade notice.
* NEW: Auto-Relist leaves alone a listing you end with End Listing in TCGiant Sync, on the product or on the Listings screen, from this version on. You can still relist it yourself. A listing you ended before this version, or in Seller Hub, carries no such mark and may be relisted if it still has stock: if that matters, turn Auto-Relist off before updating, and check the Ended view.

**Stock Review**
* FIX: "Products sold out on eBay and still here" listed products you pushed to eBay yourself and products in your Preserve Categories, and its button then kept every one of them. They are no longer listed, so the count is what the button moves. The panel no longer shows at all while "Remove products when their eBay listing sells out?" is No.
* FIX: The same list counted a product as sold out on eBay when it had ended out of stock before version 3.27.0, which kept no record of what sold on eBay. Some of those sold on your website. They now have a list of their own, to check one by one: each has its Edit link, a link to its eBay listing, and a Trash link (none while the trash is switched off), and nothing on it is moved in bulk. Check on eBay that a listing has really ended before you trash its product: those versions could record a listing as ended when eBay had refused to end it, and trashing a product does not end its listing. Like the panel above, this list is not shown while "Remove products when their eBay listing sells out?" is No. The sold-out button also checks each product again as it reaches it, and keeps one that has been restocked or relisted since the page was drawn.
* NEW: Stock changes that never reached eBay. When eBay refused a change every time it was tried, it is now listed on Stock Review: the product, the listing, what changed, your stock then and eBay's last answer. Check those listings in Seller Hub. A product leaves the list when a later change of it reaches eBay. "Clear this list" clears the list only.
* NEW: Products that may be the same item twice. Before 3.28.0, relisting on eBay could create a second product while the first stayed on the old listing. "Look for products that may be the same item twice" on Stock Review lists such pairs among the relists the sync has recorded, the newest 20,000 at a time, and says when there are older ones still to look through. A single item that sold and was relisted is usually another copy, and is left out. Nothing changes from the list: which to keep is yours to decide.

= 3.28.2 - 2026-10-29 =
* FIX: When another plugin held back the stock change an import makes, the import still counted eBay's sales as taken off the website's stock. They never were, so an item sold on eBay could stay for sale on the website. The import now counts them only once the website's stock holds eBay's figure; otherwise the next stock check takes them off.
* FIX: The listing template preview no longer warns about the word "includes" in ordinary text. In a live check eBay refused ".cookie" and accepted "this lot includes one graded card", so the warning now names only text that looks like script: ".cookie", "cookie(", "replace(" and "includes(".

= 3.28.1 - 2026-10-29 =
**The trading card categories**
* FIX: The eBay category list on a product's eBay tab and in Settings had the wrong IDs for trading cards. "Pokémon Individual Cards" filed a listing under eBay's Desiccant & Moisture Absorbers, "Disney Lorcana" under Building Toys and "Non-Sport Trading Card Games" under Action Figures. "Magic: The Gathering Cards", "Yu-Gi-Oh! Individual Cards" and "One Piece Card Game" were not eBay categories at all. The list now offers eBay's own categories for single cards: CCG Individual Cards, for Pokémon, Magic, Yu-Gi-Oh!, Lorcana, One Piece and every other card game (the game goes in the listing's "Game" item specific), Non-Sport Trading Card Singles and Sports Trading Card Singles. The coins are as before.
* A product or default saved with one of the old categories gets the one it was meant to be when it is listed anew: CCG Individual Cards, or Non-Sport Trading Card Singles for "Non-Sport Trading Card Games". Verify checks it there too. The log says so once a push. What you saved is not changed: the product's eBay tab and Settings show it as "(retired) ... → CCG Individual Cards", with a line saying why, until you choose a category again. A category you picked with Browse eBay Categories, or typed in yourself, in the custom box or as one of your own custom categories, is left as it is.
* A product already live on eBay in one of the old categories stays there: eBay does not move a live listing to another category once it has sales, so a push revises it in the category saved, and a relist keeps it there too. The log and the product's eBay tab say so. To move it, end the listing and push the product again: the new listing goes to the right category.
* This is for a shop whose Primary eBay Marketplace is United States, or not set: the old IDs and the new ones are eBay US's, so a shop on another eBay site keeps what it saved, as a category of its own.
* In "eBay Standard Categories to Import", an old category you ticked stays ticked, marked (retired). No card listing is filed under it, so it imports none: tick the category it points to instead.
* FIX: Card grading and condition details (the grader, grade, certification number and card condition) are now sent only in those three categories, as eBay's own table says. A product set to Item Type "Trading Cards" in another category is sent as Graded or Ungraded without them; the log says so, and the product's eBay tab shows it as not ready.
* A grader or ungraded card condition that eBay's table doesn't list for the card's category is sent as before, and the log and the product's eBay tab say so: the table is behind eBay's own data. In CCG Individual Cards it lists the conditions Near Mint or Better and the three "Played" ones, and the graders Ace, PCA, PCG, TCG and ARK only there; in the two Trading Card Singles categories it lists Near Mint or Better, Excellent, Very Good and Poor, and CSG only in Sports Trading Card Singles.

= 3.28.0 - 2026-10-28 =
**Upgrade notice: please read before updating**
* If you saved "Reduce WooCommerce stock on eBay sale?" as No, its default, TCGiant Sync has not been sending your website's stock changes to eBay. That setting was switching them off by mistake. 3.28.0 turns them on, unless you have since set the new "Send website stock changes to eBay?" yourself. From then on, these all update the linked eBay listing: a website sale, a cancelled or refunded order, and a stock change made by hand, by a CSV import or by another plugin. At 0 the listing is ended if "Auto-end listing when stock reaches 0?" is Yes, the default. A product that allows backorders is treated the same at 0 or below. Nothing is sent at the update itself: each product's stock goes to eBay the next time it changes.
  - Not if WP-Lister for eBay is active when you update. Two plugins sending stock to the same eBay listings overwrite each other's quantities, so 3.28.0 leaves sending off and says so, in one warning in the activity log and a notice. It stays off if you deactivate WP-Lister later. To use TCGiant Sync's instead, turn off WP-Lister's stock sync, then set "Send website stock changes to eBay?" to Yes in Settings.
* What you will see: one warning in the activity log, at the first request after the update: "Updated to 3.28.0: website stock changes are now sent to eBay. They had been switched off on this site since "Reduce WooCommerce stock on eBay sale?" was saved as No - that setting was wrongly turning them off as well, and now only does what it says. To stop sending stock to eBay, set "Send website stock changes to eBay?" to No in Settings."
  - Administrators also see a notice, "TCGiant Sync now sends your website's stock changes to eBay", on the WordPress Dashboard, the Products list, product screens and TCGiant Sync's own screens. It appears once the shop is connected to eBay and is not a staging copy, and stays until you press Got it or save Import Settings.
  - The dashboard's health panel shows "Website stock to eBay: On".
* To turn it off: TCGiant Sync, Settings, Import Settings, Scheduling. Set "Send website stock changes to eBay?" to No and save. Changes already waiting, and changes being tried again, stop as well. Do this only if something else keeps your eBay quantities up to date: with it off, an item sold on your website stays for sale on eBay. The order screen's "Push to eBay" still sends, because you ask for it by hand.
* What every shop sends to eBay differently from 3.27:
  - Each website sale reads the listing before it changes it: 2 eBay calls instead of 1.
  - A change eBay does not take is tried up to 5 more times over about 10 hours, at 2 or 3 calls a try. While eBay's own call limit (518) holds, the change waits, for up to 3 days. Once an hour, one call asks for everything waiting whether the limit has lifted.
  - With "Auto-end listing when stock reaches 0?" at No, 0 is sent instead of ending the listing.
  - Variations are sent one at a time, by SKU. Stock that a product's variations share is sent to each of them, up to 4 to a call and read back. That also happens after an eBay sale of one of them.
  - Past 80% of the day's eBay allowance shared by all shops, hand edits and imports wait until just after midnight UTC. Sales and changes to 0 still go.
  - No quantity is sent to an auction. At 0, an auction is ended only if nobody has bid.
  - The weekly stock check reads every page, at one call per 200 listings. A shop with more than 5,000 listings makes more calls than before: 10,000 listings take 50 a week instead of 25. It still only reports.
  - A staging copy that 3.27 took for the live shop now sends nothing. A live shop that 3.27 took for a copy now sends, and a notice says so.
* Also at the update, with nothing sent to eBay:
  - "Import eBay auctions" is turned on for shops that already have products imported from auctions.
  - Products on a running auction can no longer be bought on your website.
  - The first check of each listing with variations brings any variation you restocked by hand since the listing ended down to eBay's figure. The log names each one.
  - Galleries that show the main photo twice are put right in the background.

**Website stock changes reach eBay**
* FIX: Saving Settings with "Reduce WooCommerce stock on eBay sale?" at No, its default, also switched off sending your website's stock changes to eBay. So an item sold on your website stayed for sale on eBay. That setting now only does what it says, and is renamed "Take eBay sales off stock for products not linked to a listing?". A new setting, "Send website stock changes to eBay?" (Settings, Import Settings, Scheduling), decides sending. Shops the old setting had switched off get sending back on at the update: see the upgrade notice.
* Not while WP-Lister for eBay is active: two plugins sending stock to the same eBay listings overwrite each other's quantities. A shop that has it active when it updates keeps sending off, saved as its own No, so it stays off if WP-Lister is deactivated later. One warning in the activity log and a notice say why. To use TCGiant Sync's instead, turn off WP-Lister's stock sync, then set "Send website stock changes to eBay?" to Yes.
* NEW: The dashboard's health panel shows "Website stock to eBay: On" or "Off". While it is off, the activity log says once a day that a change was not sent. Setting it to No also stops changes already waiting and changes being tried again. The order screen's "Push to eBay" still sends.
* A shop not connected to eBay no longer queues stock changes it cannot send. After Disconnect, changes are still queued for about 11 hours, so reconnecting within that time gets them to eBay.

**What a website sale sends**
* FIX: A website sale now asks eBay what the listing has sold first. eBay sales your website has not heard of yet are taken off your website's stock too. eBay is then sent your website's figure, never more than eBay already shows. Before, your website's figure was sent as it was, which put back on eBay anything eBay had sold since the last sync. Each push reads the stock when it runs. So two website sales before the queue ran no longer end a listing that still has stock, and a restock made just after a sale is no longer wiped. Cost: 2 eBay calls a sale instead of 1.
* FIX: A hand edit, refund or cancel could put back a unit eBay had sold since the last sync. Once the listing's eBay sales are on record here, that is now put right at once: your website's stock is lowered by that sale and eBay is sent the corrected figure. It costs one more call, only when it happens. A website order that was cancelled and then paid after all is now sent to eBay again; eBay used to keep the unit the website had sold.
* FIX: Every stock change now goes to the listing of the product that changed. Two products could share a SKU or a barcode: two listings of the same part, say, or a Sell Similar copy. They sent their stock to each other's listing, so one selling out ended the other's listing and left its own for sale. A listing linked to two products is sent nothing until one of them is unlinked, and the log names them.
* FIX: A website order could queue two stock changes for the same sale: when paid through the block checkout, a payment gateway's webhook, or a status change in the admin. It now queues one. A stock change of another product in the same request is no longer held back.
* FIX: Products you listed from WooCommerce are now recorded as ended when a website sale ends their listing. Before, only imported products were.
* FIX: The order screen's "Push to eBay" ended the listing of a product whose stock WooCommerce does not track. Those lines are now skipped, with the reason shown, and the button never sends more than eBay already shows.
* A sale whose listing has since been relisted is sent to the relist, never more than the relist shows.
  - Stock changes queued just before you update are still sent, with the stock the product has when they run. If the queued SKU belongs to more than one product, nothing is sent and the log names them.
  - If you go back to 3.27, changes waiting on the new queue are not sent: edit those products' stock again.

**When eBay refuses, is down or is out of calls**
* FIX: When eBay refused to end a listing, or to take a new quantity, the listing could be recorded as ended anyway. It now stays live here, and the change is tried again after 5 and 15 minutes, then 1, 3 and 6 hours. Each try reads the listing first, at 2 or 3 calls a try. If eBay still refuses, the change is logged as an error with eBay's last answer. Whether a listing has ended is now read from eBay, not from the wording of its error. So a message containing "suspended" is no longer taken for an ended listing, and nothing depends on your eBay site's language.
* FIX: "Auto-end listing when stock reaches 0? No" was ignored, and the listing was ended anyway. With No, 0 is now sent, and the listing stays live but hidden from search, through eBay's Out-of-Stock control; turn that on in eBay's selling preferences. Without it, eBay refuses 0, so the listing is ended so that it cannot sell again, and the log says so once a day.
* FIX: A stock change your host stopped part way, at a time or memory limit or by ending the request, was lost. It is now tried again, and logged.
* NEW: Outages no longer use up the tries:
  - eBay's own call limit (518): a waiting change is tried again hourly, every 15 minutes in the hour after 00:05 UTC, for up to 3 days, and none of these count as tries. One call per slot asks eBay, for everything waiting, whether the limit has lifted. Nothing else is sent until it has.
  - The plugin's own daily budget: the change waits until just after 00:05 UTC, for up to 3 days.
  - eBay not answering at all: the change waits another 6 hours at a time, for up to 3 days.

  If a change is given up, the log line says how long it waited, and for what.
* CHANGED: Some changes now go past 80% of the day's eBay allowance shared by all shops: website sales, pushes by hand, anything going to 0, and the stock checks after eBay sales. Before, they were refused like everything else. Other hand edits and CSV imports are now sent just after midnight UTC, one per product, with the stock it has then; before, they were dropped. If eBay refuses a hand edit or import the same way twice, with the listing unchanged, it is given up at once and logged. Sales and changes to 0 keep every try.
* CHANGED: A listing made through eBay's Inventory API is changed through that API only when eBay says the SKU's offer is that very listing. Before, any inventory item with the product's SKU was changed.

**eBay sales reaching your website**
* FIX: The stock check after an eBay sale could fail to reach eBay: a timeout, the day's calls used up, no token. It then gave up and left the sale to the regular sync, which may be days behind, so the item stayed for sale on your website. It now tries again after 15 minutes, 1 hour, 4 hours and 12 hours. If eBay is out of calls, it waits as a stock change does, for up to 3 days. If eBay is not answering at all, it waits 12 hours at a time, for up to 3 days. A later check that reads the listing after the sale ends the wait early. If it gives up, the log names the product and the listing, and Stock Review lists it.
* FIX: A website sale and an eBay sale of the same product close together are each taken off once. The stock check leaves the stock to a website sale's push that is still on its way, when there is no record of eBay's sales to go by. For a website sale whose push never reached eBay, only that sale's units are held back.
* FIX: While a stock change is on its way to eBay, the sync no longer writes eBay's older, higher figure over your website's. While a website sale is on its way, it leaves your website's stock alone, because eBay's figure does not include that sale. Once nothing is waiting, eBay's figure applies as before, so stock you raise in Seller Hub still reaches the website.
* Improved: Stock Review's list of eBay listings to check by hand says why each one is there and what to do next. The reasons: it stopped the sync when imported, eBay could not be read for it, or its stock check after a sale gave up. The notice on the plugin's pages tells them apart too.

**Listings with variations**
* FIX: When a listing with variations ended, sold or ran on, only the product as a whole was brought into line with eBay. So a variation eBay had sold out stayed in stock on your website. Each variation is now brought down to what eBay says it has left, and never raised.
* FIX: Variations are now sent to eBay one at a time, by the SKU eBay has for them. A variation sold on your website used to reach eBay as nothing at all, and one with no SKU of its own could end the whole listing. A variation that sells out is set to 0, and the listing is not ended because one variation sold out. The exception is the last variation with stock on eBay. If eBay will not set it to 0 (no Out-of-Stock control), and no other variation has stock here, the listing is ended and the log says so.
* FIX: Stock kept on the product and shared by its variations is now sent to every variation of the listing that shares it, up to 4 to a call, and read back. Before, eBay heard nothing until the stock ran out, and then the listing was ended. A variation that keeps its own stock is never sent the shared figure.
  - The sync no longer splits the shared stock into stock of each variation's own: a shared 5 became 5 each. Only eBay's sales of the variations come off it, and the new figure is then sent to the listing's other variations.
* FIX: An eBay sale of a variation was taken off your website's stock twice: by the order sync, and again when the sync read eBay's figures. It is now taken off once. For shared stock, the order sync takes it off as soon as it sees the order, if 3.28.0 has read that listing and the read came more than 5 minutes before the order. Otherwise the sale's own stock check takes it off.
* FIX: Bulk Relist, Auto-Relist and Push did not check a variation listing's sales before listing it again, and eBay put a sold-out variation back up at its first quantity. Each variation's sales are now brought in first. A relist sends every variation's quantity: your stock for the ones you have, 0 for the ones that sold out (eBay drops those unless Out-of-Stock control is on).
  - A listing with nothing left in any variation is not relisted.
  - Nor is one whose variation stock could not be set, because another plugin holds it, say; the log names the variation.
  - A listing whose product shows no stock of its own while a variation does can now be relisted and checked.
* FIX: When the sync could not read an ended listing's variations (out of calls, say), it moved past the listing, and the variations were never settled. It now waits on that listing and reads it again.
* Note: the first check of each listing with variations after the update also brings down any variation you restocked by hand since its listing ended. The log names each one, with the figures.
  - An eBay variation that cannot be matched to one of yours, by SKU or by its options, is left alone and named.
  - A variation with no SKU is not sent, and is named: give it the SKU it has on eBay.
  - Without Out-of-Stock control, eBay removes a variation set to 0 before it has ever sold, so a later restock of it cannot reach eBay. The log says so; push the product to put it back.

**Relists stay one product**
* FIX: A listing you relist on eBay now moves the product that sold the old listing on to the new one. It used to become a second product, while the first stayed in stock on the ended listing, so a website sale never reached eBay and the item could sell twice. A relist that sells before the sync sees it is caught too, by any of three checks: the sync, the stock check after a sale, or the clean-up after a full sync. The stock is brought down to what eBay says is left.
* FIX: Bulk Relist, Auto-Relist and Push no longer relist a listing you had already relisted on eBay: the product follows your relist, and a push updates it. Sales on the old listing that the sync had not brought in are taken off first. A SKU made from the eBay item number moves to the new number where it can.
  - That update keeps to 3.27.8's photo rules: never a mix of eBay's photos and your website's. If one of your photos can't be put on eBay beside photos already there, the relist keeps the photos it has, so none is taken off it, and the log says so once.
* A relist is left as a product of its own, with a line in the log saying why, in these cases:
  - the old listing is still live, or eBay's record of it does not name this one as its relist (a Sell Similar copy);
  - neither the relist's SKU nor its barcode is the product's;
  - the old listing was a single item that sold;
  - two products share the old listing, or it has been relisted already.

  Cost: one or two calls per relist, to ask eBay about the old listing.
* When a relist offers more than your website held, the log says so and how to correct the stock. The usual cause: an item sold on your website, then relisted from eBay's Unsold list.
  - Stock Review may list a product as put back in stock after a website sale. If its relist ended unsold, that product stays on its old listing until you set its stock there.
  - Duplicates made by earlier versions are not merged.

**eBay auctions**
* FIX: A product on a running eBay auction could be bought on your website at whatever the bidding had reached. The sale then either sold it twice or ended the auction, which cancels every bid. Now it cannot be bought here. Where Add to cart was, it shows the opening bid, or the current bid once someone has bid, with a link to the auction. A page from a full-page cache may still show Add to cart until it refreshes, but the sale is refused.
* FIX: An imported auction's website price was its current bid, and it climbed with every bid. It is now the opening bid, and an Update from WooCommerce no longer moves the opening bid.
* NEW: "Import eBay auctions" (Settings, Import Settings). Auctions you start on eBay become products only while it is on. It is off for new shops, and is turned on at the update for shops that already had products imported from auctions, with a notice. Products already linked to an auction keep syncing either way. While it is off, an auction does not take over a product of yours with the same SKU.
* FIX: No stock changes are sent to auctions, which are always one item. When a product on an auction runs out, the auction is ended only if nobody has bid, which takes one call to check. With bids it is left running, and the log says so: ending it would cancel the bids, and eBay does not allow it in an auction's last 12 hours. The next sync no longer puts that product back to 1. An auction eBay refused to end is no longer recorded as ended.
* An auction you listed from WooCommerce goes back on sale on your website once eBay reports it ended unsold, and the product follows eBay's relist of it. An auction started on eBay does not go back on sale, as its price is eBay's opening bid. To sell one of those here, set your own price, then push it as Fixed Price or unlink it.

**Staging copies stay off your eBay listings**
* FIX: Staging and development copies were treated as the live shop: copies at staging.yourshop.com, staging1.yourshop.com or dev.yourshop.com, and at Kinsta's and WP Engine's staging addresses. They ended live listings, changed live quantities, relisted, and marked real buyers' orders shipped. They now send nothing to eBay, though they still read from it. The FAQ lists every rule. A copy at an address no rule matches still looks live, such as a host's temporary address. On such a copy, set WP_ENVIRONMENT_TYPE to staging, or TCGIANT_SYNC_IS_STAGING to true.
* FIX: Live shops whose address merely contained "dev-", "staging-", ".local" or ".test.", such as webdev-supplies.com, were treated as copies and sent nothing to eBay. They now send changes, and a notice says so once. Sales made on your website while sending was off never reached eBay, so check those orders against eBay and your stock. Nothing is pushed for you.
* FIX: On a copy, eBay's Inventory API stock update used to go out regardless. And a sale that took stock to 0 recorded the listing as ended in the copy's database, which a host pushing staging to live then carried over. Neither happens now.
* FIX: WP-CLI and server cron now judge a site by its address, the saved one or --url, as pages do. Only a WP-CLI run with no address to go by (Bitnami's wp-config.php, no --url) follows what the last admin page load decided.
* NEW: If your live shop has an address that looks like a copy, an administrator can press "This is my live shop" in the notice. It applies to that address only. Changes refused before the press are not sent afterwards. On a copy, Bulk Push, End and Relist are refused with one message, and Auto-Relist does not run.
* A copy no longer asks eBay to host your photos. Where a push or Check with eBay would upload one ("Host listing images on eBay?" on, or a photo already on eBay), a copy decides the listing's photos as if the upload had been refused, and the log gives the copy as the reason. Photos the live shop already put on eBay are still used.

**The clean-up after a full sync**
* FIX: The clean-up after a full sync, and Prune Inventory, moved to the Trash every product whose listing eBay confirmed had ended. That included products you pushed, listings that ended unsold, and everything when "Remove products when their eBay listing sells out" was off. Products in Preserve categories were set to 0 and unlinked. An ended listing is now settled the way the sync settles any ended listing: stock is lowered to what eBay says is left, never raised. The product goes to the Trash only if it sold out and the setting allows it. A product you pushed, or one in a Preserve category, is never trashed.
* FIX: The clean-up now does more with what eBay says:
  - A live listing the scan missed has its stock lowered if eBay has sold more than the shop knew.
  - A listing eBay has relisted moves its product on to the relist, for one more call.
  - A listing eBay no longer has is recorded as ended with its stock unchanged, and Auto-Relist stops trying to relist it every day.
  - Listings the scan misses time after time are asked about first. Once 40 have been asked about, if 9 in 10 are still live, as is normal on a large Good 'Til Cancelled store, the rest wait for the next full sync. That is logged as information, not as an error.
  - It stops after eBay fails to answer 5 times in a row.

  Cost, as in 3.27.6: up to 300 calls a run, with the rest an hour later.
* FIX: An Emergency Stop pressed during a full sync could be undone by a queued import that wrote back its own copy of the sync's state. It now holds. A clean-up still working through an older full sync's list stops when a newer full sync starts.
* FIX: Resume Import on a paused delta sync now carries on the delta at once, instead of starting a scan of pages.
* FIX: A queued import, or "Sync specific items", could reach a listing that had ended since it was queued. It saved the listing as live, with its stock set from eBay's figures, which put a coin sold on the website back up for sale. It is now settled. An ended listing with no product now says so in the log instead of counting as imported.
* FIX: On the Import page, a shop that had hit the free limit and then upgraded had its running scan stopped, as if Emergency Stop had been pressed.
* Prune Inventory now says what it does. A full sync that imported every listing during its scan now says that the clean-up did not run.

**The weekly stock check reads every page**
* FIX: The weekly stock check stopped after 25 pages of listings (5,000), so in a larger shop the rest were never checked; the log said "Stopped at the 25-page cap". It now reads every page, up to 25 at a time, fewer if the server is short of time or memory. It carries on in the background from where it got to, and logs one line with the totals at the end. Cost: one call per page of 200 listings, so 10,000 listings take 50 calls a week. It only reports, as before: it never changes stock.
* If the day's eBay calls run out, it waits until just after 00:05 UTC. Under eBay's 518 it asks again hourly. If eBay cannot be reached, it tries again every 15 minutes, 5 tries in all.
  - Only one check runs at a time, and one that stops is picked up again within two hours.
  - One not finished after three days starts again. If eBay's 518 still holds by then, it stops instead, until the next weekly run.
  - A page that stops the check three times in a row, usually at a memory or time limit, is skipped and counted in the end line.
* FIX: Listings with variations are no longer compared, which had reported them as mismatches every week. The end line says how many were skipped.

**The eBay call count**
* FIX: The count of today's eBay calls could read 0 all day. It always did on hosts with a persistent object cache: Redis, Memcached, LiteSpeed's object cache, WordPress.com. On any host it went back to 0 after a cache or "delete all transients" clean-up (WP Rocket, LiteSpeed, WP-Optimize, `wp transient delete --all`). Those shops reported 0 calls to the TCGiant service, and their own 80% ceiling never applied. The count now has a row of its own that clean-ups leave alone, and counts over a week old are tidied away. On the day of the update, it can miss calls made by jobs that were already running when the update landed.
* FIX: Between token refreshes, for up to two hours, the shared daily ceiling counted only the figure the TCGiant service sent at the last refresh. It did not count the calls this site had made since. It now adds them, so a busy site stops at the ceiling instead of running past it. What stops an oversell still goes past it.
* FIX: The daily summary and the sync status always said 0 eBay calls today; they now give the day's count. When the ceiling stops a call, the log gives the figure that stopped it: every shop's together, or this site's own.
* Improved: catching up on a long backlog costs fewer calls. Each batch of eBay changes used to re-read the last five minutes of the batch before. It still does near the present, where eBay can record a change late, but not for changes more than an hour old, judged by eBay's clock. On a server whose clock runs ahead of eBay's, changes eBay recorded in between are no longer missed.

**Settings and your connection**
* FIX: Each Settings form now changes only its own settings. Saving either form cleared the record of the last order import and of the last weekly stock check. And when the list of WooCommerce categories could not be loaded, saving Import Settings cleared your WooCommerce Sync Categories and Preserve Categories. They are now kept.
* CHANGED: The Settings page now leaves out the App ID, the token's expiry and the redirect address too. 3.27.8 took the eBay tokens and the relay's key out of the page, but those three still went with the forms. Now no form carries them, and a form that posts them is ignored, so a page opened before you reconnected cannot put an old expiry back.
* FIX: A token refreshed while the dashboard was fetching your store name, or while orders were being imported, could be put back to the old one. So could pressing Disconnect during an order import. Those now write only their own settings onto what is stored. A token refreshed while the connection changed is not saved over it.

**Photos**
* FIX: Some products already showed their main photo twice, once as the main image and again in the gallery. 3.27.2 put those right only when their photos were fetched again. Now they are all put right once, in the background, after the update. Only the gallery list changes. No photo is deleted and nothing is sent to eBay. Galleries you arranged yourself, or that you change while it runs, are left alone. The log says how many were put right.

**For developers**
* "Send website stock changes to eBay?" is push_stock_to_ebay in tcgiant_sync_ebay_settings. The upgrade's record is the option tcgiant_sync_push_switch, with held: 'wplister' where WP-Lister for eBay kept sending off. TCGiant_Sync_Inventory::FLIP_LEGACY_ZERO (true in this build) decides shops that never chose. On Pro, the usage ping adds stock_push: on, off or on_by_upgrade.
* Stock pushes run on the Action Scheduler hook tcgiant_sync_push_stock (group tcgiant_sync_stock), one product per action and no quantity. The push reads the stock and the product's own listing when it runs. Actions queued before 3.28.0 on tcgiant_sync_update_ebay_stock still run. Pushes eBay never took are kept in the option tcgiant_sync_push_failures, the last 200.
* New product meta:
  - _ebay_sold_seen: eBay's QuantitySold already in the stock, per listing and variation SKU;
  - _ebay_push_pending;
  - _ebay_variation_sku;
  - _ebay_end_reason and _ebay_end_reason_item;
  - _ebay_previous_item_id: the listing a product moved on from;
  - for auctions: _ebay_start_price, _ebay_current_price, _ebay_bid_count, _ebay_buy_it_now_price and _ebay_auction_listed_item.
* The day's call count is the option tcgiant_sync_api_calls_<UTC date>. It is not autoloaded and is kept 7 days; it was the transient tcgiant_api_calls_<date>.
  - The weekly check keeps its place in tcgiant_sync_reconcile_pass. It carries on through tcgiant_sync_reconcile_continue (Action Scheduler) and tcgiant_sync_reconcile_stall (WP-Cron).
  - tcgiant_sync_settle_item, the stock check after a sale, now takes the listing and the try.
  - The gallery pass is tcgiant_sync_gallery_heal.
* TCGiant_Sync_Environment makes the staging decision once, as the plugin loads. define( 'TCGIANT_SYNC_IS_STAGING', ... ) in wp-config.php still wins either way.

= 3.27.8 - 2026-10-28 =
**New: eBay listing templates. Nothing changes until you pick one.**
* NEW: Listing Templates (TCGiant Sync, Listing Templates) designs what your eBay listings show around your product description: a header with your logo or banner, the condition and grading, your item specifics, your return and handling terms, and a link to your eBay Store. Pick colours, a logo, a banner and which parts show, with no code, or edit the HTML and CSS yourself, with placeholders such as {{title}} and {{{description}}}.
* Five starters come with it, as drafts: Clean, Trading cards, Coins, Sealed or general, and Dark. A template is used only once you publish it and choose it: as your default, for a WooCommerce category, or on a product's eBay tab, where "None" keeps that product on the plain description. Until then every push sends exactly the description it sent before. The products list has a bulk action to set the template of many products at once.
* The preview shows exactly what a push would send for any product, at desktop, tablet and phone widths, with anything taken out and why. "Check with eBay" asks eBay to check it without creating a listing, 20 times a day unless you change it.
* What eBay refuses or shows badly is taken out before sending: scripts, forms, frames, links that leave eBay, and pictures not served over https. A templated description over eBay's limit of 500,000 characters is stopped before it is sent, with a message saying so; the plain description goes to eBay as before.
* The returns and handling blocks say what the Business Policies sent with the listing say. Press Fetch / Refresh Policies from eBay on the Settings screen once after updating, so they have the details. The blocks' wording, and the starters' headings such as "Item specifics" and "Returns", are in English unless the plugin is translated into your language.
* A template is used for new listings and for listings you push or revise again; listings already on eBay keep their description until then. A product listed on another eBay site than your Primary eBay Marketplace keeps the plain description.
* Each product's eBay tab can also hold a description for eBay only, used in place of the website's description, with a template or without.
* With Overwrite Description on, a listing sent with a template brings back only your description when it is imported, not the template around it. While the listing still holds what TCGiant sent it, your product's own description is left as it is: what comes back is only what the template's cleaning kept of it, without videos, links off eBay or pictures not served over https. A listing never sent with a template imports exactly as before.
* Every save keeps a version, the last ten, with Restore. Templates can be exported and imported as files.
* FIX: Verify now checks a product with variations, or a fixed-price product, through the same eBay call its push uses. It always used eBay's check for a single-item listing, which ignores variations.

**Coming from WP-Lister for eBay**
* NEW: Your WP-Lister listing templates can be turned into TCGiant drafts: upload the zip WP-Lister's Download link makes, pick a template folder on this site, or paste its HTML, CSS and settings (config.json). Nothing in it is run. A report says what was converted, what TCGiant does not do, and what to look at, such as Shipping and Returns text the policy blocks could replace.
* While WP-Lister is active with its order creation or stock sync on, a notice says to turn them off, so orders do not arrive twice and stock is not sent twice. You can dismiss it.

**A daily limit on bulk pushes**
* NEW: Bulk pushes from one site are limited to 2,000 products a day, so pushing a whole catalogue again after choosing a template cannot use up the eBay calls every TCGiant shop shares. Products past the limit are not queued: the notice, and the Listings screen's progress window, say how many were queued, how many were not, and that the limit resets tomorrow. Pushes still waiting from an earlier bulk push that a new one replaces stop counting. "Bulk pushes today: X of 2,000" shows wherever you push in bulk. Template settings changes the limit, from 50 to 20,000 a day. Pushing a product from its own screen does not count.

**Photos on eBay**
* FIX: A listing whose photos were partly on eBay and partly on your website was refused by eBay ("A mixture of Self Hosted and EPS pictures are not allowed"). Now, when any of its photos is on eBay already (kept there when it was imported, say), its photos all go on eBay: yours are uploaded, one eBay call each, reused for 20 days. If one of yours can't be uploaded, a new listing goes without it, and an update of a live listing leaves that listing's photos as they are, so no photo is taken off it, while everything else is updated; the log says which photo and why. The next push that can upload it puts it on. If its file isn't on this server (an offload plugin moved it, say), the listing's photos stay as they are until the file is back or that photo is taken off the product. With "Host listing images on eBay?" on and none of its photos on eBay yet, if one can't be uploaded, all its photos are sent from your website instead, and the log says which and why. With no eBay photos and "Host listing images on eBay?" off, nothing changes.
* FIX: A listing is now sent up to 24 photos, as eBay allows, not 12; a product's 13th to 24th photos never reached eBay. If a product has more than 24, or its photo addresses are too long together for eBay (about 4,000 characters, which very long addresses from a storage service can reach), the first ones that fit go and the log says how many were left and why. With more photos sent, a photo of yours that is already on eBay in 13th to 24th place now makes the listing's photos all go on eBay, so your other photos are uploaded to eBay, one eBay call each, reused for 20 days; with "Host listing images on eBay?" on, a product can upload up to 24 photos.

**Graded trading cards**
* FIX: Graded trading cards were refused by eBay ("Condition descriptor value 8 is not valid for condition descriptor 27502"): the grade went as it reads, 8 for a PSA 8, where eBay wants its own code for it. Every grade now goes as eBay's code, so graded cards can be pushed and checked with eBay again. A grade eBay has no code for is not sent, and the log names the product and the grade so you can choose it again. A card's certification number is sent up to 30 characters, eBay's limit.

**Your eBay connection**
* FIX: The Settings screen no longer puts your eBay tokens, or the key your site uses with our relay, in the page it shows you. Saving the settings keeps them exactly as they are stored, where before each save sent them back through WordPress's text cleaning; nothing about your connection changes.

**Updates**
* The plugin now tells the TCGiant connection service which version it is, so we can see which shops need an update.

**For developers**
* NEW: Imported products now hold their listing's return and payment Business Policies as well, as product meta: _ebay_return_policy_id, _ebay_return_policy_name, _ebay_payment_policy_id and _ebay_payment_policy_name, by the same rule as 3.27.6's shipping policy. The tcgiant_sync_ebay_description filter changes a listing's description last, before it is sent.

= 3.27.7 - 2026-10-23 =
**Old large copies of downloaded photos**
* NEW: Image Cleanup can now remove the 1,536 px copy WordPress made of every photo TCGiant downloaded at eBay's Original size before version 3.27.4. It is the photo itself 4% smaller, and takes about a quarter of the space each such photo takes on your server. Without it your shoppers see the same photo: a browser that would have picked the copy, on a high-DPI phone say, picks the photo itself instead. "Check for old copies" counts them and the space they take; nothing is deleted by checking.
* When you press the button, each photo's record is changed in the background, so pages stop offering the copy. When every record is done, TCGiant purges the page cache of LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, Breeze or WP Fastest Cache. The copies' files are deleted at least a day later, and as long as LiteSpeed Cache or WP Rocket keeps pages, up to 8 days, so pages saved before still show. If your site is behind Cloudflare or another CDN or cache that keeps whole pages, purge it then: the screen and the activity log say so, with the date the files go.
* Only that copy goes, and only from photos TCGiant downloaded: each photo and all its other sizes stay. Your own uploads, GIFs, photos larger than 2,048 px, photos whose files are not on this server and a copy another Media Library entry still uses are left as they are. Nothing is checked or removed while an offload plugin is active (WP Offload Media, Media Cloud, bunny.net's Offloader and others), because it keeps its own copy of every size. The activity log says what each batch did, and the totals when it has finished.
* FIX: Regenerating thumbnails (with Regenerate Thumbnails, WP-CLI or an image optimiser) made the 1,536 px copy again for photos TCGiant downloaded. It no longer does, except for GIFs and photos larger than 2,048 px, which keep it. Your own uploads are unchanged.

= 3.27.6 - 2026-10-23 =
**Full syncs of large catalogues carry on by themselves**
* FIX: A full sync read ten pages of your eBay listings at a time, however long they took, and a host that stopped it part way left it saying "Scanning" with nothing to carry it on. The screen stayed on the same page, and only Fetch Inventory moved it, from page 1 again. The sync now stops in good time and hands on to a fresh request, part way through a page if need be, and carries on from the listing it stopped at. If your host stops it anyway, it carries on by itself within about five minutes, from that listing. If your host stops it at about the same point twice, it hands on before that point from then on. A listing that stops it three times in a row is moved past, named in the log and listed on Stock Review.
* FIX: Resume Import is now offered on the Import screen and the Dashboard for a full sync that has stopped part way, as well as one stopped by an error or by hand. It carries on from where the sync stopped and keeps the listings it has queued. On a sync that had read every page, it carries on with the imports, without reading your listings again. Fetch Inventory pressed on a full sync that has made no progress for 10 minutes now points to Resume Import instead of starting again from page 1. Fetch Inventory and the hourly sync also leave alone a full sync that is still reading your listings while one of its imports waits for eBay's call limit.
* FIX: A listing that sold or ended while a full sync was reading your listings could make it miss another, live listing, whose product the clean-up after the sync then moved to the trash. Every page is now read as your listings stood when the sync began, and the list of live listings the clean-up goes by is kept whole even when your host stops the sync while saving it.
* FIX: Emergency Stop now stops a full sync before the next listing. Resume Import carries it on from there.
* FIX: The clean-up after a full sync now asks eBay about each product it would move to the trash, and keeps any whose listing is still live. On a large shop, Good 'Til Cancelled listings that renewed while the sync was reading could drop out of what it read, and their products were trashed. It asks about up to 300 products each time, and checks the rest an hour later.
* The import's totals now go up as the sync reads each page. The Import screen and the Dashboard say when the sync's next batch is waiting to start, and count the listings queued for import on their own: they were measured against every listing imported, so a sync could read "38000/1400 items". "Total Imported" on the Dashboard, and "Import Usage" on Pro, now update without reloading the page.
* Stock Review now says that its list of products from other eBay sites fills in as a full sync reads your listings, so more can appear while one runs.

**Orders**
* FIX: Saving an order imported from eBay on its edit screen, to add a tracking number and mark it Completed say, took the sale off the product's stock a second time, so a sold item could show -1. WooCommerce now leaves the stock of an eBay order's items to the sync.

**For developers: each product's eBay shipping**
* NEW: Every product the import saves now holds its eBay listing's shipping as product meta, for your own code to read: _ebay_shipping_policy_id and _ebay_shipping_policy_name (the listing's shipping Business Policy), _ebay_shipping_type (Flat, Calculated and so on), _ebay_shipping_service, _ebay_shipping_cost and _ebay_shipping_currency (the domestic service the listing offers first; the cost is a plain decimal, 0.00 when free), and _ebay_shipping_services (every domestic and international service). For example: get_post_meta( $product_id, '_ebay_shipping_policy_name', true ). They come from what eBay already sends the import, they are on the parent of a variable product, and the product's eBay tab shows them in one line. The policy is recorded whenever eBay's answer includes it. They are deleted with the plugin's data.

= 3.27.5 - 2026-10-19 =
**Import only the listings on your own eBay site**
* NEW: "Import listings from" (Settings, Import Filters). If you sell on more than one eBay site, with copies of your listings on eBay.co.uk, eBay.de and others (by hand, or through a service such as Web Interpret), you can now import only the listings on your Primary eBay Marketplace. Listings on other sites then never become products or take over yours. Their sales no longer change the stock of products not linked to them, and an order made up only of them is not imported. It starts on All eBay sites, so nothing changes until you choose it.
* Products already imported from other sites keep syncing until you remove them. Stock Review lists them. When you press the button, it moves every product on the list the page drew, on all its pages, to the trash. Their eBay listings are not changed, and anything in your Preserve Categories is kept. A product you have pushed to eBay is never listed, and that includes a copy you pushed once to update it, so remove copies on Stock Review before you push them. Nor is a product whose last push is queued, under way or did not finish. Stock Review removes nothing while the trash is switched off on your website, or while the last full sync found no listings on your Primary eBay Marketplace, which almost certainly means it is set wrongly. Once the trash is emptied, their photos are removed too, but not those your own products also show.
* While only your own site is imported, Relist and Auto-relist no longer relist a listing on another eBay site, even one you listed yourself before you changed your Primary eBay Marketplace. Pushing a product whose listing on another site has ended no longer creates a new listing for it on yours.
* While all eBay sites are imported, a notice on the plugin's pages tells you when your eBay account has listings on more than one site. Settings lists the sites seen in the last 30 days. While only your own site is imported, a full sync that finds no listings at all on your Primary eBay Marketplace says so.
* FIX: Saving Export Settings switched off the eBay Standard Categories import filter, so every listing began importing again. It also reset Host listing images on eBay, Imported Image Size and Log Detail. Saving Import Settings cleared what was entered for Best Offer and GPSR. Each form now keeps the other's settings. Best Offer and GPSR are not sent to eBay yet, and Settings now says so.

**After a push that did not finish**
* FIX: A product whose push did not finish, re-linked by the sync to the new listing that push made in place of its ended one, could go on saying the push did not finish if the sync stopped while saving it, and Auto-Relist and Relist left it out. The push is now completed as the product is re-linked.
* FIX: When eBay refused a push that followed one that did not finish, the product's eBay tab and the products list showed only the old warning, and only the log said why. They now show eBay's reason after it. The warning stays until the product is linked or a push of it finishes.

**Full syncs of large catalogues**
* FIX: A full sync said it was complete when the first listing it had queued for import finished, and the next hourly sync then cancelled the rest, as Resume Import did, so the listings still waiting were left out until the next full sync. A full sync is now complete only once every listing it queued has been imported. Products you push, relist or link while it runs are no longer moved to the trash by the clean-up that follows it.
* FIX: Fetch Inventory pressed while a full sync was still reading your eBay listings started it again from page 1, and pressed while the listings it had queued were still importing, it cancelled them. Both are now refused with a notice, and Process Queue runs what is waiting. A scan that has read no page for 30 minutes, or a sync with no progress for that long, can still be started again.

**Pushing to eBay**
* FIX: Verify showed every eBay fee in dollars, whatever your eBay site. It now shows them in the currency of your Primary eBay Marketplace.
* FIX: A product with Item Type "All Other" in a Coins & Paper Money category, such as a share certificate, bond or banknote, was pushed with coin item specifics (Certification, Grade, Year, Circulated/Uncirculated). It no longer is. Products with any other Item Type are unchanged.

= 3.27.4 - 2026-10-16 =
**Photos of deleted products no longer fill the disk**
* NEW: When a product is deleted for good (the Trash emptied by you, or by WordPress after 30 days), the photos the plugin downloaded for it are removed about 15 minutes later, with every resized copy. Photos you uploaded, eBay stand-ins and any photo still in use are kept: by a product or variation, a category or brand, a post, page or description (Flatsome's UX Builder pages included), a theme's or page builder's layout, one of WordPress's own widgets, or the site's logo, icon or header.
* NEW: Image Cleanup can check for photos left behind by products deleted before this version, and how much space they take. Nothing is deleted by checking; they are removed in the background when you press the button. Products already in the Trash when you update keep their photos until then.
* Not seen: a photo another plugin keeps only by its number in a place of its own (a slider's or swatch plugin's settings, say), or one shown from an address outside /uploads/. Such a photo is removed about 15 minutes after its product is deleted for good, as well as by Image Cleanup's button: if you use such a plugin, ask your developer to keep them (see changelog.txt), and check before removing leftovers.
* FIX: Deactivating the plugin while WooCommerce is inactive no longer stops with a critical error, leaving the plugin active and its background jobs scheduled.

**Photos downloaded from eBay**
* FIX: Photos are now named after their product and eBay's number for the picture instead of s-l1600-12.jpg, and a name your Media Library still uses is never given to another photo, so a media offloader such as bunny.net's can no longer put one product's photo on another.
* FIX: Each photo is marked as the plugin's the moment it is created. One your host stopped part way through is finished next time instead of downloaded again, and Image Cleanup no longer takes it for one of your own.
* Photos from 1,537 to 2,048 px (eBay's Original size is 1,600 px) no longer get WordPress's 1536 px copy, which only repeated the photo itself: about a quarter less disk for each. Shoppers see the same photos. Your own uploads are unchanged, and a downloaded photo over 2,048 px, or a GIF, keeps the copy.

**A push your host stops part way is no longer lost**
* FIX: A push your host killed after eBay had created the listing left no trace, so pushing again would list it twice. It is now logged, the product is marked as not finished, and both say to use Link with the item number instead - or, for a product linked to a listing that had ended, to Unlink it and Link the new one. A push that stops with an error once eBay has made the listing is treated the same way. The warning stays until the product is linked - by you, or by the sync when it finds that listing by the product's SKU - or a push of it finishes.
* FIX: The end of a bulk push counted one push too many, and said "complete" even when a push had died. It now says how many did not finish, and which.
* FIX: "Remove sold products" could trash a product you had pushed from WooCommerce when it sold out while a re-push was queued, or after eBay refused one. A product your pushes have listed is now kept.
* FIX: Auto-Relist, Relist and Push on the Listings screen, and the coin-listing notice's button, now leave out a product whose last push is under way or did not finish, which they could list twice.

**Another plugin's save loop no longer takes the sync down**
* FIX: Another plugin that saves a product again each time it is saved made every save start another, until the sync ran out of memory. While TCGiant saves a product, such a loop is now stopped after five rounds by skipping the callback that saved again; the product is still saved, and the log names the plugin.
* FIX: Memory the sync lets go of between listings is now handed back instead of still counting against PHP's limit, and the line logged when a run is killed gives the memory PHP had really taken.

= 3.27.3 - 2026-10-14 =
**Syncs dying inside a single listing on WordPress.com**
* FIX: On WordPress.com (and other hosts on Automattic's memcached object cache), every sync run could die inside the first listing it started, at the memory limit. Something on the site read thousands of posts while that listing's product was saved, and the cache kept a copy of each until the request ended. The sync now watches the cache while it imports, and when one listing has taken memory well past where it started and past half the limit, it empties those copies part way through. The values stored in memcached are untouched. The log says when that gave memory back, and on which listing.
* FIX: Any persistent object cache's copies are now released before every listing, the first included, not every tenth - in Fetch Inventory too.
* A run that stops because memory is running short no longer has its next run picked up in the same request.
* The log line written when a run is killed now says which step of the listing it was on, when the listing began and at what memory, which WordPress hooks were running, and what the object cache held.

= 3.27.2 - 2026-10-13 =
**A sync working through a backlog keeps going, and says so**
* FIX: A delta run the host ended without a PHP error handed nothing on, so each one cost the sync an hour. It now hands on straight away.
* FIX: When eBay could not be read for a listing (calls used up, a timeout, the token or relay down), the delta moved past it and marked the window read, losing those changes. It now keeps its place and tries again later. Only a listing that fails three runs in a row while eBay answers other calls is moved past, and listed on Stock Review.
* FIX: Emergency Stop pressed while a delta run was part way through could be undone by that run. It now holds.
* FIX: The "not reaching your shop" notice gave any job's death as the reason, such as a photo download. It now gives only the sync's own.
* NEW: While the sync works through a backlog, the notice says so in yellow, with how far it has got. It turns red, with the reason, when the sync stops moving; when eBay refuses the shop's connection it says to reconnect, and reconnecting sets the sync going again at once.
* FIX: The image batch now stops between photos when its time is up, instead of overrunning on a product with many photos until the host ends the request. Stopping part way is not a failed attempt. A killed batch is followed five minutes later, not sixteen.
* FIX: A product whose photos were fetched over several batches no longer shows its main photo twice, and one that already does is put right.
* FIX: A photo download timing out "after 30403 milliseconds" is no longer taken for a missing photo.
* FIX: Photos kept outside eBay's servers get the same 30 s download limit as eBay's.
* FIX: Long syncs stop running out of memory on WordPress.com: the delta, the scan and the image batch clear the memcached cache's per-request records, and WordPress's query log under SAVEQUERIES, between items.

= 3.27.1 - 2026-10-13 =
**eBay sales now come off your shop on every connected shop**
* FIX: 3.27.0's per-sale stock check only ran if "Reduce WooCommerce stock on eBay sale?" was Yes, which it is not by default. It now runs for every connected shop, and can only lower stock.
* That setting now only decides whether an eBay sale reduces a product not linked to an eBay listing.

= 3.27.0 - 2026-10-12 =
**The sync could restart the same batch of changes for ever**
* FIX: A run your host stopped part way through a batch had recorded nothing, so the next began the batch again - on some hosts every hour, for ever, and no sales or new listings reached the shop. The sync now notes its place before every listing.
* A listing that stops the sync every time is tried twice, then stepped over, given a stock check of its own and listed on Stock Review.
* Runs now stop inside your host's limits and hand over, instead of being killed. A batch is read from eBay once.
* The log now says when your host stopped a run, and on which listing. Your screens say so if eBay's changes have not been read for a day.
* FIX: PHP 8 hosts that disable set_time_limit() stopped every sync on its first line.

**Items sold on your website could go back in stock**
* FIX: An ended eBay listing set stock from eBay's figures, which never include website sales - so a coin sold on the website went back on sale. An ended listing can now only lower stock.
* NEW: Stock Review lists products this may already have happened to, with the website order beside each: set them to 0, or keep a genuine restock. Relist and Push wait until you have looked.
* If you sell only on eBay: a higher figure eBay reports at the end is no longer applied automatically - Stock Review lists it with a button to use it.

**eBay sales now come off your shop even when the sync is behind**
* FIX: Each eBay sale of a linked product now gets its own stock check within minutes. It can only lower stock.

**Relisting**
* FIX: Relist relisted sold-out and trashed products at their original quantity. Relist and Auto-Relist now check with eBay first, send your shop's quantity, and record the new end date. A restock after a sell-out is now relisted normally. A push or relist never trashes a product.

**Also**
* FIX: A full sync now records when it started, so changes during it are not skipped. Empty address fields on imported eBay orders no longer become "Array". The image downloader no longer gets stuck on one product, and a photo download is capped at 30 seconds.

= 3.26.1 - 2026-10-09 =
**Having the dashboard open could restart the sync**
* FIX: The dashboard took a sync working through a batch for finished, marked it complete ("Sync complete! ... out of 0 total") and the next scheduled sync started the batch again. On a large shop that could keep it from ever reaching the newest sales.
* FIX: Syncing items by hand moved the regular sync's starting point to the present, so changes since its last run were never read. It no longer does.

= 3.26.0 - 2026-10-09 =
**New listings stopped arriving on some hosts**
* FIX: On shops with large listings - HTML description templates, or many variations - the scheduled sync could run out of memory reading what had changed on eBay, and repeat that on every run, so new listings stopped arriving. It now checks the size of eBay's answer first and asks for a shorter period when it is too large, and reads each answer with about half the memory.
* A run your host stops is noticed by the next one, which asks for less instead of repeating it for ever. A timeout from eBay is handled the same way.
* FIX: eBay sends at most 3,000 changes at a time and silently left out the rest. That period is now read again in shorter pieces.
* FIX: A listing that sold again mid-batch could make the sync skip the next one for good. It now resumes by eBay item number.
* A sync that has fallen behind now catches up straight away rather than one piece per scheduled run, within a share of the day's eBay allowance.
* eBay.de, .fr, .it and .es: eBay's "too many results" message is now asked for in English, so it is recognised.
* FIX: Emergency Stop pressed while the sync was reading from eBay now actually stops it.

**Syncs restarted or stuck, depending on your timezone**
* FIX: The check for a stalled sync read local time as UTC. In the Americas a running sync was restarted on every scheduled run and a large batch could never finish; east of UTC a dead one was waited on for hours. It now behaves the same everywhere, and a sync still waiting in a slow queue is no longer mistaken for a stuck one.

= 3.25.0 - 2026-10-08 =
**Sold items not being removed**
* FIX: A product whose eBay listing sold out was often left in your catalogue with its stock set to zero. Three parts of the plugin notice a listing has ended and only one could remove the product, so whichever noticed first decided whether it happened. All three can now remove.
* NEW: Stock Review lists any products this missed and offers to move them to the trash - shown and counted first, nothing removed until you press the button.
* When a sold-out product is deliberately kept, the log now says why. All six reasons used to be silent.
* Note: products you push to eBay from WooCommerce are still kept when they sell out, because they are your own catalogue entries. Unchanged, but no longer silent.

**The Auto-Sync Interval said Disabled when it was not**
* FIX: If you had never set it, Settings showed "Disabled (Manual Only)" while the plugin was syncing hourly - and pressing Save switched it off for real. The screen now shows what is actually running.

= 3.24.0 - 2026-10-05 =
**Your attributes are no longer overwritten**
* FIX: Attributes set in WooCommerce were wiped whenever an existing product was re-imported from eBay - which includes every sale, because a sale triggers a sync. Global attributes went too. This was not a setting anyone had wrong: attributes were the one field with no "who wins" switch.
* Global attributes are now never overwritten, whatever your settings say. eBay sends item specifics as plain text, which cannot safely fill in a global attribute, so yours is always the better record.
* Plain custom attributes are replaced only where eBay sends one of the same name. Anything else stays exactly as it is, in the position you put it.
* NEW: An "Overwrite Attributes" switch on the Settings page, alongside Title, Description and the rest. It starts off.

= 3.23.0 - 2026-09-30 =
**Monthly subscribers were being recorded as annual**
* FIX: The plugin only ever recognised Lifetime and Annual and treated everything else as Annual, so every Pro Monthly subscriber was reported under the wrong plan. It now recognises the plan properly, with the renewal date as a fallback if plans are ever renamed.
* Existing subscriptions correct themselves: the plugin re-reads the plan whenever it checks a licence is still valid, which it never used to do. Nobody needs to re-enter a key.
* FIX: A plan that genuinely cannot be identified is now reported in the activity log rather than quietly assumed to be the middle tier.

**Leaving properly**
* A shop that removes the plugin is now taken out of the eBay deletion notices we forward, instead of being sent them indefinitely. Nothing could take a site off that list before, and a former customer had to write in and ask.
* Tick "delete my data on uninstall" before removing the plugin and the site tells us on its way out. Deactivate or delete it without that and we notice anyway: a site whose deletion route has answered "not found" for a full day is set aside.
* Nothing is given up on. A site that has been set aside is still tried hourly and starts receiving again the moment it answers, reconnects, or refreshes its eBay token. Only "not found" counts towards being set aside - a security filter, a server error or an outage never does.

= 3.22.0 - 2026-09-22 =
**Sorting by "Ends / Ended" emptied the list**
* FIX: The previous release added that column but never actually created it in the database, so sorting by it showed no listings at all. Updating repairs it, with nothing to do by hand.
* An upgrade that adds a column now checks the column is really there before recording itself as done, and a missing column costs that one sort rather than the whole list.

**Seeing how long a listing has been running**
* NEW: A sortable "Listed" column showing the date eBay started the listing and how many days ago that was. This is eBay's date, not the WordPress publication date - a product can sit in WooCommerce for years before it is ever listed.
* Useful for rotating stock: sort by Listed and the listings nearing the end of their run come to the top.
* Listings already on eBay pick up their start date the next time the plugin reads them from eBay - the scheduled sync does this on its own, or run an import to fill them in now. Anything unknown shows a dash rather than a guess.

= 3.21.0 - 2026-09-21 =
**The Ended tab showed stock that had already sold**
* FIX: Items that had sold showed a quantity beside them while the product itself correctly showed none. The column was only written when a listing was pushed, imported or linked, so nothing updated it when something sold. Qty and Price now read your WooCommerce stock and price as the page is drawn.
* FIX: Linking a product to a listing already on eBay recorded the quantity the listing was created with instead of what was left of it, so linking to something already sold recorded one permanently. It now subtracts what sold.

**Knowing when a listing ended**
* NEW: An "Ends / Ended" column you can sort by. Every column is now sortable and says so, sorting returns you to the first page, and the search box and type filter no longer undo each other.

**Fixed price listings run until cancelled**
* eBay stopped offering fixed-length fixed-price listings in March 2019, so Good 'Til Cancelled is the only option offered. A saved 30 Days keeps working exactly as before - eBay was already treating those listings that way.
* FIX: 60 and 90 Days were offered for fixed price and then refused at push time. eBay accepts neither, and they are gone.

**Doing things to listings in bulk**
* NEW: Change listing format and Check before pushing, both from the Listings page.
* NEW: Bulk actions can apply to every listing matching your filters, not only the twenty on screen.
* FIX: The Listings, Stock Review and Image Cleanup screens now load their stylesheet.

= 3.20.0 - 2026-09-16 =
**Connecting an eBay account failed for anyone starting fresh**
* FIX: From 10 September, a shop connecting an eBay account for the first time was told the tokens could not be collected because the request was invalid. The request was fine - our connection service had moved to a second address the week before and could no longer see its own records there, so when asked for the tokens it was holding it gave the answer it uses for a malformed request. Nothing done at your end would have changed it. Repaired on our side; no update is needed to benefit from it.
* Accounts already connected were unaffected throughout, because renewing an existing connection does not need the records that had gone missing.
* FIX: The plugin now falls back to the older address when the new one answers with a failure, not only when the request never arrives or is answered by a security filter. A problem at one address costs a wasted request rather than stopping a shop connecting.
* FIX: The connection test no longer reports a route as healthy when it answers but cannot reach its own records - which is what it did for every shop that could not connect.

= 3.19.0 - 2026-09-10 =
**Shops that could not connect at all**
* FIX: Some shops could not connect to eBay however many times they tried. Their server's requests were reaching us, but a security filter at our hosting answered them with a page asking the caller to run JavaScript - which a browser can do and a server cannot. The filter chooses by internet address, and reputation systems classify shared hosting and home broadband ranges through no fault of the shop on one, so nothing you could change would have helped.
* Connecting now uses an address set aside for it and exempt from that filter, falling back to the previous routes if it cannot be reached, so nothing that works today is put at risk.
* The connection test now reports on both addresses and checks the name and certificate of the one actually used.

= 3.18.0 - 2026-09-09 =
**Condition, per product**
* FIX: The per-product condition box has been missing since v1.5.1, which left anyone not selling cards or coins with one condition for their whole catalogue. It is back on the product's eBay Listing tab.
* FIX: With no box rendered, Push and Verify were still posting that field empty and overwriting anything stored.

**The readiness list stops guessing**
* FIX: The condition line was a green tick whatever the condition was, including codes eBay no longer publishes.
* NEW: If your settings send package weights and a product has none, the list says so - as a note, not a failure.

**A category eBay will not accept**
* FIX: The Settings category browser offered the parent category you had just opened. eBay takes only bottom-level ones, so that produced an error with nothing to explain it. The link is gone, and eBay's refusal is now explained if it happens.

**A smaller download**
* The .org listing banners and documentation screenshots no longer ship inside the plugin. Nothing read them, and they were about seven tenths of the file.

= 3.17.0 - 2026-09-09 =
**The Listings screen works**
* FIX: TCGiant Sync, Listings has been empty on every site since it was added - it reads a table that was never created, because the plugin asked WordPress to create it at a moment WordPress had already gone past. The table is created on update and existing linked products are filled in behind you, a few hundred at a time.
* FIX: Pushing a product now puts it on that screen. Only importing ever did, which put End Listing, Relist and bulk Push out of reach for products the plugin had listed itself.
* FIX: Ending a listing by any route now shows on that screen. The row used to keep saying Active.
* FIX: The empty screen pointed at a "Full Sync" button that does not exist; it names Fetch Inventory now.

**Listing something eBay already has**
* NEW: Link a product to an existing eBay listing by item number, on the product's eBay Listing tab. Pushing then updates that listing instead of creating a second one. We confirm with eBay that the listing is on your account first, and Unlink sits beside it so a mistake can be undone.

**Two faults the new table would have exposed**
* FIX: Automatic relisting would have relisted trashed and draft products onto eBay.
* FIX: Relisting an auction recorded it as Fixed Price and blocked the next push. An update now writes only the fields it was given.

= 3.16.0 - 2026-09-08 =
**See what eBay requires before it refuses the listing**
* NEW: An Item Specifics section on the product's eBay Listing tab. It asks eBay which item specifics your category requires and shows each one with the value that would be sent, where it came from, and whether it is missing - and lets you fill in the gaps, choosing from eBay's own list of accepted values where it publishes one.
* Nothing is asked of eBay during page load; the section checks when opened and the answer is cached for a week. If eBay cannot be reached it says so rather than reporting all clear.
* Values entered there are stored with the listing settings rather than added to your WooCommerce attributes, so nothing new appears on your shop front. Attributes are still read; a value entered here takes precedence over an attribute of the same name.
* The readiness list gained a line for item specifics, which reads "not checked" until you look.

= 3.15.0 - 2026-09-08 =
**Changing a listing between Auction and Fixed Price**
* FIX: A listing could not be moved from Fixed Price to Auction or back, by any route - pushing, ending first, or the bulk format action. A push that replaced an ended listing still used the calls belonging to the format that had just ended, so eBay refused it. The replacement is now created in the format you chose.
* FIX: Where the format set on a product disagrees with a listing that is still live, the push now stops and says which listing to end and where, instead of passing on eBay's own refusal. Only a choice made on the product counts, so pushing price changes to imported auctions is unaffected.
* FIX: The format created is now recorded on the product straight away, so the next update is sent through the matching eBay call.

= 3.14.1 - 2026-09-05 =
**Internal restructuring - nothing changes for you**
* Four pieces of the plugin moved into files of their own, cut out and placed whole, as groundwork for editions built from one source. No setting, behaviour or listing is affected.

= 3.14.0 - 2026-09-05 =
**Package weight and size now go to eBay**
* NEW: Pushing a product can send its WooCommerce weight and dimensions with the listing. Off by default - turn it on under Push to eBay Settings if your eBay shipping policy calculates postage by weight.
* Sent in your eBay site's system (lbs/oz or kg/g), converted from your store unit with nearest rounding, which is stable across repeated syncs where rounding up was not.
* Variable products use the heaviest published variation.
* A weight cannot be removed from a live listing by blanking the field; set the correct one instead.

**Verify names missing item specifics**
* FIX: Verify now runs the same required-item-specifics check as Push, naming what is missing before eBay is contacted.
* FIX: A failed lookup of a category's required specifics is now logged instead of silently reading as "none".

= 3.13.2 - 2026-09-05 =
**Weights and sizes outside the United States**
* FIX: Listings on metric eBay sites (UK, Germany, Australia and others) imported as pounds, ounces and inches - 0.6 kg became 17.01 kg, 10 cm became 25.4 cm. The system is now read from the listing itself, which needs no setting.
* A marketplace that was never set is now filled in from your listings. It also decides which eBay site and currency you push to.
* Run a sync after updating to put corrected figures back over any that were wrong.

**Setup wizard**
* FIX: Step 1 waited for a licence that could never register as active, so setup could not continue past it. It now continues once eBay is connected; a licence is optional.

= 3.13.1 - 2026-09-02 =
**Selling an item no longer ends its eBay listing**
* FIX: With stock management turned off on a product, selling one on your website could end that product's eBay listing. There is no quantity to read for those products, and the missing figure was treated as zero — the signal to end a listing.

**Item condition**
* FIX: Three options were labelled one rung off eBay's scale — "Very Good" sent Used, "Good" sent Very Good, "Acceptable" sent Good. Live listings are unchanged; only the name shown in Settings changes.
* Added New other, New with defects, both Refurbished grades and For parts or not working.
* The grades eBay only allows on books, film, music and games are now grouped separately.

**Titles**
* FIX: Ampersands, apostrophes, hashes and asterisks were stripped from titles. "Base Set #4" became "Base Set 4".

**Quantity**
* Products with stock management off now list a quantity you choose rather than always 1. New setting, defaulting to 1.

**Uninstalling**
* FIX: A leftover backup folder stopped uninstall clearing scheduled jobs.

= 3.13.0 - 2026-09-01 =
**Deleting the plugin no longer deletes your settings**
* Removing the plugin used to take its own records with it: your settings, your eBay connection, and the links recording which product came from which listing. Those links cannot be rebuilt, so a later sync would re-import products it already had.
* They are now kept unless you ask for them to go. New setting: "Also delete the settings and eBay links?", set to No.
* Products and orders were never deleted by this and still are not.
* Deleting one version of the plugin now leaves any other installed version completely alone.

**Fixes to what uninstalling clears**
* FIX: Products queued to be pushed to eBay were never cancelled — the plugin cancelled a job by a name it has never used.
* FIX: The weekly full sync added in 3.12.0 was not cleared either.

**Reporting**
* FIX: Pushing products sent one report per product — five thousand requests for a five thousand product push, arriving at the same place your site renews its eBay connection. Now one report per sync.
* Reporting can be switched off with the TCGIANT_SYNC_DISABLE_TELEMETRY constant or the tcgiant_sync_telemetry_enabled filter.
* The report is signed with the key your site was issued when it connected.

**eBay account deletion**
* FIX: Deletion messages passed on to your shop were signed with the wrong key, so every shop rejected them and nothing noticed. They are now signed correctly.
* Shops that connected before per-site keys existed had one invented locally, which could never match. Press Connect to eBay once if yours is affected.

**The connection test**
* The test now only contacts an unrelated site when our own addresses have already failed, which is the only case where it changes the verdict.

= 3.12.0 - 2026-08-30 =
**Sold items now leave your shop on their own**
* Products are removed when their eBay listing sells out, without waiting for a manual full sync. Until now only a full sync did this, so stores on the scheduled sync kept sold items on the shelf.
* Only listings that actually sold out. One that ran out of time or that you ended yourself keeps its product and any unsold stock.
* Products you pushed to eBay yourself are never removed, and neither is anything in your Preserve Categories.
* Removed products go to the Trash, so anything can be restored.
* New setting if you would rather it did not: "Remove products when their eBay listing sells out?"

**A weekly full sync**
* A complete sync now runs weekly. The ordinary sync only sees the last 48 hours, so listings that ended while a site was unreachable were never noticed again.
* Respects your Auto-Sync setting — nothing runs on its own if you have that disabled.

= 3.11.1 - 2026-08-30 =
**Free tier**
* FIX: Going over the free product limit still stopped syncing altogether. 3.7.12 was meant to fix this and did not — it corrected the checks inside the import loops, but every way into those loops still refused before reaching them.
* A store over the limit received nothing at all: no stock, no prices, no ended listings, and no removal of products whose listings had finished.
* All four ways of starting a sync now run; only new listings are held back.

= 3.11.0 - 2026-08-28 =
**Connecting to eBay**
* Groundwork for stores whose hosting address is judged badly by security software in front of our service, where neither host can resolve it. The plugin can now be pointed at a different way of reaching us.
* Only ever used after both ordinary routes have been answered with a browser check. Stores that connect normally never touch it.
* No alternate address is set in this release, so nothing changes for anyone yet.
* The connection test reports on that route too, when one is configured.

= 3.10.0 - 2026-08-28 =
**New: Image Cleanup**
* NEW: An Image Cleanup page that finds products holding duplicate copies of their own photographs and puts the originals back.
* The downloaded copies had replaced your pictures as the product image and gallery, so deleting whatever was unused would have deleted exactly the wrong ones.
* Your photographs are restored first, and only then are the copies removed. Nothing you uploaded is ever deleted.
* Both sets are shown as pictures before you press anything.

= 3.9.5 - 2026-08-28 =
**Images**
* FIX: Photographs you uploaded were downloaded back from eBay and attached a second time shortly after a push — a duplicate of every picture named -1-1.jpg beside your -1.jpg, with no author, because a background task created them.
* Your own pictures are now recognised as yours and left alone.
* Products imported from eBay are unaffected and still download their pictures as before.
* "Overwrite Images" still takes precedence if you want eBay’s copies to win.
* Duplicates already created are not removed automatically. They are the ones with no author, added minutes after a push.

= 3.9.4 - 2026-08-28 =
**Connecting to eBay**
* FIX: The plugin identifies itself when contacting us rather than arriving as a generic WordPress client.
* FIX: Calls are spaced a couple of seconds apart rather than sent in quick succession — several requests inside a second is the shape automated abuse takes, and protection in front of our service was answering it with a browser check the plugin cannot pass.
* The connection test was the worst offender, firing four checks in about a second. The tool built to diagnose this was provoking it. It now paces itself.
* Stores connecting normally wait for nothing; the pause only applies after an attempt has been interrupted.

= 3.9.3 - 2026-08-28 =
**Connection test**
* The test can now identify when the fault is ours, and says so rather than leaving you to work it out.
* A reply arriving at all proves whatever answered held a certificate your server trusts for our name, and that cannot be held without the private key that exists only on our equipment. So if your requests reach our address over a verified connection presenting our own certificate, the interruption is inside our hosting.
* In that case it tells you there is nothing for you or your host to change, and asks you to send us the result.

= 3.9.2 - 2026-08-28 =
**Connection test**
* The test now reports which security certificate your server receives from our address, with its fingerprint.
* This settles who is interrupting a connection, which no earlier check could. A reply arriving at all proves whatever answered presented a certificate your server trusts for our name — so either it holds our real certificate and stands at our end, or something on your network is decrypting traffic and impersonating us.
* Nothing is sent by the check; the connection is opened to look and closed again.

= 3.9.1 - 2026-08-28 =
**Connection test**
* The test now reports which address your server thinks ours has. A server that looks our name up wrongly produces exactly the same readings as one being blocked, while its requests quietly go somewhere else entirely.
* If the name resolves to a private address, or to your own server, it says so: the requests never left, and no firewall is involved.
* FIX: A successful name lookup could be counted as the connection service having answered.

= 3.9.0 - 2026-08-28 =
**Connection test**
* You can now see the whole of whatever answered, on screen, with a Copy button — the summary is trimmed to stay readable and the log keeps one line, so there was previously no way to send us the full reply.
* Every response header is recorded now, rather than a handful chosen in advance. Set-Cookie was among the missing ones, and it usually identifies a security product more clearly than anything else in the exchange.
* Cookie names are kept because they identify the product; cookie values are not recorded.

= 3.8.9 - 2026-08-27 =
**Connection test**
* The log now records the address the intercepting page loads its icon and scripts from — that address belongs to whoever runs the equipment, and identifies them.
* It was previously lost, because the 300-character excerpt cuts off at exactly the point that address begins.
* This settles cases where two parties each check their own equipment, find nothing, and are both being truthful.

= 3.8.8 - 2026-08-27 =
**Connection test**
* FIX: When traffic to us specifically was being stopped, the test told you to take it to your host. It cannot tell whose equipment is responsible — a rule at your end and a rule at ours look identical from where it stands.
* It now says so and asks you to send the result to us first, so we can rule out our own end before you approach your host.

= 3.8.7 - 2026-08-27 =
**Connection test**
* The test now also tries one address that is nothing to do with us — asking only our own addresses could never separate "cannot reach us" from "cannot reach anything", and those have different owners.
* If unrelated sites answer while all of ours are intercepted, the block is aimed at us specifically. If nothing gets out at all, the interference is general. The test now says which.
* The check sends nothing about your site and runs only when you press the button.

= 3.8.6 - 2026-08-26 =
**Connection test**
* The test now checks a third address: the one used to report sync totals. It has nothing to do with connecting, which is why it helps — it separates a server that cannot reach us at all from one that reaches us fine but has the connection requests singled out and stopped.
* Those need different fixes, and the test now says which it is rather than reporting both as "cannot reach".
* Nothing is written or recorded by the check.

= 3.8.5 - 2026-08-26 =
**Navigation**
* The tabs on each page now list the same pages as the menu on the left, in the same order — Listings and Stock Review were missing from them.
* Listings and Stock Review now show the tabs too. They had none, so the only way off those pages was the left-hand menu.
* The tabs wrap onto a second line rather than overflowing on a narrow window.

= 3.8.4 - 2026-08-26 =
**Stock Review**
* FIX: Settling a product whose listing ended without selling looked like it did nothing. It worked correctly — eBay reported the item unsold, so the stock was rightly left alone — but the product still matched "ended and showing stock" and stayed on the list.
* The screen now remembers what it has already checked with eBay, so anything settled leaves the list either way.
* If the listing goes back up for sale that is forgotten, so it can be reviewed again if the new listing ends badly.
* FIX: A product is only recorded as settled once the new quantity is confirmed saved. If something else on the site blocks the change, it stays on the list and the log says so.
* The quantity is confirmed before the in-stock status is touched — previously a failed quantity write still left the product marked out of stock, removing it from the one list that could have caught it.

= 3.8.3 - 2026-08-26 =
**eBay connection controls**
* The connection card now reads Connect to eBay, Test connection, Disconnect — clearing action last.
* FIX: A part-finished connection left a site looking unconnected while still holding leftover details, and the button to clear them was hidden in exactly that state. It now appears as "Reset connection" whenever there is anything to clear.
* FIX: Disconnecting left a half-finished handshake in place, which is what makes the next attempt come back refused. It is now cleared too, so reconnecting genuinely starts fresh.

= 3.8.2 - 2026-08-26 =
**Knowing why a connection failed**
* NEW: A "Test connection" button on the Settings page. It asks whether your server can reach our connection service, and names whatever answered if something is in the way — which is the detail your host needs.
* FIX: If eBay sent you back without completing the connection, nothing said so; the page looked unchanged, which reads as the button doing nothing. The reason is now shown on screen and logged.
* FIX: The dashboard showed a red dot and the word "Error" with no reason, which lived only in the log. It now says what stopped the last run.
* Reaching the free product limit and stopping a sync by hand now explain themselves too.
* Pressing "Connect to eBay" is recorded in the log, so it is possible to tell whether the button reached the site at all.

= 3.8.1 - 2026-08-25 =
**Connecting to eBay**
* FIX: Some hosts run security software that challenges the request the plugin makes to collect your eBay tokens, answering with a "checking your browser" page. That page expects a browser to retry after passing a check, which the plugin cannot do — so affected stores could never finish connecting, however many times they tried.
* The plugin now retries the same request by a route those filters do not object to. Stores that were already connecting are unaffected and make exactly one request as before.
* Token renewal takes the same route, so a store that connected while the filter was quiet no longer breaks at its first renewal.
* If both routes are blocked, the log still names the server that answered.

= 3.8.0 - 2026-08-24 =
**New: Stock Review**
* NEW: A Stock Review page listing any product whose eBay listing has ended but which still shows stock, with a button to settle them from eBay. This is the recovery step for anything sold before 3.7.11.
* Settling asks eBay what each listing held and what sold, then sets your stock to the difference — sold out leaves nothing, while a listing you ended yourself keeps whatever was unsold.
* Where eBay will not report the figures, your stock is left alone rather than guessed at. Nothing changes without you pressing the button.
* An admin warning now appears when products are in this state, because the failure is otherwise silent.

**Stock checking**
* The weekly stock check now also reports ended listings that still show stock — it could only see live listings before, which is exactly where this fault does not appear.
* The weekly check is now a visible setting. It was always on with no way to turn it off.
* A listing that has run its course is now settled even when the product does not track a quantity.

= 3.7.12 - 2026-08-24 =
**Stock**
* FIX: The hourly ended-listing check marked products Ended without settling their stock, so a sale that ended a listing could still leave the item showing as available. 3.7.11 fixed this in the scheduled sync; this fixes the same fault in the hourly check. Both now share one rule and cannot drift apart again.
* A listing whose run has expired has its stock settled before being marked Ended. If eBay will not report the figures, the log says so and your stock is left alone rather than zeroed on a guess.

**Free tier**
* FIX: Going over the free product limit stopped the sync completely rather than just declining new imports — stock, prices and ended listings all stopped updating on products already imported.
* The limit now caps how many products a store holds. Products already imported keep syncing normally; only new listings are held back. Queued imports are no longer cancelled, as that queue carries updates to existing products too.

**Performance**
* The free-limit check counted every product on the store once per listing. It now runs at most once per sync, and not at all on Pro.

= 3.7.11 - 2026-08-24 =
**Stock**
* FIX: Selling an item on eBay did not reduce its WooCommerce stock when the sale ended the listing. A listing with one of something ends as soon as it sells, so this affected every single-quantity listing — for coins, cards and other one-off items, that is all of them.
* The plugin recorded the listing as ended but left the stock alone, and the separate post-sale stock adjustment had been switched off for eBay-linked products because the ordinary sync sets the quantity from eBay. True of a running listing; false of an ended one, which is never re-imported.
* Stock is now settled from eBay's own figures whenever a listing ends — sold out leaves nothing in stock, while a listing you ended yourself keeps whatever was unsold.
* Items sold while this was happening will still show in stock and need correcting by hand. Look for products marked Ended that still show a quantity.

= 3.7.10 - 2026-08-24 =
**Connecting to eBay**
* When a web page is returned instead of data during connection, the log now records which server produced it, plus the page title and its opening characters.
* Saying that "something" intercepted the request left both the merchant and their host searching with nothing to go on, and both could honestly report their own end looked fine. The reply itself carries the answer — our connection service runs LiteSpeed, so a page from anything else came from in between, and such pages usually name the product that produced them.

= 3.7.9 - 2026-08-21 =
**Syncing**
* FIX: Syncing could stop permanently on a busy store — the reason new listings were still not arriving. eBay refuses to return more than 3000 changes at once and asks for a shorter period instead. The plugin always asked for the same 48 hours, so a store with more changes than that was refused every time; and because a failed sync keeps its place rather than skipping anything, the next attempt asked for the same period and was refused again. One store sat five days behind with nothing new coming in.
* The plugin now halves the period and tries again until eBay accepts, exactly as eBay asks. The sync position never moves while this happens, so nothing is skipped.
* Once the backlog clears it returns to the full 48 hours.
* Syncing resumes on its own after updating; run Fetch Inventory if you would rather not wait for the catch-up.

= 3.7.8 - 2026-08-20 =
**New listings**
* FIX: New eBay listings could be absorbed into an existing product instead of added, so the new stock never appeared. This is the remaining half of the 3.6.1 fault, which only covered the case where the older listing was still running.
* When a new listing shared a SKU with an existing product, the plugin assumed a relist and moved that product onto the new listing. Right when the SKU is the seller own reference; wrong when it is a barcode, since one part number covers every listing of that part — so two different items were merged.
* Worst where the eBay SKU is mapped to Bin Location, because the WooCommerce SKU then comes from the barcode. On a store whose listings end and are replaced constantly, it happened repeatedly and silently.
* The plugin now tracks where each SKU came from and only re-points a product when the SKU is the seller own reference.
* After updating, run Fetch Inventory once — absorbed listings will be created as their own products. Existing duplicates (SKU ending in a dash and the eBay item number) are left alone.

= 3.7.7 - 2026-08-19 =
**Connecting to eBay**
* FIX: The activity log claimed the tokens had been collected and then immediately reported that they had not. The success message was written before the result was known; it is now written only once the connection has succeeded.
* A connection blocked before it reaches us is now named as such. If a web page comes back instead of data — what bot protection and security filters return — the log says the request was intercepted, rather than blaming the connection service.

**Logs**
* FIX: A message containing line breaks broke the log. Each entry is one line by design, so the extra lines showed as separate entries with no time or type — an error page quoted in a message became a dozen meaningless rows. Messages are now kept to one line.

= 3.7.6 - 2026-08-17 =
**Connecting to eBay**
* CRITICAL: Fixed a fatal error that could take a site down while connecting or reconnecting an eBay account. When the final step failed, the code meant to report the problem contained a typing mistake and crashed instead, leaving a broken WordPress admin recoverable only over FTP. Reloading reproduced it.
* Affects 3.7.0 to 3.7.5, and only when the connection step failed for some other reason — which is why most stores never saw it.
* The message now reports what actually went wrong, and no longer uses the mechanism that failed: an error handler is the last thing that should be able to break.
* If affected, update and connect again — the real reason for the failure will now be shown on screen and in the activity log.

= 3.7.5 - 2026-08-17 =
**Product screen**
* NEW: The eBay panel on a product now says whether the listing is still live. An ended listing looked identical to an active one, so there was no way to tell from the product that it had finished — whether you ended it yourself or it ran out.
* Listings carry an Active or Ended badge; an ended one shows when it finished and turns amber rather than green.
* An ended listing also explains that pushing will create a new listing with a new item number, since eBay does not allow an ended one to be revised. That was always the behaviour, it just was not stated.
* The product screen and the Products list now decide "ended" the same way and can no longer disagree.

= 3.7.4 - 2026-08-12 =
**Installing**
* FIX: A second copy of the plugin left in place would take the whole site down. Two copies in wp-content/plugins — the normal folder plus something like "tcgiant-sync-2" from an interrupted manual install — both tried to set up the same things and PHP stopped dead, taking out the WordPress admin too. The only way back was to delete a folder over FTP, and reinstalling brought it straight back because the other copy was still there.
* The second copy now stands aside quietly and the site keeps working, with an admin notice explaining which folder to remove.
* Currently affected: delete every TCGiant Sync folder from wp-content/plugins, then install this version fresh. Settings, connection and synced products live in the database and are not affected by removing the folder.

= 3.7.3 - 2026-08-12 =
**Stock**
* FIX: Selling a variation in WooCommerce did not reduce its stock on eBay. An item number names the listing but not which variation within it, and eBay needs the variation SKU as well — which the plugin was not sending, so the stock change had nothing to land on.
* Affects older listings created directly on eBay. Listings managed through eBay's inventory system were already handled correctly.
* The SKU is sent only for products that really are variations — on an ordinary listing eBay only accepts one if the listing was set up to be tracked that way.
* Nothing to do; the next stock change on an affected product syncs as it should.

= 3.7.2 - 2026-08-12 =
**Auto-relist**
* FIX: Auto-relisting a listing with variations would have relisted it empty. eBay relists those through a different call from ordinary listings, and the plugin used the ordinary one — which eBay accepts, recreating the listing and silently discarding every variation, then reporting success. Same fault fixed for pushing in 3.7.1, in the last place it still applied.
* Only stores with "Auto-relist ended listings" on and variable products were exposed.
* FIX: Auto-relist skipped its own stock check on variable products, which do not usually track stock themselves — their variations do. Sold-out variable products were being sent to eBay and refused. They are now left alone.

= 3.7.1 - 2026-08-12 =
**Variable products**
* FIX: "Overwrite Price" was ignored for variations. It has always been respected for ordinary products, but variation prices were written from eBay on every sync whatever the setting said — so prices set in WooCommerce were undone hourly, and turning the setting off changed nothing because it was never consulted. Variations now follow the same rule. A variation created for the first time still takes eBay's price.
* FIX: Changes to variations never reached eBay. eBay handles listings with variations through a different call from ordinary ones, and the plugin used the ordinary one — which eBay accepts, applying everything else and quietly discarding the variations. Prices updated, new variations never appeared, and nothing in the log explained it. Listings with variations, and fixed-price listings generally, now use the call eBay intends.
* Push your variable products again to send the variations that were dropped. Nothing needs re-importing.
* Also fixed: new listings were sent with their duplicate-protection reference twice over.

= 3.7.0 - 2026-08-12 =
**Connecting to eBay**
* Your eBay tokens no longer travel through the browser. Connecting used to finish by sending them back in the web address, which wrote them into browser history and your own server access logs, where they stay — and an eBay refresh token stays valid for months.
* The connection now finishes with a single-use collection slip. Your site exchanges it for the tokens over a direct request no browser sees. The slip expires after fifteen minutes, only answers to the site it was issued for, and is spent the first time it is presented.
* Nothing about your eBay application changes: same keys, same registered address, same sign-in screen. Only the final step between our connection service and your site is different.
* Existing connections keep working and need no action.

**Syncing**
* Catching up on a backlog is now reliable regardless of the order eBay answers in. Work resumes by position in the list of changes, and eBay does not promise to return that list the same way twice — so a resumed run could skip or repeat items. The order is fixed before anything is processed.

= 3.6.2 - 2026-08-12 =
**Syncing**
* FIX: Syncing could stop completely and stay stopped — the real reason new listings were not arriving on some stores. A large batch of changes was worked through in a single request, fetching each item individually; that request times out part way, so the sync never finishes, never records its position, and never clears the "in progress" marker. Every later scheduled sync was then turned away by it. One store was six days behind and falling further.
* Changes are now processed in batches of 40, resuming where the last finished. The position only advances once the whole window is complete, so an interruption costs a repeat rather than a gap.
* A sync showing no progress for 30 minutes is presumed failed and replaced. The file lock always released itself this way; the "in progress" marker did not, and had become the blocker.
* Syncing resumes by itself after updating. Run Fetch Inventory if you would rather not wait for the catch-up.

**Connection**
* FIX: Intermittent "No valid eBay token" errors. The connection service sometimes returned a server warning ahead of its reply, making the reply unreadable, so a valid token was discarded and the site reported itself disconnected. The token is now recovered, and the warning logged so the cause can be addressed.

**Products**
* FIX: Listings whose barcode field holds a stand-in such as "N/A" or "None" were all given that as their SKU and collided with each other. Those values now count as no barcode, and the eBay item number is used instead.

**Logs**
* Times are now shown in your own timezone while the log continues to be written in the site timezone. Hover any time to see what the file recorded.

= 3.6.1 - 2026-08-12 =
**New listings**
* FIX: A second cause of new eBay listings never appearing, separate from 3.6.0 and affecting stores that do not filter by category at all. When a new listing carried the same SKU as an existing product, the plugin assumed a relist and moved that product across to the new listing — so the new stock never appeared as its own product, and the one it took over was detached from the listing it was actually selling and overwritten with the newcomer's title, price and images. Both silent.
* Easy to hit when "eBay SKU Maps To" is set to Bin Location, since the WooCommerce SKU then falls back to the UPC or EAN, and a manufacturer barcode is not unique to one listing.
* eBay is now asked whether the older listing has actually finished before anything is moved. If it is still live the new listing becomes its own product with a unique SKU; if eBay cannot be reached, nothing is moved. Only happens on a genuine SKU collision, once each.

= 3.6.0 - 2026-08-12 =
**New listings**
* FIX: New eBay listings were not appearing in WooCommerce. With category filtering on, items are checked against your chosen categories before import — but the hourly sync asks eBay only for what changed, and eBay often answers with a partial record that omits the category, so those items failed the check and were dropped before the follow-up request that would have identified them. Newly listed items arrive through that route almost every time.
* Items are now looked up in full before being judged, and only when their categories really are missing. If eBay cannot be reached the item is imported rather than dropped.
* If listings are missing, run Fetch Inventory once to collect them.

**Variable products**
* FIX: Variations duplicated on every sync of a variable product, most visibly when one sold. Variations were recognised only by their eBay SKU and eBay leaves that blank on most variations, so every sync built a fresh set and retired the previous one — hidden copies with the same attributes and prices, stock moving to the newest. The "Variation #... is no longer on eBay" lines for variations that were still there were this happening.
* Variations are now recognised by their combination of options. Existing ones are reused; one genuinely removed from eBay is still retired.
* Hidden duplicates already created are left alone — they may be attached to past orders. They are the variations set to Private with zero stock.

**Images**
* FIX: Products given photographs from a completely different listing. On creation the plugin adopts the images of a deleted product with the same SKU instead of downloading again — but a SKU is often a barcode or seller reference shared across listings, so the wrong photographs were taken, and marked finished so nothing corrected them.
* Images are now only adopted when they are demonstrably the same photographs.
* Already affected: turn on "Overwrite Images" under Settings → Import Settings → Data Mapping and run an import from eBay.

**Coins**
* Coin listings pushed before 3.5.6 are still missing their grading details, Certification, Grade, Year and Circulated/Uncirculated on eBay — fixing the code changed what future pushes send, but did nothing for what had already gone out, and nothing about them looks wrong from inside WooCommerce.
* The plugin now identifies those listings and offers to send them again, with a count and one button. No eBay lookups are needed to find them, and the notice clears itself once they are updated. Nothing is sent until you press the button.

**Logs**
* The activity log now states which clock its timestamps use. They have always been in your WordPress timezone, not UTC — if they look wrong, change it under Settings → General.

= 3.5.6 - 2026-08-07 =
**Coins**
* FIX: Coin listings were only recognised as coins when the category was one of five top-level eBay categories. Nobody lists at the top level — a real coin goes in a sub-category such as "Coins & Paper Money > Coins: US > Mint Sets", and those were not recognised, so coin handling quietly did not apply: no grading descriptors, no Certification, Grade or Year, no Circulated/Uncirculated. Only setting Item Type to Coins by hand on each product rescued it.
* The full category path is already recorded when you pick a category, so it is now used. Anything under "Coins & Paper Money" counts as coins at any depth. Setting Item Type by hand still works and still wins for custom category IDs typed in directly.
* Card categories are unaffected and can never be read as coin categories.

**Housekeeping**
* Removed three unused leftovers in the API and order code. No change in behaviour.

= 3.5.5 - 2026-08-07 =
**Images**
* FIX: Turning on "Overwrite Images" still did nothing on existing products. 3.5.4 made the setting work, but only for products the plugin had already decided to revisit — and a product is only revisited when its eBay photo addresses change. For the products the setting exists to fix, those addresses had not changed, so they were skipped before the setting was consulted. Switching it on now marks every product to be looked at once.
* After updating: switch it on under Settings → Import Settings → Data Mapping, then run an import from eBay. Products are corrected in the background. Nothing is re-downloaded — images already in your Media Library are reused.
* This happens once per change of the setting, not on every sync.

= 3.5.4 - 2026-08-06 =
**Images**
* FIX: The "Overwrite Images" setting did nothing. It was read and then never acted on, so a product that already had a main image kept it whatever the eBay listing showed, and eBay photos were only ever appended to the gallery behind it. Turning it on now makes the eBay photos authoritative — first photo as the main image, gallery rebuilt from the listing.
* This is why a product could show a photo that is not on its eBay listing with no way to correct it except by deleting the image by hand. Left off, your own images are still untouched, exactly as before.
* Images already in your Media Library are never deleted when the setting is on — only unlinked from the product, since they may be your own uploads or used elsewhere.

= 3.5.3 - 2026-08-06 =
**Stock**
* FIX: Two units taken off WooCommerce stock for every one sold on eBay. eBay has already deducted the quantity by the time the plugin hears about a sale, and the sync writes eBay's figure straight into WooCommerce — then WooCommerce deducted a second unit of its own when the eBay order was imported. Imported eBay orders no longer trigger that second deduction.
* Turning off "Reduce WooCommerce stock on eBay sale?" did not help, because it only governed a third path. That setting now states what it does: it applies only to products not linked to an eBay listing. Linked products always take their quantity from eBay directly.

**Variable products**
* FIX: Variable products duplicated when one sold on eBay. eBay's SKU for a variable listing usually belongs to a variation rather than the parent, and the plugin refused to match a SKU held by a variation — so it did not recognise the product it had already imported and created a second one, same attributes and price, with a SKU ending in the eBay item number. It now matches the variation's parent product, which was the intent all along.
* FIX: A product's own variation is no longer mistaken for a SKU clash, which renamed the parent's SKU on every sync of a variable listing.
* Existing duplicates are not removed automatically — only you can say which copy to keep. The duplicate is the one whose SKU ends in "-" followed by the eBay item number.

**Syncing**
* FIX: Listings added or changed while the connection was down were never imported, and no later sync went back for them. A failed scheduled sync still moved its position forward as though it had succeeded, so the period it never read was stepped over permanently. A failed sync now holds its position and re-reads that period on the next run.
* FIX: The same loss over longer outages. eBay allows only 48 hours of changes per request, so a site offline for longer catches up in stages — but each stage jumped the position to the present rather than to the end of the stage just read, discarding the backlog it was working through. It now resumes exactly where it left off.
* If products went missing during an outage, run Fetch Inventory once to bring them in.
* FIX: Scheduled syncs could be skipped silently. Each delta sync claimed a lock and never released it, so the next run reported "Stale lock detected. Breaking lock". At the default 15 minute interval that was only noise, but on a shorter interval every run after the first was refused and skipped without saying so — as was a manual Fetch Inventory started within ten minutes of a delta sync. The lock is now released on every exit, including errors.
* Connection failures are now diagnosable: "Token Refresh Error Body: null" only meant the reply could not be read. The log now records the HTTP status and the start of the actual response.

**Settings**
* FIX: Import Settings and Push to eBay Settings sit side by side again. An unclosed field in the markup was swallowing the fields below it and pushing the second panel out of the two-column layout.

= 3.5.2 - 2026-08-03 =
**Listings**
* FIX: GTC listings shown as Ended while still live on eBay. eBay renews a Good 'Til Cancelled listing roughly every 30 days and moves its end date forward, but the plugin treated the last end date it saw as final. So about a month after a listing was last synced it was marked Ended and offered a "Relist" that would have created a duplicate alongside the listing still running. eBay is now asked before anything is marked ended, and a listing reported as still active is put back to Active.
* Fixed-length listings are unaffected and cost no extra API calls. Only GTC listings and older items with no recorded duration are checked, at most 40 an hour, and each check pushes the next one out to that listing's next renewal.
* An eBay outage can no longer mark listings as ended: a failed check leaves the listing untouched.

**Coins**
* FIX: "eBay requires these item specifics ... Circulated/Uncirculated" blocking coin listings even with the condition set. The condition was sent to eBay, but never as the item specific eBay asks for, so the requirement could not be satisfied from the condition selector. It is now derived from the condition already chosen: Uncirculated for uncirculated coins and for Mint State, Proof and Specimen grades; Circulated otherwise, including "About Uncirculated" which is a circulated grade despite the name.
* A product attribute you set yourself still takes precedence.
* Item specific names no longer need to be typed exactly. "Circulated / Uncirculated" and "circulated-uncirculated" are recognised as the same field and corrected to eBay's spelling before sending. Previously a near miss passed the plugin's own check and was then rejected by eBay.

**Bulk tools**
* NEW: Change listing format in bulk from the Products list: "eBay: set format to Fixed Price / GTC" and "eBay: set format to Auction / 10 days" in the Bulk actions menu. Built for the cycle of running 10-day auctions, moving unsold items to a 30-day GTC, then switching back at a new price.
* Setting the format does not contact eBay. Select the same products again and choose "Push to eBay" to apply it: eBay cannot change a live listing's format, so each becomes a new listing.

**Images**
* FIX: Products showing only one photo when the eBay listing has several. Until an image was downloaded, the plugin represented the listing with a single stand-in — the first photo only — so the others did not exist as far as WooCommerce was concerned. The whole set is now represented immediately: first photo as the main image, the rest as the gallery.
* This is why only *some* products were affected: anything already downloaded had its full gallery, anything still queued showed one photo until its turn came.
* With "Disable background image localization" (keep eBay-hosted URLs) nothing is ever downloaded, so every product showed exactly one photo permanently. Those now show their full gallery.
* Existing products repair themselves — a background pass restores the full photo set on any product left showing a single image, a hundred at a time whenever someone is in the WordPress admin. No sync, no re-fetch and no eBay API usage: every photo address was already stored locally.
* Products with downloads still outstanding are put back in the queue rather than given eBay-hosted stand-ins, so a proper downloaded image is never replaced by one.
* Note: a product you had deliberately reduced to a single photo will have the full eBay set restored to it.
* FIX: Listings whose summary data arrives without usable picture addresses are now fetched in full from eBay rather than imported with no images.
* Housekeeping: eBay-hosted stand-ins are removed once every photo for a product has downloaded successfully. They are kept while any download is still pending, so a product never temporarily loses photos.

= 3.5.0 - 2026-07-31 =
**Deleted products**
* FIX: Products you delete no longer come back. Deleting left no record that you had done so, and because the plugin ignored items in the Trash it could not tell a deliberate deletion from a listing it had never seen — so it created the product again. A product in the Trash with the same eBay Item ID is now recognised as a deliberate deletion.
* FIX: Items that have sold or ended are no longer re-imported. The hourly sync asks eBay for everything that changed recently, and a sale counts as a change — so items were reported at exactly the moment they sold and imported as new products. This was the most common way a deleted item reappeared.
* Products that already exist for an ended listing are still marked as ended; only creating new ones is prevented.
* Deliberately skipped items are no longer counted as errors.

**Notes**
* Emptying the Trash removes the record of a deletion. If the eBay listing is still live it will be imported again as a new product — to remove an item for good, end the listing on eBay first.
* Developers: `tcgiant_sync_reimport_deleted_products` restores the previous behaviour.

= 3.4.3 - 2026-07-31 =
**Connecting to eBay**
* The window to complete a connection is now 30 minutes rather than 15, so pausing on eBay's consent screen no longer causes an otherwise valid connection to be rejected. This was described in the 3.4.2 notes but did not make it into that build.

= 3.4.2 - 2026-07-31 =
**Connecting to eBay**
* CRITICAL: Fixed being unable to connect or reconnect your eBay account, which failed with "Invalid callback data or state. Debug -> Code: NO | State: ...". Affected every version from 3.1.3 onwards, and could not be worked around — reinstalling or unlinking on eBay's side made no difference.
* Cause: 3.1.3 added a security check that sent an extra "state" value to the connection service. That service uses the presence of that value to distinguish an incoming eBay callback from a request to start a connection, so every attempt was misread as a broken callback. It is no longer sent.
* The security protection from 3.1.3 is unaffected — the safeguard is a record kept on your own site that a connection was started from the Settings page, and that is unchanged.

= 3.4.1 - 2026-07-31 =
**Relisting**
* FIX: You can now relist an ended listing. Pushing a product whose listing had ended always failed with "You are not allowed to revise ended listings", and there was no way out — the product kept its old Item ID, so every attempt revised the same ended listing again. Ending a listing effectively made the product unlistable. Pushing now creates a fresh listing automatically.
* FIX: You can now change listing type after ending. eBay does not allow a listing's format to change, so Auction to Fixed Price requires a new listing — this now happens automatically as part of the push.
* The decision comes from eBay's own response rather than locally stored status, so a listing that is still live can never be duplicated by mistake. Other errors are reported as before.
* The button reads "Relist on eBay" instead of "Update" when a listing has ended.
* The previous Item ID is kept for reference and the product is marked Active again once relisted.

= 3.4.0 - 2026-07-31 =
**New**
* NEW: "Imported Image Size" setting — choose Original, 1200px, 800px or 600px for images downloaded from eBay. eBay serves every size from the same address, so a smaller choice is requested rather than downloading the full file and shrinking it afterwards. That saves download time as well as disk space, and reduces every thumbnail WordPress generates. Roughly 100-300KB per image at Original against 50-120KB at 800px.
* Only affects images downloaded from that point on; existing images are untouched, and deduplication still tracks eBay's original address so nothing is needlessly re-downloaded.
* Developers: adjust JPEG quality for imported images with the `tcgiant_sync_image_quality` filter. Scoped to eBay imports only.

= 3.3.5 - 2026-07-30 =
**Images**
* FIX: Turning image downloading back on now actually restarts it. With "Disable background image localization" switched on, the background task stopped and was never re-scheduled — so switching the setting back appeared to do nothing, and Process Queue could not help either because no scheduled task remained. The plugin now detects images waiting with nothing scheduled and restarts the queue automatically.
* Also recovers from a lost schedule for any other reason, such as a site migration or a host clearing scheduled tasks.

= 3.3.4 - 2026-07-30 =
**Images**
* CRITICAL: Fixed broken images on sites using "Disable background image localization" (keep eBay-hosted URLs). Images never displayed at all in this mode. The eBay address was stored in the WordPress field meant for a file path, and WordPress treats that as a location inside your uploads folder — producing addresses like "https://yoursite.com/wp-content/uploads/https://i.ebayimg.com/..." which cannot load. Product images, galleries and admin thumbnails were all affected.
* Existing products are corrected automatically — no re-import needed. Images should appear immediately after updating.
* The bad file-path value is cleaned off affected images in the background so other plugins reading that field are not given a web address where they expect a filename.

= 3.3.3 - 2026-07-30 =
**Images**
* FIX: Products stuck showing an eBay-hosted image repair themselves. A failed download left a temporary stand-in pointing at eBay, which stops working once that listing ends — and the plugin could not tell it apart from a real image, so it never revisited the product. Since eBay's image addresses never change, neither a re-sync nor a full re-fetch could fix it. Affected products are now re-queued automatically on the next sync. No action needed.
* FIX: "Re-sync images only" genuinely re-downloads now. It previously skipped products whose eBay image addresses had not changed — exactly when you would be reaching for it.

= 3.3.2 - 2026-07-30 =
**Operations buttons**
* FIX: "Prune Inventory" posted the same action as "Fetch Inventory", so it started a full import instead of a prune. It now has its own action, accurate wording and a confirmation.
* FIX: "Process Queue" only ran Action Scheduler jobs — continuing a page scan and downloading images are WordPress scheduled tasks, so on a site with broken cron it did nothing for the two things that actually stall. It now runs both and reports what it ran.
* FIX: "Fetch Inventory", "Resume Import" and "Sync Specific Items" always reported success even when declined because a sync was already running or the import limit was reached.
* FIX: "Process Queue" no longer bounces you to the Dashboard from the Import screen, or claim to have processed an empty queue.
* FIX: The REST sync endpoint reported success under the same conditions and now returns a proper error.

= 3.3.1 - 2026-07-30 =
**Security**
* Credentials are no longer written to the activity log. A failed token refresh logged the relay's full response verbatim, which could place an access token, refresh token or the relay signing key into a plaintext file that ends up in support bundles and backups.

**New**
* NEW: Listings created from WooCommerce now include your product attributes as eBay item specifics. Previously they went up with almost none, which eBay penalises in search — and for categories with mandatory aspects, rejects.
* NEW: Required item specifics are checked before pushing, naming exactly which are missing instead of failing at eBay with a generic error. Skipped if eBay's metadata service is unreachable, so an outage can never block listing.
* NEW: "Host listing images on eBay?" setting. Listings normally reference images on your own site, which requires eBay to reach it — that fails on password-protected sites, behind bot protection, and breaks on a domain change. Uploads to eBay Picture Services instead, cached per image, with fallback to the site URL if an upload fails.

**Background tasks**
* FIX: Page scanning no longer stalls between batches — the immediate-continue request was being ignored because the scanner runs from cron itself, so each batch waited for the next scheduled tick.
* FIX: Background work now runs on hosts that disable WP-Cron. Those sites never ran image localization at all, leaving products on eBay-hosted images that stop working when the listing ends.
* NEW: "Background Tasks" indicator in System Health, so a misconfigured host is visible instead of silently doing nothing.

= 3.2.1 - 2026-07-30 =
* Re-release of 3.2.0 so every install receives the complete update. The 3.2.0 release went out a few minutes before its final two fixes landed, so some sites may have downloaded a 3.2.0 build missing the product-duplication fix and the Settings page layout fix — and with an identical version number, would never have been offered a correction.
* No functional changes beyond 3.2.0. Harmless if you already have a complete 3.2.0.

= 3.2.0 - 2026-07-30 =
**Data safety**
* CRITICAL: Duplicating a product no longer copies its eBay listing link. WooCommerce copies all custom fields on duplicate, so the copy inherited the original's eBay Item ID and appeared already listed — while pointing at the original's live listing. Pressing Update on the copy would have overwritten the original's real listing, and End Listing would have closed it. Duplicates now start unlinked. Export settings (category, condition, grader, policies) are still copied.
* CRITICAL: Products duplicated BEFORE this fix still carry the stale link. Push and End Listing are now blocked for any product sharing an eBay Item ID, an admin notice lists the affected products, and a new "Unlink from eBay" button clears the bad link. Unlinking is local only and never changes the eBay listing.
* CHANGED: Variations that disappear from an eBay listing are no longer deleted — they are set to private and out of stock. A partial eBay response previously destroyed them permanently along with their links to past orders. Retiring is reversible; deleting was not.
* FIX: eBay order values are parsed properly. Amounts arriving as structured values (whenever eBay includes a currency attribute) were cast directly to a number, silently producing $1.00 orders. Totals, shipping, line prices and quantities now share the product importer's normalizer.
* FIX: Order import reads every page — it previously requested only the first 100 orders per day and ignored the rest.

**Fixed**
* FIX: Settings page two-column layout — "Import Settings" and "Push to eBay Settings" were stacking vertically instead of sitting side by side. The Import card was missing its closing tag, so the Push card nested inside it. This is the same markup fault the 3.1.1 and 3.1.2 CSS changes were chasing.
* FIX: The Listings page and auto-relist scheduler were reading a snapshot frozen at install time; the listings table was never written to after the initial migration. It is now kept current on every import.
* FIX: Store categories are no longer lost for an hour after a failed lookup, which caused products to import uncategorised.
* FIX: Bulk "Push to eBay" no longer reports success before contacting eBay. Queued and completed are now counted separately.
* FIX: The progress bar's colour gradient, lost in 3.1.2 when the stripe overlay replaced it instead of layering over it.
* FIX: Saving settings could fail on nested values.
* FIX: Job status lookups now require administrator permissions.

**Security & privacy**
* The activity log filename now includes a per-site random token. The log directory relies on an .htaccess rule that nginx ignores, so the log — containing product titles, SKUs and raw eBay API responses — was readable at a predictable URL on nginx.
* eBay-supplied business policy names are escaped before display.

**Maintenance**
* Removed ~760 lines of unreachable code (the pre-3.0.0 image downloader and pre-2.0.0 page scanner). The old scanner counted progress differently, which broke "Resume Import" after an interrupted sync.
* Action Scheduler cleanup now removes matching log rows instead of leaving them to accumulate.
* PHPStan static analysis reports zero findings, and runs in CI with a syntax check on every change.

= 3.1.4 - 2026-07-30 =
**Performance**
* PERFORMANCE: Added a database index for the plugin's metadata lookups. Image deduplication and eBay Item ID matching previously scanned every matching row in wp_postmeta on every lookup — roughly 80,000 full scans during a 10,000-product sync. Applied once, automatically, and skipped safely if the database user lacks permission.
* PERFORMANCE: The image deduplicator no longer duplicates attachment records. Reusing an image across products created a new media library entry each time, bloating the library and leaving copies that broke if the original file was deleted.
* PERFORMANCE: The scan's active-listing tracker is no longer autoloaded — on a 10,000-item store it grew to ~300KB and was loaded on every page request, front-end included, for the duration of the sync.
* PERFORMANCE: Bulk job progress no longer rewrites the whole job history after every batch (~1,000 rewrites of a large option for a 5,000-product push).
* PERFORMANCE: Log writes are buffered and flushed once per request rather than appending to the file on every line, and routine info lines are no longer duplicated into the WooCommerce log.
* NEW: "Log Detail" setting under Settings → Scheduling. "Warnings and errors only" substantially reduces disk activity on large stores.

**Reliability**
* FIX: eBay requests retry transient failures. A single DNS blip, dropped connection or eBay 5xx used to fail an entire sync job outright.
* FIX: eBay HTTP 429 responses are recognised as rate limiting and honour the Retry-After header.
* FIX: The daily API call counter is incremented atomically — concurrent workers were overwriting each other's counts, so the daily budget safeguard engaged later than intended.
* FIX: Log rotation now looks in the directory the plugin actually writes to; the daily cleanup had been checking a path that never contained logs.

**Uninstall**
* FIX: Uninstalling now actually removes the plugin's data. The routine referenced option names that never existed, so deleting the plugin left everything behind — including the stored eBay access token, refresh token and relay signing key. Products and orders are deliberately left untouched.

= 3.1.3 - 2026-07-30 =
**Security**
* SECURITY: The eBay OAuth callback accepted account credentials without verifying who sent them — no nonce, no capability check. Any logged-in user, or an administrator following a crafted link, could replace the site's stored eBay tokens and relay signing key, redirecting the store's listings and stock pushes to another eBay account. Connecting now goes through a nonce-protected handler with a one-time state token, and the callback requires an administrator plus a pending handshake.
* SECURITY: Removed the hardcoded fallback key used to verify eBay Marketplace Account Deletion notifications. The key shipped inside the plugin, so it could be used to forge notifications against sites that had not yet been issued a per-site key — and that endpoint erases customer data from orders. If notifications stop being accepted after updating, reconnect your eBay account from Settings to be issued a key.
* SECURITY: Deletion notifications older than 5 minutes are now rejected, preventing replay of a captured request.

**Critical fixes**
* CRITICAL: Importing from eBay could permanently END live eBay listings. Imported stock was being pushed straight back to eBay, and anything mapping to 0 available stock triggered auto-end — so sold-out-but-active listings were closed simply by importing them. Stock that originates from eBay is no longer pushed back.
* CRITICAL: That same loop queued one wasted eBay API call per imported product. A 10,000-item import no longer generates 10,000 pointless stock pushes.
* CRITICAL: A single failed API request part-way through a scan was treated as "no more pages", so the scan ended early and the orphan pruner trashed every product on the pages never reached. Failed requests are now reported as errors, progress is kept, and pruning is blocked unless the scan completed cleanly.
* CRITICAL: Orphan pruning gained two more safety nets — it refuses to run when no active eBay Item IDs were recorded, and aborts if it would retire more than 20% of your eBay-linked products at once.
* CRITICAL: Image migration on relist could strip images off live products when two active listings shared one seller SKU. It now only harvests images from trashed products.
* CRITICAL: Background image localization marked products "done" even when every download failed, losing those images permanently. Failures are now retried up to 3 times with a 10-minute backoff, and permanent 404/403 errors are recognised rather than retried forever.
* CRITICAL: The weekly inventory reconciliation crashed on every run (it called a method that does not exist), taking down other scheduled tasks in the same cron tick. It now works, checks every page instead of only the first 200 listings, and compares available stock rather than listed quantity.

**Fixes**
* FIX: Relisting always failed with "The UUID can only contain Numbers and Letters from A to F" — the v3.1.1 UUID fix missed the relist call, so auto-relist and bulk relist never worked.
* FIX: eBay Marketplace Account Deletion requests matched no orders and erased nothing, because the handler searched a meta key the plugin never writes.
* FIX: The setup wizard never showed eBay as connected and never advanced past step 1.
* FIX: Order-driven stock reductions and orphan pruning no longer echo redundant calls back to eBay.

= 3.1.2 - 2026-07-29 =
* FIX: Settings page two-column layout — removed 53 duplicated CSS rules that were overriding the grid definitions.
* FIX: Images are preserved when eBay relists an item under a new Item ID and SKU, instead of being re-downloaded.
* Performance: Global image deduplication — a previously downloaded image is reused across products.
* Performance: Image localization processes 50 products per batch (up from 10), cutting total localization time for large stores.

= 3.1.1 - 2026-07-29 =
* FIX: UUID format error on Push to eBay — eBay requires 32 hex characters without hyphens.
* FIX: "No changes allowed on ended listings" error — stock sync now handles already-ended listings gracefully and marks local status as Ended.
* FIX: Settings page two-column layout — added the missing CSS definitions for tc-card, tc-row-2col and tc-row-3col.
* FIX: Stock was being synced to eBay for products that no longer exist in WooCommerce. All SKU lookups now exclude trashed products.

= 3.1.0 - 2026-07-29 =
* Feature: Setup Wizard — multi-step guided setup (Connect → Import → Export → Done).
* Feature: REST API — five endpoints under /tcgiant-sync/v1/ for listings, listing detail, sync status, start sync and orders.
* Feature: Job Queue — AJAX batch processor with progress tracking for bulk operations.
* Feature: Bulk actions on Listings — bulk Push, End and Relist with a modal progress bar.
* Feature: Verify button on the product edit screen — calls VerifyAddItem to show estimated fees and catch errors before listing.
* Feature: Auto-Relist Scheduler — daily check for ended listings with stock remaining. Off by default.
* Feature: eBay Order column on the WooCommerce Orders list (HPOS and legacy compatible).
* Feature: UUID duplicate prevention on AddItem, so a network timeout and retry cannot create two listings.

= 3.0.1 - 2026-07-29 =
* CRITICAL FIX: Products were not matching by SKU when eBay changed the Item ID (old listing expired, seller created a new one), creating duplicate products with mangled SKUs like "SKU-123456789".
* FIX: Trashed WooCommerce products were blocking SKU matching and causing false "Duplicate SKU detected" warnings.
* FIX: Trashed products could be matched by _ebay_item_id. The lookup now excludes them.

= 3.0.0 - 2026-07-29 =
* CRITICAL: Deferred image pipeline — products receive eBay image URLs immediately during sync and images are downloaded to the media library in the background. Eliminates the 7,600+ queued image jobs that blocked scanning for days.
* Feature: Full eBay order import via GetOrders, polling every 15 minutes, with address and line-item mapping, deduplication by eBay Order ID, and HPOS compatibility.
* Feature: Tracking number push to eBay when a WooCommerce order is marked Completed.
* Feature: Real-time WooCommerce → eBay stock sync for manual edits, CSV imports and REST API changes.
* Feature: Listings admin page — filterable, sortable, searchable table of all eBay-linked products.
* Feature: Best Offer support with auto-accept and auto-decline thresholds.
* Feature: GPSR compliance fields (manufacturer, address, EU responsible person).
* Feature: Custom database table for eBay listing data with indexed columns.
* Performance: File-based concurrency lock, cron rate limiting, and a daily maintenance task.

= 2.1.0 - 2026-07-28 =
* CRITICAL FIX: Scan resume now uses WP-Cron instead of Action Scheduler. When PHP timed out, the resume action was getting stuck behind 2,800+ image/import jobs in the AS queue for hours. WP-Cron events fire directly on the next page load, bypassing the AS batch queue entirely.
* Scan batching: Processes 10 pages per execution then immediately schedules the next batch. A 47-page store completes in ~5 minutes across 5 batches, regardless of PHP time limits.
* Feature: End eBay listings directly from WordPress — new "⛔ End Listing" button on product list and edit screens with confirmation dialog.
* Feature: SKU format setting — choose between plain Item Number (185727729088) or EBAY- prefix (EBAY-185727729088) for new imports. Default is now plain number.
* Feature: Staging environment detection — automatically detects staging/dev sites and blocks write API calls (push, revise, end) to prevent accidental changes to live listings.
* Fix: Relay server now sends User-Agent header (TCGiant-Sync-Relay/2.1) to prevent Cloudflare/WAF from blocking deletion notifications as bot traffic.

= 2.0.0 - 2026-07-27 =
* BREAKING: Complete page scan architecture overhaul. Scanning no longer uses per-page Action Scheduler jobs (which got stuck behind thousands of import/image jobs). Instead, all pages are scanned in a single direct PHP loop with sleep(2) between API calls. A 47-page store now completes scanning in ~3 minutes instead of 4+ days.
* Performance: Added IncludeVariationSpecifics and HideVariations=false to GetSellerList API call. eBay now returns complete variation data inline, dramatically reducing the number of GetItem fallback calls needed.
* Reliability: Auto-resume on PHP timeout — if the server kills the scan loop, it saves progress and auto-schedules a resume within 30 seconds.

= 1.9.1 - 2026-07-24 =
* Performance: GetItem fallback imports moved to separate Action Scheduler group ('tcgiant_sync_imports'). This was the second bottleneck — 600 GetItem calls were blocking the page scan from advancing. Now three fully parallel queues: page scanning, product imports, and image downloads.

= 1.9.0 - 2026-07-24 =
* Feature: Persistent shipping policies — eBay policies now stored permanently in wp_options instead of 1-hour transients. No more "forgetting" after an hour.
* Feature: Sortable & filterable eBay column — dropdown filter above the WooCommerce Products list with options: Listed on eBay, Not on eBay, Ended, Auctions Only, Fixed Price Only. Column is also sortable.
* Feature: Listing type badges — each product now displays its eBay listing type (Auction/Fixed Price), duration (GTC, 10 Days, etc.), and end date directly in the product list column.
* Feature: Automatic ended-listing detection — hourly cron checks for products whose eBay end time has passed and marks them as "Ended" with a red ⛔ indicator.
* Data: eBay listing metadata (ListingType, ListingDuration, EndTime, ListingStatus) now stored during import for all future syncs.

= 1.8.5 - 2026-07-24 =
* Performance: Critical fix — image downloads now run in a separate Action Scheduler group ('tcgiant_sync_images') so they no longer block page scanning and product imports. Previously, 700+ image download jobs would queue ahead of the next page scan, causing the sync to stall for hours. Page scanning and image downloads now run in parallel.

= 1.8.4 - 2026-07-23 =
* Performance: Dramatically faster page scanning for large stores. Previous logic waited up to 5+ minutes between pages (3s × queued items). Now caps next-page delay at 30s max and GetItem fallback stagger at 60s. A 47-page store that previously took hours to scan now completes much faster.

= 1.8.3 - 2026-07-23 =
* Feature: Dashboard now shows full live sync status — page progress (e.g. "Page 5/47 - All Categories"), Products/Queued/Pending Jobs counters, progress bar during import phase, and a spinning "Sync in Progress" indicator. All stats auto-update via AJAX polling.

= 1.8.2 - 2026-07-23 =
* Feature: Added "Import All Listings" toggle to the Settings page. A prominent green switch at the top of Import Filters makes it clear and easy to import every active eBay listing regardless of category. Toggling it off reveals the Custom and Standard category filter sections for selective imports.

= 1.8.1 - 2026-07-23 =
* Fix: Per-product shipping policy dropdown now correctly reads cached policies from eBay — previously empty due to a transient key mismatch.
* Feature: Added "Year" field for Coins & Paper Money listings. eBay requires the Year item specific for all coin categories; a new text input appears when the item type is set to Coins (both graded and ungraded).

= 1.8.0 - 2026-07-22 =
* Fix: UUID format corrected — eBay requires exactly 32 hex characters (no hyphens). `wp_generate_uuid4()` produces 36 characters with hyphens; the fix strips them. This was blocking ALL listing pushes with the error "The UUID can only contain Numbers and Letters from A to F and must be 32 characters long."

= 1.7.9 - 2026-07-22 =
* Feature: Added explicit "Disconnect" button on the Settings page to easily clear stored OAuth tokens when switching eBay seller accounts.

= 1.7.8 - 2026-07-22 =
* Fix: Adjusted GetSellerList EndTime scan range from 3650 days to 120 days to comply with eBay Trading API maximum date range restrictions, resolving "time range has exceeded 121 days" error during full syncs.

= 1.7.7 - 2026-07-22 =
* Fix: Token refresh timeout increased from 5s to 30s to prevent transient cURL error 28 timeouts on relay requests.
* Fix: Corrected false-positive rate limit classification where generic eBay error messages containing the word "exceeded" (e.g. token expiration) were misidentified as rate limit hits.
* Feature: Automatic token refresh retry when eBay returns an expired or invalid IAF token during API requests.

= 1.7.6 - 2026-07-22 =
* Feature: Text-based coin grade aliases — "Gem BU", "Choice BU", "Superb Gem", "Gem Proof", "Choice Proof", "Choice AU", "Choice XF", and "Choice VF" are now available in the graded coin dropdown. Each maps to its Sheldon-scale equivalent (e.g. Gem BU ≈ MS 65) for eBay submission.
* Fix: UUID duplicate prevention — every AddItem request now includes a unique UUID. If a network timeout causes a retry, eBay deduplicates the request instead of creating a duplicate listing.

= 1.7.5 - 2026-07-22 =
* Improvement: eBay daily API call limit updated from 5,000 to 50,000 following Application Growth Check approval.
* Feature: Centralized API usage tracking — sites report daily call counts to the relay server, enabling global usage monitoring.
* Feature: Dashboard "API Calls Today" stat card with color-coded progress bar and usage chart.
* Feature: Per-product Listing Type (Fixed Price / Auction) and Duration (GTC, 30, 10, 7, 5, 3, 1 days) overrides with global defaults on Settings page.
* Feature: Per-product Shipping Policy override — select a different fulfillment policy for individual products.
* Feature: "All Other" item type for non-collectible products — skips grading fields, uses simple conditions.
* Improvement: Auction listings enforce Quantity = 1 and validate duration compatibility.
* Improvement: Duration dropdown dynamically filters to valid options based on listing type.
* Fix: Adaptive throttling for large store imports (10,000+ items) with exponential backoff on rate limits.

= 1.7.2 - 2026-07-18 =
* Fix: Resolved image import timeouts for products with many variants. Image downloads are now processed in chunked batches (2 at a time) to prevent PHP execution limits from silently killing the process.
* Feature: Variation-specific images from eBay are now imported and assigned to the correct WooCommerce variation thumbnail.
* Feature: New "Sync Specific Items" tool on the Import page — enter eBay Item IDs to sync individual products without running a full catalog scan.
* Feature: New "Re-sync images only" checkbox — re-download images for specific products without touching titles, prices, or stock.
* Feature: Auto-retry for failed image downloads — transient network failures get a single automatic retry after 60 seconds.
* Improvement: Image download error logs now include the product ID, variation ID, and the full URL that failed for easier debugging.
* Improvement: Each product now tracks image sync status (`_tcgiant_image_status` meta) with expected vs actual download counts to detect partial imports.
* Improvement: HTTP timeout for image downloads capped at 30s (down from WordPress default 300s) to prevent queue stalls on slow connections.
* Improvement: Memory limit bumped during image processing to handle large eBay photos on shared hosting.
* Fix: Emergency Stop now also cancels pending image download jobs (previously orphaned chunked chains would keep running).
* Fix: Starting a new full/delta sync now clears any leftover image download jobs from previous syncs.

= 1.7.1 - 2026-07-17 =
* Fix: Export <Country>, <Currency>, and <Site> XML tags now use marketplace-derived values instead of hardcoded US/USD.
* Fix: Full sync inline processing now requires ItemSpecifics and PictureDetails before processing inline. Products missing either are routed to GetItem fallback, ensuring attributes and images import reliably.
* Improvement: MARKETPLACES constant now includes country, currency, and site fields for all 8 supported markets.
* Improvement: Settings page placeholder text updated with international examples (e.g., "London, UK", "SW1A 1AA") and marketplace dropdown hint clarifies it controls export Country/Currency/Site.

= 1.7.0 - 2026-07-17 =
* Feature: Unified "eBay Listing" tab replaces the separate "Grading & Condition" and "TCGiant Sync" tabs. All export fields are now in a single panel with a guided 4-step flow.
* Feature: Step-by-step push wizard: Item Type -> Category -> Condition -> Push to eBay. Sections use progressive disclosure and auto-expand as you complete each step.
* Feature: Visual card selectors for Item Type (Trading Cards / Coins) and Condition (Graded / Ungraded) replace plain dropdowns.
* Feature: Category auto-suggestion via eBay's Taxonomy API. Click "Suggest Category from Title" and select from clickable suggestion pills.
* Feature: Pre-push readiness checklist validates category, condition, business policies, images, and title length before queuing.
* Feature: Category browser now filters by item type -- Coins items start at "Coins & Paper Money" root, TCG items start at "Toys & Hobbies" root.
* Feature: Clear Error button to dismiss export errors and retry cleanly.
* Improvement: Smart AJAX polling with adaptive intervals -- reduces server load on non-export pages.
* Improvement: Transient caching for sync stats (30s) and static caching for category lists.
* Improvement: Pre-push validation runs synchronously before queuing, preventing invalid listings from entering the export queue.
* Improvement: All icons use WordPress Dashicons instead of emoji for reliable cross-platform rendering.
* Fix: Grader and grade field name mismatches for item-type-specific suffixes (_tcg, _coins) now resolve correctly.
* Fix: Category-item type mismatch detection warns when a Coins category is set for a TCG item and vice versa.

= 1.6.3 - 2026-07-15 =
* Feature: New "Push to eBay" column on the WooCommerce Products list table. View eBay category, item ID link, push date, and error status for every product at a glance.
* Feature: Inline "Push to eBay" / "Update" buttons in the product list — one-click push without opening the product editor.
* Feature: AJAX-powered push queue with real-time status feedback ("Queuing…", "✔ Queued!", or error messages) inline.
* Improvement: Red "No eBay category" warning for products that need configuration before export.
* Improvement: Category column resolves human-readable names from built-in lists, saved custom categories, and per-product overrides.

= 1.6.2 - 2026-07-15 =
* Fix: Resolved all Coin ConditionDescriptor errors when pushing graded and ungraded coins to eBay. Grader, Letter Grade, and Numeric Grade values now use the correct eBay conditionDescriptorValueIds instead of raw text strings.
* Fix: Ungraded Coin Condition now uses eBay descriptor Name 2 with correct value IDs instead of the TCG descriptor Name 40001.
* Fix: Coin Certification Number now uses descriptor Name 5 (not 2) with a 20-character max per eBay requirements.
* Fix: TCG graders (Ace, AGS, DSG, Majesty, GRAAD, Arena Club, AiGrading) now use correct numeric IDs. Removed 3 delisted graders (PCA, TCG, ARK).
* Improvement: Added all 16 eBay-recognized coin grading companies with correct numeric IDs.
* Improvement: Added complete Sheldon scale numeric grade ID mapping (70 through 1).
* Feature: Category browser now remembers and displays the selected category name persistently (e.g., "✔ US Coins (253)") on Settings, Product Edit, and Export pages.

= 1.6.1 - 2026-07-15 =
* Performance: Dramatically faster full syncs for large stores (10,000+ items). Variation items are now processed inline when GetSellerList returns complete data, eliminating thousands of individual GetItem API calls.
* Performance: Image downloads in the GetItem fallback path are now scheduled asynchronously, preventing long blocking operations from clogging the Action Scheduler queue.
* Performance: Reduced per-item stagger delay from 3 seconds to 1 second for items that still require GetItem fallback.
* Performance: Reduced next-page scanning delay from 5 seconds to 2 seconds when all items on a page are processed inline.

= 1.5.6 - 2026-07-10 =
* Fix: Resolved another fatal error (`Undefined constant GRADES`) in the settings page that was preventing Javascript from loading and rendering the "Load Store Categories" button inert.

= 1.5.5 - 2026-07-10 =
* Fix: Resolved a fatal error (`Undefined constant GRADERS`) on the settings and export pages caused by the recent splitting of the graders list into separate Trading Cards and Coins arrays.

= 1.5.4 - 2026-07-10 =
* Feature: Added "eBay Standard Categories to Import" filter to settings to allow importing specific standard categories (e.g. Trading Card Games, Coins: US) without requiring an eBay Store subscription.
* Improvement: Replaced the manual eBay Category ID text input on the product page with a searchable dropdown of supported Standard Categories, while retaining a "Custom Category ID" option for subcategories.
* Fix: ConditionDescriptor validation now checks the "Item Category" (e.g. Coins, Trading Cards) set in the Grading tab instead of just checking the numeric Category ID, resolving issues where custom/deep subcategories would trigger an "Invalid Category" API error.
* Fix: Added robust error handling and UI feedback to the "Load Store Categories" button if the API request fails or the seller lacks a Store subscription.

= 1.5.0 - 2026-07-08 =
* Feature: Added eBay ConditionDescriptor support for Trading Cards and Coins categories. eBay now mandates structured condition data (Graded vs. Ungraded) for these categories — listings missing this data will be blocked.
* Feature: New "Condition Type" setting with Graded (Professional Grader + Grade + optional Cert Number) and Ungraded (card/coin condition) options that generate the required `ConditionDescriptors` XML.
* Feature: 21 professional grading companies supported (PSA, BGS, SGC, CGC, CSG, and more) with correct eBay numeric value IDs.
* Feature: Category-aware ungraded conditions — Trading Cards show Near Mint, Excellent, Very Good, Poor, etc.; Coins show Uncirculated, Extremely Fine to AU, Fine to VF, Below Fine.
* Feature: Per-product condition descriptor overrides in the TCGiant Sync product tab.
* Feature: Added Coins categories (US, World, Canada, Ancient, Medieval) to the export category dropdown.
* Improvement: Export validation now checks for required ConditionDescriptor fields when the target category is TCG or Coins.
* Improvement: Export status page displays structured condition info (e.g., "Graded · PSA · 10").

= 1.4.8 - 2026-07-08 =
* Fix: Resolved "No <Item.Location> exists" error when pushing products to eBay. The required `<Location>` and `<PostalCode>` XML tags were missing from the AddItem/ReviseItem API call.
* Feature: Added "Item Location" and "Postal Code" fields to the Push to eBay settings page.
* Improvement: Export validation now catches missing Location and Postal Code before hitting the eBay API, providing a clear error message instead of a raw API error.

= 1.4.7 - 2026-07-01 =
* Feature: Added a native WooCommerce "BIN" field to the product inventory tab. This visually surfaces the `_bin_location` meta field, enabling users who map eBay Custom SKU to Bin Location to view and edit warehouse bin codes directly inside WooCommerce.

= 1.4.6 - 2026-06-29 =
* Feature: New "eBay SKU Maps To" setting with two modes: "Product SKU" (default) or "Bin Location". When set to Bin Location, the eBay SKU is stored as a `_bin_location` custom meta field instead of the WooCommerce SKU — useful for sellers who use the eBay SKU field for warehouse/shelf location codes (e.g., "A3-B7"). The WooCommerce SKU automatically falls back to ISBN/UPC/EAN or EBAY-{ItemID}.
* Improvement: Added Free Shipping guidance tip under the "Add eBay Shipping Cost to Product Price" setting, directing users to configure a WooCommerce Free Shipping zone for an all-inclusive pricing setup.

= 1.4.5 - 2026-06-29 =
* Fix: Weight and dimensions are now correctly imported for non-US marketplaces (UK, CA, AU, DE, FR, IT, ES). Metric values from eBay (e.g., 200g, 34cm) were incorrectly treated as imperial and double-converted. The plugin now uses the configured marketplace to determine the source unit system.
* Fix: Item Specifics (specs/attributes) now import correctly during scheduled delta syncs. The GetSellerEvents API call was missing the IncludeItemSpecifics flag.
* Fix: Product images now import reliably during delta syncs. If GetSellerEvents omits image or spec data, the plugin automatically falls back to a GetItem call.

= 1.4.4 - 2026-06-22 =
* Feature: New "Add eBay Shipping Cost to Product Price" setting in Import Settings. When enabled, the eBay flat-rate shipping cost is automatically added to the WooCommerce product price on import (e.g., $10 item + $5 shipping = $15). Free shipping and calculated shipping items are unaffected.

= 1.4.3 - 2026-06-22 =
* Fix: Resolved category filter not matching any items during full sync. The eBay GetSellerList API was not returning Storefront and PrimaryCategory data because OutputSelector tags were overriding DetailLevel. Switched to DetailLevel=ReturnAll to guarantee all item fields are returned.
* Fix: Import log now distinguishes between total items scanned vs. items matched by the category filter (e.g., "Scanned 100 items, 3 matched").
* UX: Added a contextual settings summary bar on the Import page showing active category filter, auto-sync interval, and data mapping settings at a glance with a direct link to edit.
* UX: Dashboard "Recent Activity" log now renders at full width.

= 1.3.1 - 2026-06-16 =
* Security: Replaced the hardcoded webhook signing key with a unique, cryptographically random per-installation key. Each site now receives its own signing key during OAuth connection, preventing forged Marketplace Account Deletion requests.
* Improvement: Legacy installations continue to work using the previous key until they re-authenticate.

= 1.3.0 - 2026-06-16 =
* Feature: Import product weight and package dimensions (length, width, height) from eBay listings into WooCommerce. Values are automatically converted to match your store's configured weight and dimension units.
* Feature: Added "Overwrite Weight & Dimensions" toggle in the Data Mapping settings section, allowing users to control whether weight/dimensions are updated on re-imports (defaults to Yes).
* Improvement: Import activity log now shows imported weight alongside existing product details for verification.

= 1.2.3 - 2026-06-09 =
* Fix: eBay Item Specifics (specs) are now correctly saved as WooCommerce Product Attributes. Fixed a WooCommerce compatibility issue where custom attributes were silently discarded during save.
* Fix: Import now survives eBay API rate limits. When the daily API call limit is reached during a large import (6,000+ items), the sync pauses and auto-retries instead of restarting from scratch.
* Feature: Added "Resume Import" button for manual recovery after rate limiting. Progress is fully preserved across pauses.
* Improvement: Import log now shows the number of attributes detected per product.

= 1.2.2 - 2026-06-08 =
* Fix: Addressed an issue where custom variation attribute keys were incorrectly formatted, causing them to not link to parent product attributes.
* Improvement: Renamed the "eBay Sync Log" product data tab to "TCGiant Sync" to make export category and condition overrides more discoverable.
* Feature: Added a new setting to "Import Item Specifics as Product Tags", allowing all eBay Item Specifics to be imported as WooCommerce Product Tags in addition to Product Attributes.
* Improvement: Enhanced pricing sync logic to automatically detect Markdown Manager sales. If an original retail price is detected, WooCommerce will now correctly populate the Regular Price and Sale Price fields, automatically enabling the Sale badge.
* Fix: Corrected the 3-column layout on the dashboard and removed the hardcoded background color to seamlessly blend with the WordPress admin interface.

= 1.2.1 - 2026-06-08 =
* Feature: Complete UI/UX overhaul of the admin Dashboard.
* Feature: Added a persistent "Getting Started Checklist" onboarding widget for new users.
* Feature: Implemented a dedicated "Activity Logs" submenu page to view up to 1,000 historical events without dashboard clutter.
* Improvement: Truncated the Dashboard Activity Log to only display the 10 most recent events with a "View All" link to the new Logs page.
* Improvement: Reorganized dashboard layout into a clean 3-column "At a Glance" metrics row and a dedicated "Quick Actions" hub.

= 1.2.0 - 2026-06-08 =
* Feature: Full support for bidirectional Variation syncing! You can now map eBay Variations directly into WooCommerce Variable products. The plugin also properly pushes WooCommerce Variable products natively to eBay.
* Feature: The Mapper now dynamically extracts and maps *all* available eBay Item Specifics into WooCommerce Attributes (e.g. Brand, Material, Scale), ensuring robust native support for non-TCG categories.

= 1.1.7 - 2026-06-08 =
* Feature: Added automatic mapping of standard eBay PrimaryCategory to WooCommerce categories (useful for standard/free eBay accounts without Store Categories).
* Feature: eBay SKUs now accurately map from ISBN, UPC, or EAN values found in Product Listing Details or Item Specifics if the custom label is blank.
* Security: Implemented stricter capability checks for several informational admin AJAX endpoints.

= 1.1.6 - 2026-06-08 =
* Feature: Added an option to "Preserve Categories" in settings. Items in these WooCommerce categories will no longer be sent to the trash when they sell out on eBay; instead, their stock will be set to 0 and they will be unlinked from the old eBay listing.

= 1.1.5 - 2026-06-05 =
* Feature: Added Pushed and Pulled product metrics to the dashboard and telemetry payload to accurately differentiate sync direction.
* Fix: Addressed an issue where `thecardboardshop.com` and other instances reported as 'free' with '0 synced' by correcting JSON payload formatting and validation logic in the telemetry ping.

= 1.1.4 - 2026-06-05 =
* Feature: Added WooCommerce HPOS (High-Performance Order Storage) compatibility.
* Compatibility: Declared WooCommerce compatibility up to 10.0.
* Fix: Scheduled cron events on `init` to prevent early translation loading warnings.
* Fix: Corrected telemetry ping payload formatting.
* Security: Added permission callback to webhook REST API endpoint.
* Security: Sanitized autoloader file names to prevent path traversal.

= 1.1.3 - 2026-05-28 =
* Feature: Added Global Marketplace Support. You can now select your primary eBay regional site (e.g., UK, Canada, Australia) in settings to import and push listings internationally.

= 1.1.2 =
* Feature: Added modern horizontal tab navigation across all admin pages.
* UX: Implemented "Premium Empty States" for Recent Sales and Activity Logs.
* UX: Added CSS animations (barber pole effect) to progress bars during sync operations.
* UX: Custom dark-mode sleek scrollbars added to the Activity Log viewer.
* Polish: Form inputs and buttons updated with subtle hover and focus states.
* Feature: Added "Clear" button to Recent Sales widget on Dashboard.

= 1.1.1 - 2026-05-26 =
* Compatibility: Tested and verified for WordPress 7.0.
* Feature: Telemetry now includes license plan data.

= 1.1.0 - 2026-05-11 =
* Feature: Smart duplicate SKU resolution during import. Automatically detects if an eBay SKU is already used by a different product and appends the eBay Item ID to prevent WooCommerce overwriting.
* Feature: Activity Log is now fully responsive and available on all plugin pages (Dashboard, Import, Export).
* Feature: Visual feedback and auto-hide added to the "Recent Sales — Sync to eBay" dashboard widget upon successful manual push.
* Feature: Dashboard automatically filters out recently pushed orders so they don't persist after success.
* Feature: Added telemetry ping to track successful exports.

= 1.0.3 - 2026-04-29 =
* Feature: "Recent Sales — Sync to eBay" dashboard panel showing last 10 WooCommerce orders with a per-order Push to eBay button.
* Feature: Direct AJAX order sync — bypasses Action Scheduler and WP-Cron entirely to prevent accidental eBay→WooCommerce re-import side effects.
* Fix: eBay Trading API now correctly handles qty = 0 — instead of sending an invalid ReviseInventoryStatus request, the listing is ended via EndItem (NotAvailable).
* API: Added end_item() Trading API method for closing sold-out listings.

= 1.0.2 - 2026-04-24 =
* Feature: Added "Push to eBay" exporter module — create eBay listings directly from WooCommerce.
* Feature: Bulk push via WooCommerce Products list bulk action (Action Scheduler powered).
* Feature: Per-product Push to eBay button in the product edit screen (eBay Sync Log tab).
* Feature: Per-product eBay Category ID and Condition overrides with global defaults fallback.
* Feature: Export Defaults settings section — default Category ID, Condition, and Business Policy selectors.
* Feature: One-click Fetch Policies from eBay — populates Shipping, Return, and Payment policy dropdowns live.
* Feature: Smart re-push detection — updates existing listings via ReviseItem instead of creating duplicates.
* Feature: eBay Business Policies prerequisite notice with context-aware red warning / blue confirmation states.
* API: Added Trading API AddItem and ReviseItem support.
* API: Added REST Account API policy fetching (fulfillment, return, payment).

= 1.0.1 - 2026-04-24 =
* Fix: Suppressed API error logging for WooCommerce-only items that don't exist on eBay.
* Feature: Added WooCommerce category selectors to lock down inventory outgoing sync.

= 1.0.0 - 2026-04-09 =
* Initial release.
* eBay OAuth 2.0 connection via secure relay.
* Product import with automatic WooCommerce mapping.
* Inventory synchronization between eBay and WooCommerce.
* Freemium licensing with Pro upgrade path.
* Admin dashboard with live status polling and logs.
* Store category filtering for targeted imports.
* Marketplace Account Deletion notification support.

== Upgrade Notice ==

= 3.53.0 =
Unlinking a product from a live eBay listing now warns you, and that product is not pushed as a new listing while the old one is still live on eBay (link it back, or end it first). Each sold item's bin shows on the order screen; choose your bin field in Settings.

= 3.52.0 =
Tracking now goes to eBay by its Fulfillment API (the Trading API retires in June 2027). Where it can be used, an order eBay shows shipped with a tracking number keeps it: yours isn't sent, and a note says so. Shipped with none, or the new API unusable: the old call, as before. No reconnect.

= 3.51.0 =
Two eBay calls move off eBay's Trading API, which eBay retires in June 2027: the Out-of-Stock question now goes to eBay's Account API, and the text for a product with no UPC, EAN or ISBN comes from eBay's own list. Nothing to set, no reconnect.

= 3.50.0 =
New, off unless you turn it on: "Show eBay's condition on products" adds eBay's condition and the seller's condition note to each imported product, kept up to date at each sync and never sent back to eBay. Nothing changes until you choose Yes.

= 3.49.2 =
"Host listing images on eBay?" works again: eBay retired the old way of putting photos on eBay, and TCGiant Sync now uses eBay's Media API. Push again any new listing not sent since October because its main photo could not be put on eBay, and use Update eBay Listing on any listing that kept its old photos for the same reason.

= 3.49.1 =
Feedback notes and log lines now name the eBay order, never the buyer, and an order whose personal data has been removed gets no feedback (a refund made on eBay is still recorded on it). Nothing to set.

= 3.49.0 =
New for paid plans: "Every 5 Minutes" (Settings, Auto-Sync Interval), so eBay sales reach your website within about 5 minutes. A quiet site needs a real server cron for it. Every other interval works as before.

= 3.48.0 =
When an eBay buyer closes their eBay account, the orders imported from them now really have their personal data removed, as eBay requires - every note on those orders too, your own included; the items, totals and status stay. Nothing to set.

= 3.47.0 =
TCGiant Sync's pages now say when a newer version is out, with Update now and What's new, and Settings can turn on automatic updates - off unless you turn them on.

= 3.46.0 =
New: "When you end a listing on eBay, set its website stock to 0?" (Settings), for a shop that ends listings on eBay and wants them off its website too. It is No, so nothing changes until you choose Yes.

= 3.45.0 =
New: "Keep back from eBay" and "Show at most on eBay", in Settings and on a product's eBay tab, to show eBay less than you hold. Both are empty, so nothing changes until you fill them in.

= 3.44.0 =
A variation you disable is now set to 0 on eBay, and one you enable again has its stock sent, as a stock change would - one keeping its own stock included, which is no longer sent its stock while disabled. The import leaves a disabled variation disabled.

= 3.43.0 =
Buyers of eBay orders no longer get WooCommerce's emails as well as eBay's. To send them, set "Send WooCommerce's emails to eBay buyers?" (Settings, with the order settings) to Yes. Emails to your shop are unchanged. A variation you disabled that shares its product's stock is now set to 0 on eBay, not sent that stock.

= 3.42.0 =
New: a Send stock to eBay button on the rows of Stock Review's list of stock changes that never reached eBay, while a row's product is still on its listing. It sends that product's stock as the bulk action does, and the row leaves the list once eBay takes it.

= 3.41.0 =
Your Pro licence is now checked with TCGiant's own licence server at tcgiant.com, as Lemon Squeezy closes on 31 March 2027. Nothing to do: the key and activation you have carry over by themselves, and Pro stays on.

= 3.40.0 =
New: Send stock to eBay, a bulk action on the products list and the Listings page, sends each chosen product's stock to its eBay listing as a stock change would, and nothing else: about one eBay call a listing. At 0, eBay is read first. Up to 200 pushes a day on the free plan.

= 3.39.0 =
New: change the eBay fields of many products at once, in WooCommerce's own Bulk Edit (Products, Bulk actions, Edit), in an "eBay (TCGiant Sync)" group. Every field starts at No change, a value a product cannot take is skipped and said, and nothing is sent to eBay until each product's next push or Update. Fixed: a bulk edit, or any other stock write that leaves a product's stock as it was, no longer sends the stock to eBay again; if eBay shows a different quantity, change the stock or Update the listing to send it.

= 3.38.0 =
New on a product's eBay tab: Subtitle, Condition note, Second category, Brand, MPN, and an auction's Buy It Now and Reserve prices. All are empty until you fill them in, and nothing a push sends changes until you do. Some cost eBay fees: the tab says which. And a setting, off unless you turn it on, to send WooCommerce Brands as eBay's Brand.

= 3.37.0 =
New, with the order settings: Leave positive feedback for eBay buyers (Off unless you choose it), and Record eBay refunds on WooCommerce orders (on): refunds you make on eBay are recorded on the WooCommerce orders imported from them, from the last two days on, sending nothing to eBay or the buyer. Both need "Import eBay orders into WooCommerce?" on.

= 3.36.0 =
A Pro licence now stays on when Lemon Squeezy cannot be reached or answers unclearly: only a clear "not valid" ends it, and a passed renewal date holds Pro for up to 14 days while it is checked. The check runs in the background, so no admin page waits on Lemon Squeezy. New eBay listings the free limit held back are imported when a shop moves to Pro. A shop an unclear answer put on the free tier gets Pro back at its first check after updating.

= 3.35.0 =
New: Filterable item specifics, on the Settings screen, makes the eBay item specifics you choose - Brand, Set, Grade - global attributes your shop's filters can use, and Brand a WooCommerce brand. Nothing changes until you choose, nothing is sent to eBay, and what a push sends does not change.

= 3.34.0 =
New: Re-send to eBay, on the Listing Templates screen, sends a changed template to the listings already on eBay - their description and nothing else, one eBay call each - after a Test on 5. Nothing is sent until you press it: a template change still sends nothing by itself. Re-sends count against your daily bulk-push limit. Variation listings, and listings never pushed from this site, wait for their next push.

= 3.33.0 =
New screen: Shop Categories, under TCGiant Sync. Nothing changes until you make a choice there: a shop with no choices sends eBay and imports exactly as before. Once you do, a push and an Update of a listing you pushed put the listing in the chosen category of your eBay shop, even if you moved it on eBay by hand. An import then also tells apart two shop categories of the same name, placing new products under their parents, and with "Overwrite Categories & Tags" on your website's categories lead for the products you push.

= 3.32.1 =
A relist now sends a product's photos when they are not the photos its listing had, so a product reused for a new item goes back on eBay with its new photos, and the old item's photos no longer come back from eBay. With "Host listing images on eBay?" on, those photos are uploaded as for a push. A product whose photos cannot all go, or that shows copies of its own photos, is not relisted, and the log says why and what to do.

= 3.32.0 =
Products whose variations use a global attribute (Products > Attributes) get their own variations back at their next sync, and the copies earlier syncs made of them, shown as "Any", are set to private and out of stock. The values eBay's variations sell are now added to each product's attributes whatever "Overwrite Attributes" says, including any you took off it while its eBay listing still sells it. New values are added to your global attributes only if you turn on "Add eBay's new variation values to global attributes?".

= 3.31.1 =
A shop on eBay UK, Germany, France, Italy, Spain or Australia whose prices are entered without tax may see a notice offering "eBay Prices Include Tax" on Auto: choosing it raises your eBay prices by your VAT rate at each listing's next push, update or relist. A fixed-price relist now sends the eBay price when it changed here since eBay last had it. A site that has used its own daily allowance of eBay calls waits until 00:00 UTC, but its sales still go both ways: a website sale's stock update reaches eBay, and eBay's orders and sales reach the website.

= 3.31.0 =
TCGiant Sync now keeps your eBay connection to the address your shop is at when you update. If you later move your shop to another address, nothing is sent to eBay from it until an administrator presses "This is my live shop" in the notice that appears on every admin screen. Update your live shop before any staging copy of it. After you move your shop to a new domain, or copy a staging site over your live shop, look for that notice - an email goes to the site's admin address too - and press the button if it appears on your live shop. If you use "Import eBay orders", an eBay order the buyer has not paid for yet now arrives as Pending payment, not Processing, and imported orders follow eBay when they are paid or cancelled. Your stock is not affected.

= 3.30.4 =
Photos you pushed to eBay are no longer downloaded back as new ones, and a product you have pushed keeps its own main photo and gallery order, "Overwrite Images" or not, unless its last Update kept eBay's photos. After updating, pushed products already showing such copies are put right in the background, deleting nothing: wait for the "Own photos: ..." line in the activity log before you push anything, then look at what Image Cleanup lists. Where it names products that may show copies, remove only a photo that looks the same as one of the product's own photos, and keep any that is different, before pushing them. A new listing whose main photo cannot be put on eBay is now refused instead of going up without it.

= 3.30.3 =
New listings now send eBay each product's UPC, EAN or ISBN, from its eBay tab or WooCommerce's GTIN field: if you keep anything else in that field, check it before your next push. Where an eBay category requires an identifier and a product has none, a new listing sends eBay's own "Does not apply" unless you choose otherwise in Settings, Push to eBay Settings. Updates and relists of listings already on eBay are sent as before: an identifier added to a product already listed reaches eBay when you type it into the listing on eBay, or with a new listing.

= 3.30.0 =
Inventory pruning now runs after every full sync that finishes on its own and reads all your eBay listings cleanly - on most shops, after the weekly full sync - including on shops where it never has. It asks eBay about each product whose listing the full sync did not see, about 300 eBay calls an hour and no more than about 7,500 per full sync, and changes a product only to match eBay: stock is only ever lowered, never raised, to what the listing has left, live or ended; a listing eBay no longer has, or won't describe, is marked ended with its stock unchanged; a sold-out product goes to the trash only if "Remove products when their eBay listing sells out?" is Yes (the default), never one pushed from here or in a preserved category. Nothing at all changes if more than 20% of your eBay-linked products would need checking. Its first run may settle many products whose listings ended while nothing was watching: see TCGiant Sync > Logs.

= 3.28.9 =
If you set Best Offer or the GPSR fields in Settings, they now reach eBay: Best Offer on new listings, and GPSR on new listings and on Updates of listings you pushed. Check them before your next push. Listings imported from eBay are not changed.

= 3.28.5 =
Auto-Relist checks each ended listing with eBay before relisting it, and now leaves alone one you ended in Seller Hub while your website still had stock. A new listing for a trading card outside eBay's three single-card categories, or in one of the coin categories TCGiant Sync offered, which are parent categories on eBay, is now refused before it reaches eBay, with a message saying which category to choose instead. Updates to live listings go as before.

= 3.28.3 =
If Auto-Relist is on, it will now start relisting ended eBay listings that still have stock on your website: up to 50 a day, each using 2 eBay calls and charged eBay's usual fees for a relist. Until now, listings that had sold took all 50 places every day, so on many shops it relisted nothing. Listings that sold stay ended, and so does a listing you end with End Listing in TCGiant Sync from this version on. A listing you ended before this version, with End Listing or in Seller Hub, carries no such mark and may be relisted if it still has stock: if that matters, turn Auto-Relist off before updating, and check the Listings screen's Ended view. To turn it off: TCGiant Sync, Settings, Import Settings, Scheduling, set "Auto-relist ended listings?" to No and save. It is off unless you turned it on. Also: the Listings screen has a Sold view, and its counts no longer include products in the trash.

= 3.28.0 =
If "Reduce WooCommerce stock on eBay sale?" was saved as No, website stock changes now go to eBay: a website sale updates or ends the eBay listing. Not if WP-Lister for eBay is active: then they stay off. To stop them, set "Send website stock changes to eBay?" to No in Settings. Each website sale now costs 2 eBay calls. See the changelog first.

= 3.12.0 =
Sold items now leave your shop automatically instead of waiting for a manual full sync. Removed products go to the Trash, and there is a setting to turn it off.

= 3.11.1 =
Important for anyone on the free tier. Going over the product limit was still stopping all syncing, not just new imports — 3.7.12 did not actually fix this.

= 3.11.0 =
Groundwork only — nothing changes unless an alternate connection address is configured for your site.

= 3.10.0 =
Adds an Image Cleanup page that restores your own product photographs and removes the duplicates created before 3.9.5.

= 3.9.5 =
Fixes your own product photographs being duplicated after a push to eBay. Recommended for anyone who pushes products rather than only importing them.

= 3.9.4 =
Recommended for anyone who cannot connect to eBay. The plugin now identifies itself and paces its calls, which stops hosting protection mistaking it for automated abuse.

= 3.9.3 =
The connection test now recognises when a blocked connection is our fault rather than yours, and says so.

= 3.9.2 =
The connection test now identifies the certificate your server receives from us, which settles who is interrupting a blocked connection. Useful only if you have had trouble connecting.

= 3.9.1 =
The connection test now checks where your server thinks our address is, which no previous version examined. Useful only if you have had trouble connecting.

= 3.9.0 =
The connection test now shows the complete reply on screen with a Copy button, and records every response header. Useful only if you have had trouble connecting.

= 3.8.9 =
The connection test now records the address identifying whoever is intercepting traffic. Useful only if you have had trouble connecting.

= 3.8.8 =
Corrects the connection test, which named your host as the culprit when it cannot actually tell which end is responsible.

= 3.8.7 =
The connection test can now tell whether a block is aimed at us specifically or is stopping all outgoing traffic. Useful only if you have had trouble connecting.

= 3.8.6 =
Improves the connection test so it can tell a blocked network apart from a filter singling out the connection requests. Useful only if you have had trouble connecting.

= 3.8.5 =
Cosmetic: the page tabs now match the left-hand menu, and Listings and Stock Review have tabs of their own.

= 3.8.4 =
Fixes Stock Review appearing to do nothing for listings that ended without selling. Recommended if you have used that screen.

= 3.8.3 =
Adds a Reset connection button for sites stuck part way through connecting, and makes disconnecting clear the handshake so reconnecting actually starts fresh.

= 3.8.2 =
Adds a "Test connection" button and makes failed connections explain themselves instead of showing a red dot. Worth having if you have ever had trouble connecting to eBay.

= 3.8.1 =
Fixes stores that could never finish connecting to eBay because their host answered the plugin with a security challenge page. Only affects stores seeing that error; everyone else is unchanged.

= 3.8.0 =
Adds a Stock Review page that finds products whose eBay listing has ended but which still show stock, and settles them from eBay. Run it once after upgrading to correct anything sold before 3.7.11.

= 3.7.12 =
Completes the stock fix from 3.7.11 by covering the hourly ended-listing check as well. Also fixes the free product limit stopping the sync outright instead of only holding back new imports.

= 3.7.11 =
Important if you sell single-quantity items. Fixes WooCommerce stock not reducing when an eBay sale ends the listing, which risks overselling. Items already sold will still show in stock and need correcting by hand.

= 3.7.10 =
Diagnostic only. If connecting an eBay account fails because a web page is returned instead of data, the log now names the server that produced the page.

= 3.7.9 =
Important for busy stores. Fixes syncing stopping permanently when a 48 hour period holds more changes than eBay will return at once, which left some stores days behind with no new listings arriving.

= 3.7.8 =
Fixes new eBay listings being merged into an existing product that happens to share a barcode, instead of being added. Affects stores whose WooCommerce SKUs come from barcodes, including anyone mapping the eBay SKU to Bin Location. Run Fetch Inventory once after updating.

= 3.7.7 =
Makes a failed eBay connection diagnosable: the log no longer reports success and failure together, names a request that was intercepted before reaching us, and keeps each entry to a single line.

= 3.7.6 =
Critical. Fixes a fatal error that could take a site down while connecting an eBay account, leaving FTP as the only way to recover. Affects 3.7.0 to 3.7.5.

= 3.7.5 =
Adds an Active or Ended badge to the eBay panel on each product, so you can see at a glance whether a listing is still live.

= 3.7.4 =
Fixes a second copy of the plugin taking the whole site down, including the WordPress admin, which previously required FTP access to recover from.

= 3.7.3 =
Recommended if you sell variable products. Fixes variation stock not reducing on eBay when it sells in WooCommerce, which risks overselling.

= 3.7.2 =
Recommended if you use "Auto-relist ended listings" with variable products. Relisting one would have recreated it on eBay with every variation discarded, reported as a success.

= 3.7.1 =
Important for variable products. Fixes "Overwrite Price" being ignored for variations, and variation changes never reaching eBay because the wrong eBay call was used. Push your variable products again after updating.

= 3.7.0 =
eBay tokens no longer pass through the browser when connecting, so they stop being recorded in browser history and server access logs. Existing connections keep working and need no action.

= 3.6.2 =
Important. Fixes syncing stopping completely and staying stopped after a large batch of eBay changes, which left some stores days behind with no new listings arriving. Also fixes intermittent "No valid eBay token" errors. Syncing resumes by itself after updating.

= 3.6.1 =
Fixes new eBay listings being swallowed by an existing product that happens to share a SKU, instead of being imported. Affects stores whose WooCommerce SKUs come from a UPC or EAN. Run Fetch Inventory once after updating.

= 3.6.0 =
Fixes new eBay listings never being imported when category filtering is on, variations duplicating on every sync of a variable product, and products being given photographs from unrelated listings. Run Fetch Inventory once after updating to collect anything that was missed.

= 3.5.6 =
Coin listings in sub-categories such as "Coins: US > Mint Sets" are now recognised as coins. Previously only five top-level categories were, so grading descriptors and coin item specifics were skipped unless you set Item Type to Coins on every product by hand.

= 3.5.5 =
Required if you turned on "Overwrite Images" in 3.5.4 and nothing happened. The setting worked, but existing products were skipped before it was consulted. Update, switch it on, and run an import from eBay.

= 3.5.4 =
Makes the "Overwrite Images" setting work — it previously did nothing, so a product that already had a main image kept it whatever eBay showed. Turn it on if a product is displaying a photo that is not on its eBay listing, then re-sync that product.

= 3.5.3 =
Fixes listings added during a connection outage never being imported, WooCommerce stock dropping by two for every one sold on eBay, variable products being duplicated when they sell, and scheduled syncs being skipped without reporting it. Existing duplicate products are not removed automatically — the duplicate is the one whose SKU ends in the eBay item number.

= 3.5.2 =
Fixes GTC listings being wrongly shown as Ended (relisting one would have created a duplicate), unblocks coin listings held up by the Circulated/Uncirculated requirement, adds bulk listing-format changes, and fixes products showing only one photo. Existing products repair themselves in the background, so no sync or re-fetch is needed.

= 3.5.0 =
Fixes deleted products reappearing after the item sold on eBay. Deleting a product left no record of the deletion, and the hourly sync treats a sale as a change — so a sold item was reported by eBay at exactly the moment you deleted it, and imported straight back. Both causes are fixed. Note that emptying the Trash removes the record of a deletion.

= 3.4.3 =
Minor follow-up to 3.4.2. Extends the time you have to complete an eBay connection from 15 to 30 minutes — described in the 3.4.2 notes but missing from that build. If 3.4.2 already reconnected you successfully, nothing here affects you.

= 3.4.2 =
Update immediately if you cannot connect or reconnect your eBay account. Connecting failed with "Invalid callback data or state" on every version from 3.1.3 onwards, with no workaround. Fixed — connect from Settings as normal after updating.

= 3.4.1 =
Important if you end listings. Previously a product whose eBay listing had ended could not be listed again — every push failed with "You are not allowed to revise ended listings" and there was no way to recover. Pushing now creates a fresh listing automatically, which also makes it possible to switch between Auction and Fixed Price.

= 3.4.0 =
Adds an "Imported Image Size" setting. If disk space matters, set it to 800px before importing images — eBay serves that size directly, so files are around half to a third the size with no visible difference on a product page. Existing images are unaffected.

= 3.3.5 =
Includes the 3.3.4 image fix, plus: switching "Disable background image localization" back off now actually restarts downloading. Previously the background task had been left unscheduled, so re-enabling the setting did nothing.

= 3.3.4 =
Important if you use "Disable background image localization" (keep eBay-hosted URLs) — images never displayed at all in that mode, because the eBay address was being stored in a field WordPress treats as a file path inside your uploads folder. Existing products are corrected automatically on update, with no re-import needed.

= 3.3.3 =
No action needed after updating. Products left showing an eBay-hosted image because a download failed are now detected and repaired automatically on the next sync — previously nothing could fix them, including a full re-fetch. Also makes "Re-sync images only" actually re-download.

= 3.3.2 =
Fixes the Operations buttons on the Import screen. "Prune Inventory" was starting a full import instead of a prune, "Process Queue" could not reach the scheduled tasks that actually stall, and several buttons reported success even when the action had been declined.

= 3.3.1 =
Adds product attributes as eBay item specifics on push — listings previously went up with almost none, hurting search placement and causing rejections in categories with required aspects. Required aspects are now checked before pushing and named if missing. Adds optional image hosting on eBay for sites eBay cannot reach. Also fixes background tasks stalling between scan batches, and never running at all on hosts with WP-Cron disabled.

= 3.2.1 =
Install this even if you already updated to 3.2.0. A small number of sites may have downloaded an incomplete 3.2.0 during a brief window, missing the product-duplication fix and the Settings layout fix, and would never have been offered a correction because the version number was the same. No other changes.

= 3.2.0 =
Data-safety and maintenance release. IMPORTANT: fixes product duplication copying the eBay listing link — duplicated products appeared already listed and pointed at the original's live eBay listing, so pressing Update or End Listing on a copy would have changed or closed the original's real listing. Products duplicated before this update are detected and blocked, with a new "Unlink from eBay" button to clear them. Variations removed from an eBay listing are now retired rather than deleted, so a bad eBay response can no longer destroy them. Fixes eBay order values being misread as $1.00 in some cases, order import missing anything past the first 100 per day, and the Listings page showing data frozen at install time. Also removes ~760 lines of dead code and hardens the activity log against public access on nginx.

= 3.1.4 =
Performance and reliability release, recommended for all stores and important for large ones. Adds a database index and removes several hot spots that made large syncs slow: a ~300KB option being autoloaded on every page request, duplicated media library records, and tens of thousands of individual log writes per import. eBay requests now retry transient network failures instead of failing an entire sync, and rate-limit responses are handled properly. Also fixes uninstall, which previously left all plugin data behind — including your stored eBay tokens.

= 3.1.3 =
Security and data-loss release — update immediately. Fixes an unauthenticated path that allowed the site's eBay credentials to be replaced, removes a hardcoded key that let forged eBay account-deletion requests erase customer data from orders, and stops imports from permanently ending live eBay listings. Also prevents a failed API call mid-scan from trashing large parts of your catalogue, stops image downloads being silently abandoned after a single timeout, and fixes relisting, which never worked. If eBay deletion notifications stop being accepted after updating, reconnect your eBay account from Settings.

= 1.7.2 =
Critical fix for sellers with multi-variant products: image imports were silently timing out for products with many variant photos. Images are now downloaded in safe chunks with automatic retry on failure. Also adds "Sync Specific Items" and "Re-sync Images Only" tools for fine-grained control over what gets updated. Recommended for all users, especially international sellers.

= 1.7.0 =
Major UX rework for Push to eBay! The old "Grading & Condition" and "TCGiant Sync" tabs are merged into a single "eBay Listing" tab with a guided 4-step wizard. New features include category auto-suggestion from your product title, visual card selectors, a pre-push readiness checklist, and smart validation that catches errors before they hit eBay. Plus performance improvements with smarter AJAX polling and transient caching.

= 1.6.3 =
New "Push to eBay" column on the WooCommerce Products list! See eBay category, item ID, push status, and errors for every product at a glance. Push or update any product to eBay with one click directly from the products table — no need to open each product individually.

= 1.6.2 =
Critical fix for coin and TCG sellers: Graded coins and several TCG graders were sending text strings instead of eBay's required numeric conditionDescriptorValueIds, causing export failures. All descriptor IDs are now verified against the eBay Metadata API. Also adds category browser name persistence — you'll now see the selected category name alongside the ID.

= 1.6.1 =
Major performance improvement for large eBay stores. Full syncs that previously took 2+ days for 13,000+ item stores now complete in 2-4 hours. Variation items are processed inline instead of requiring individual API calls, and image downloads no longer block the import queue. Recommended for all users with 1,000+ eBay listings.

= 1.4.8 =
Fixes the "No <Item.Location> exists" error that blocked all Push to eBay exports. Adds new Item Location and Postal Code fields to the export settings. After updating, go to TCGiant Sync → Settings → Push to eBay Settings and fill in your city/state and ZIP code.

= 1.4.7 =
Adds a visual "BIN" field to the WooCommerce Inventory tab for sellers routing their eBay Custom SKUs to the Bin Location custom field.

= 1.4.6 =
New import setting: "eBay SKU Maps To" lets you route eBay SKU to a Bin Location custom field instead of WooCommerce SKU — great for sellers who use eBay SKU for warehouse shelf codes. Also adds Free Shipping setup guidance for the baked-shipping workflow.

= 1.4.5 =
Critical fix for non-US marketplaces: weight and dimensions were being double-converted (metric treated as imperial). Also fixes missing Item Specifics and product images during scheduled delta syncs.

= 1.4.4 =
New feature: "Add eBay Shipping Cost to Product Price" setting. Enable it in Import Settings to automatically combine eBay item price + flat-rate shipping into a single WooCommerce price on import.

= 1.4.3 =
Critical fix for stores using category filters: imports were scanning all pages but matching zero items because eBay's API was not returning category data. This release also adds a contextual settings summary bar on the Import page and fixes the dashboard activity log width.

= 1.3.1 =
Security fix: the webhook signing key used for Marketplace Account Deletion notifications is now unique per installation. We recommend reconnecting to eBay via Settings to activate the new per-site key.

= 1.3.0 =
New feature: product weight and package dimensions (length × width × height) are now automatically imported from eBay and saved to your WooCommerce products. Values auto-convert to match your store's units. A new "Overwrite Weight & Dimensions" data mapping toggle controls re-import behavior.

= 1.2.3 =
Critical fix for large eBay stores (6,000+ listings): imports now survive API rate limits and resume from where they left off instead of restarting from scratch. Also fixes Product Attributes not saving after import.

= 1.1.0 =
Major reliability improvement for eBay stores with duplicate SKUs. The importer now gracefully detects duplicate SKUs and auto-appends eBay Item IDs to ensure all products are successfully imported without overwriting each other. Also includes UI improvements for manual sync feedback and a fully responsive Activity Log across all views.

= 1.0.3 =
Adds per-order "Sync to eBay" panel to the dashboard. Sold a card on WooCommerce? Click Push to eBay on that order to instantly update eBay stock — no queue, no cron. Also fixes a crash when stock hits 0 (now correctly ends the eBay listing instead of sending an invalid qty=0 API call).

= 1.0.2 =
Major feature release: Push to eBay exporter module. Create and update eBay listings directly from WooCommerce — individually or in bulk. Requires eBay Business Policies to be enabled on your seller account.

= 1.0.1 =
Allows strict WooCommerce-first category sync mapping.

= 1.0.0 =
Initial release of TCGiant Sync.
