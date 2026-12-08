# Changelog

Every release is documented in two places, and deliberately not a third:

- **[GitHub Releases](https://github.com/SurefireStudios/TCGiant-Sync/releases)** — the notes written for merchants at the time of each release. This is what the update checker uses, and it is the best place to read what changed and why.
- **[`changelog.txt`](changelog.txt)** — the plugin's own changelog, shipped inside every zip, with the same content in the format WordPress expects. `readme.txt` carries an abridged copy for the plugin directory.

This file exists so the repository has a changelog where people look for one. It is not a third copy that can drift from the other two.

## Recent releases

| Version | Date | Headline |
|---|---|---|
| [3.53.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.53.0) | 2026-12-08 | Unlinking a product whose eBay listing is still live warns first, and the product is not pushed as a new listing while that listing, or eBay's relist of it, is still live, so it is not listed twice; each sold item's bin location shows under it on the WooCommerce order screen, from the field chosen in Settings ("Bin Location Field") |
| [3.52.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.52.0) | 2026-12-08 | Tracking numbers go to eBay by its Fulfillment API, off the retiring Trading API: a tracking number eBay already holds (a label bought on eBay, say) is kept, never replaced, and the order note says so. No reconnect |
| [3.51.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.51.0) | 2026-12-04 | Two calls off eBay's Trading API, which eBay retires in June 2027: the Out-of-Stock question goes to eBay's Account API and no longer counts as a daily eBay call; "Does not apply" comes from eBay's own list. No reconnect |
| [3.50.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.50.0) | 2026-12-04 | "Show eBay's condition on products" (off by default): eBay's condition and the seller's condition note on each imported product, kept up to date, never sent back to eBay |
| [3.49.2](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.49.2) | 2026-12-02 | "Host listing images on eBay?" works again: photos go to eBay through eBay's Media API, which replaced the upload call eBay switched off; each upload still counts as one of the day's eBay calls |
| [3.49.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.49.1) | 2026-11-30 | Order follow-through notes name the order, never the buyer; feedback is never left on an order whose buyer's data was removed; refunds are still recorded |
| [3.49.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.49.0) | 2026-11-30 | "Every 5 Minutes" Auto-Sync on paid plans, so eBay sales reach your website sooner; order import follows it; it slows to 15 by itself near the day's eBay call limit |
| [3.48.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.48.0) | 2026-11-30 | eBay account-deletion notices now find the buyer by username and remove their personal data from imported orders (the books stay); no notice is dropped; every removal is logged by order ID |
| [3.47.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.47.0) | 2026-11-30 | TCGiant's own pages say when a newer version is out, with Update now; optional one-click automatic updates (off by default); only a published release is ever offered |
| [3.46.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.46.0) | 2026-11-25 | "When you end a listing on eBay, set its website stock to 0?" (off by default): a listing you end yourself on eBay with stock left stops selling on your website too |
| [3.45.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.45.0) | 2026-11-23 | "Keep back from eBay" and "Show at most on eBay": eBay is sent your stock less a number kept back, no more than a cap, in Settings or per product; eBay's lower figure is never read back as your stock |
| [3.44.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.44.0) | 2026-11-20 | Enabling or disabling a variation sends its stock to eBay; a disabled variation keeping its own stock is sent 0 on eBay, as one sharing its product's stock is |
| [3.43.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.43.0) | 2026-11-19 | WooCommerce's own emails no longer reach the buyers of eBay orders (unless you choose Yes); a disabled variation sharing its product's stock is sent 0 on eBay |
| [3.42.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.42.0) | 2026-11-19 | Send stock to eBay on each row of Stock Review's list of stock changes that never reached eBay |
| [3.41.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.41.0) | 2026-11-18 | Licence checks move to TCGiant's own licence server at tcgiant.com; the key and activation a site holds carry over by themselves |
| [3.40.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.40.0) | 2026-11-16 | Send stock to eBay: a bulk action that sends each chosen product's stock to its eBay listing |
| [3.39.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.39.0) | 2026-11-13 | Bulk edit of eBay fields in WooCommerce's own Bulk Edit; a bulk edit no longer re-sends unchanged stock to eBay |
| [3.38.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.38.0) | 2026-11-12 | More listing options: subtitle, condition note, second category, Brand and MPN, and an auction's Buy It Now and reserve; WooCommerce Brands as eBay's Brand (opt-in) |
| [3.37.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.37.0) | 2026-11-11 | Automatic buyer feedback, and eBay refunds recorded on WooCommerce orders |
| [3.36.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.36.0) | 2026-11-11 | A Pro licence stays Pro when Lemon Squeezy gives an unclear answer |
| [3.35.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.35.0) | 2026-11-11 | Filterable item specifics: let customers filter by the eBay item specifics you choose |
| [3.34.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.34.0) | 2026-11-11 | Re-send to eBay: send a new template to listings already on eBay |
| [3.33.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.33.0) | 2026-11-09 | Shop Categories: choose where each pushed listing goes in your eBay shop |
| [3.32.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.32.1) | 2026-11-05 | A relisted product goes back on eBay with its new photos |
| [3.32.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.32.0) | 2026-11-05 | Variations on your global attributes are kept, not made again at every sync |
| [3.31.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.31.1) | 2026-11-05 | Your site keeps to its own daily eBay allowance; relists go up at the price a push would send |
| [3.31.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.31.0) | 2026-11-05 | Unpaid eBay orders arrive as Pending payment; a copy of the shop sends nothing to eBay |
| [3.30.4](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.30.4) | 2026-11-05 | Your own photos no longer come back from eBay as duplicates |
| [3.30.3](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.30.3) | 2026-11-04 | UPC, EAN and ISBN reach eBay, with eBay's own "Does not apply" |
| [3.30.2](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.30.2) | 2026-11-04 | New listings no longer cost an extra call each sync; the weekly full sync retries after a stalled one |
| [3.30.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.30.1) | 2026-11-04 | Far fewer eBay calls for shops that import only some categories |
| [3.30.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.30.0) | 2026-11-03 | A full sync that finishes, and inventory pruning after it |
| [3.29.2](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.29.2) | 2026-11-03 | Suggest Category uses your whole title |
| [3.29.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.29.1) | 2026-11-03 | Choose in bulk whether Updates send your shop defaults |
| [3.29.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.29.0) | 2026-11-03 | A separate eBay price |
| [3.28.9](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.9) | 2026-11-03 | eBay Motors Parts & Accessories, and Best Offer and GPSR defaults reach eBay |
| [3.28.8](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.8) | 2026-11-03 | Updating an imported listing keeps eBay's own details |
| [3.28.7](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.7) | 2026-11-02 | A cut-off push no longer leaves a copy |
| [3.28.6](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.6) | 2026-11-01 | Monthly renewals cost no eBay call |
| [3.28.5](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.5) | 2026-10-31 | Card and coin listings checked before they reach eBay |
| [3.28.4](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.4) | 2026-10-30 | Fewer eBay calls for shops that import some categories |
| [3.28.3](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.3) | 2026-10-30 | A Sold view for ended listings |
| [3.28.2](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.2) | 2026-10-29 | eBay sales counted only once the stock holds them |
| [3.28.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.1) | 2026-10-29 | Trading card categories by eBay's own IDs |
| [3.28.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.28.0) | 2026-10-28 | Website stock changes reach eBay |
| [3.27.8](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.8) | 2026-10-28 | eBay listing templates |
| [3.27.7](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.7) | 2026-10-23 | Old large copies of downloaded photos |
| [3.27.6](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.6) | 2026-10-23 | Full syncs of large catalogues carry on by themselves |
| [3.27.5](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.5) | 2026-10-19 | Import only the listings on your own eBay site |
| [3.27.4](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.4) | 2026-10-16 | Photos of deleted products no longer fill the disk |
| [3.27.3](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.3) | 2026-10-15 | A sync that dies inside one listing gets through it, and says where |
| [3.27.2](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.2) | 2026-10-14 | A sync working through a backlog keeps going, and says so |
| [3.27.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.1) | 2026-10-13 | eBay sales come off your shop on every connected shop |
| [3.27.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.27.0) | 2026-10-13 | The sync stops restarting, and sold items stay sold |
| [3.26.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.26.1) | 2026-10-09 | Having the dashboard open could restart the sync |
| [3.26.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.26.0) | 2026-10-09 | New listings stopped arriving on some hosts |
| [3.25.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.25.0) | 2026-10-09 | Sold items are removed properly now |
| [3.24.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.24.0) | 2026-10-05 | Your attributes are no longer overwritten |
| [3.23.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.23.0) | 2026-09-30 | Monthly plans, and leaving properly |
| [3.22.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.22.0) | 2026-09-22 | Sorting by "Ends / Ended" emptied the list |
| [3.21.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.21.0) | 2026-09-21 | The Ended tab showed stock that had already sold |
| [3.20.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.20.0) | 2026-09-16 | Connecting an eBay account failed for anyone starting fresh |
| [3.19.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.19.0) | 2026-09-10 | Shops that could not connect at all |
| [3.18.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.18.0) | 2026-09-09 | Condition per product, an honest readiness list, and a smaller download |
| [3.17.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.17.0) | 2026-09-09 | The Listings screen works, and you can link to a listing eBay already has |
| [3.16.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.16.0) | 2026-09-09 | See what eBay requires, before eBay refuses the listing |
| [3.15.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.15.0) | 2026-09-08 | A listing can be moved between Auction and Fixed Price |
| [3.14.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.14.1) | 2026-09-05 | Internal restructuring for the editions — no behaviour change |
| [3.14.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.14.0) | 2026-09-05 | Package weight and size go to eBay; Verify names missing item specifics |
| [3.13.2](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.13.2) | 2026-09-05 | Weights and sizes import correctly outside the United States; setup wizard unblocked |
| [3.13.1](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.13.1) | 2026-09-02 | Selling an item no longer ends its eBay listing; condition labels corrected |
| [3.13.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.13.0) | 2026-09-02 | Deletion notices reach shops again; uninstalling keeps your settings |
| [3.12.0](https://github.com/SurefireStudios/TCGiant-Sync/releases/tag/v3.12.0) | 2026-09-01 | Sold-out items leave the shop; weekly full sync |

Dates are when each release was published on GitHub (UTC), so one published late in the day can show the day after the date in `changelog.txt`. From 3.15.0 on, the headlines are the GitHub release titles. For everything earlier, see `changelog.txt`.
