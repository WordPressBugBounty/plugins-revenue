=== WowRevenue - Product Bundles & Bulk Discounts ===
Contributors: wpxpo, anik4e, jakirhasan
Tags: bundle, product bundles, bogo, bulk discount, bought together
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 3.2.1 
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Product bundles, bulk discounts, BOGO, mix and match and frequently bought together offers for WooCommerce.

== Description ==  

WowRevenue helps WooCommerce store owners increase average order value with product bundles and discount campaigns. Create offers in a visual campaign builder and show them on WooCommerce product pages.

**WooCommerce is required.** WowRevenue extends WooCommerce and does nothing without it.

= Campaign types available in the new-campaign gallery =

* **Normal Discount:** Apply a discount to selected products using the current campaign builder.
* **Bundle Product:** Set up multiple products to create a new bundle. It works as a new product type.
* **Volume (Quantity) Discount:** Create quantity-based pricing tiers and discount customers more as they buy more.
* **Buy X Get Y:** Customers buy qualifying products and receive other products at a discount or free. Buy One Get One (BOGO) and Buy 2 Get 1 Free style offers are possible.
* **Frequently Bought Together:** Show related products together and let customers add several items to the cart from one offer.
* **Mix and Match Product:** Let shoppers build their own box as a WooCommerce product.

= Builder features =

* **Choose Products:** Target selected products in V3 campaigns. Bundle Product and Mix and Match Product offers use their own WooCommerce product pages.
* **Frequently Bought Together product limit:** The builder provides six product slots per offer: one main product and up to five suggested products.
* **Campaign scheduling:** Set a start date and time, and optionally an end date and time, for Volume Discount, Buy X Get Y and Frequently Bought Together campaigns.
* **Product page offers:** Show supported offers on product pages. Bundle Product and Mix and Match Product offers use their own WooCommerce product pages.
* **Live preview:** Preview a campaign while you build it.
* **Campaign reports:** See campaign sales, taking order status and refunds into account.

[youtube https://www.youtube.com/watch?v=PwiB8hmvVAY]

= WowRevenue Pro =

An optional, separately sold add-on plugin, WowRevenue Pro, adds further options on top of this plugin. The features described above are included in this plugin. The add-on supplies V3 all-products and product-category targeting, including its matching and storefront behavior. When the add-on is installed, its premium options may appear as locked until licensed. The add-on provides the Frequently Bought Together grid layout for cart, checkout and thank you page offers.

[WowRevenue website](https://www.wowrevenue.com/) | [Documentation](https://www.wowrevenue.com/docs/)

= Related plugins =

Related WooCommerce tools from the same team: [WowInvoice](https://wordpress.org/plugins/wow-pdf-invoices-packing-slips/) and [WowShipping](https://wordpress.org/plugins/wow-table-rate-shipping/).

= Source code and build tools =

Source repository: [v3-release branch](https://bitbucket.org/wpstabon/revenue/src/v3-release/). Development builds for version 3.2.0 use Node.js 24.11.1: run `npm ci --include=dev`, then `npm run build` from the corresponding source checkout. The installable ZIP contains runtime files and THIRD-PARTY-NOTICES.txt.

= Legacy V2 campaigns =

The Legacy Campaigns menu provides the original V2 editor for creating, editing, duplicating, activating, pausing and deleting supported V2 campaigns. It is available on new and existing installations. V2 settings and layouts stay in their original format; V3 campaigns use the current editor separately. Existing campaigns still require their campaign handler and saved conditions to run.

= Extension compatibility =

Version 3.1.0 introduces integration API1 and retires older extension entry points. Use compatible plugin and extension versions together. Older extensions remain installed, but their Revenue campaign integrations are unavailable. For the 3.1.0 update, use Free 3.1.0 and the compatible add-on 3.1.0 together. Mixed-tier campaigns require that compatible pair. Stored campaigns and settings are retained. Existing carts may have unavailable offer lines removed; ordinary products remain. Test the compatible pair on staging before updating a live store.

= Translations =

WowRevenue is translation-ready and works with WPML and Loco Translate. You can contribute translations on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/revenue/).

== External services ==

* **AI assistants you connect (MCP).** Off by default. After an administrator turns on the AI tools and connects an assistant, the AI provider receives what the assistant reads: campaign names and settings, product and category names, campaign performance figures and the WowRevenue design settings. Customer details are not returned. The provider's terms and privacy policy apply, for example [OpenAI](https://openai.com/policies/privacy-policy/), [Anthropic](https://www.anthropic.com/legal/privacy) or [Google for Gemini](https://policies.google.com/privacy).

== Installation == 

= Minimum requirements =

* WordPress 6.8 or greater
* WooCommerce (active)
* PHP 7.4 or greater
* Optional AI assistant tools: WordPress 6.9 or greater and the MCP Adapter plugin

= Automatic installation =

1. Go to Plugins > Add New in your WordPress dashboard.
2. Search for "WowRevenue" and click "Install Now".
3. Click "Activate".

= Manual installation =

1. Download the plugin ZIP and unzip it.
2. Upload the unzipped `revenue` folder to the `/wp-content/plugins/` directory using FTP or your hosting file manager.
3. Activate the plugin from Plugins > Installed Plugins.

= Upgrading =

Install available updates through the WordPress dashboard. Automatic updates run only if enabled for this plugin. Back up your site before updating, especially if you have customized the plugin. If campaigns do not appear after an update, go to Settings > Permalinks and click "Save Changes".

== Frequently Asked Questions ==

= Is WooCommerce required? =

Yes. WowRevenue is an extension for WooCommerce and requires it to be installed and active.

= Is WowRevenue easy to use for beginners? =

Yes. The available new campaign types are created in a visual builder, so you do not need coding knowledge.

= Does this plugin require a license, expire or limit campaign count? =

No. The campaign types listed in the description do not require a license, expire or limit the number of campaigns. Individual builders can have per-offer limits: Frequently Bought Together provides one main product slot and up to five suggested-product slots.

= Can I create a Normal Discount campaign? =

Yes. Select Normal Discount in the new-campaign gallery to create a V3 campaign. To create or manage campaigns using the original V2 settings and layouts, use Legacy Campaigns.

= What happens to the options that show as locked in the builder? =

When WowRevenue Pro is installed, premium options supplied by the add-on may appear as locked until licensed. V3 specific-product targeting is included in this plugin. V3 all-products and product-category targeting require the add-on. Existing campaigns that depend on unavailable add-on options may need to be adjusted before they can run.

= Can I manage campaigns with an AI assistant? =

Yes, on WordPress 6.9 or later. Install the free MCP Adapter plugin, turn on WowRevenue > Mcp Tools and follow the connection steps on that screen. Desktop and command-line assistants, such as Claude Desktop, Claude Code, Cursor, VS Code and Gemini CLI, connect with an application password. The web versions of ChatGPT, Claude and Gemini use the server address and built-in OAuth sign-in. Approve each connection with an administrator account. Your site needs a public HTTPS address for these web clients. Only administrators can use the tools.

= Will I get support? =

Yes. Please use the plugin's support forum on WordPress.org.

== Screenshots ==

1. Bulk Discounts
2. Fixed Product Bundle
3. Mix and Match Products
4. Frequently Bought Together (FBT)
5. Buy X Get Y

== Changelog ==

= 3.2.1 – 14 December 2026 =
* Improvement: Compatible with WordPress 7.2.
* Improvement: Variation selectors in campaigns grey out options that are out of stock or unavailable, as WooCommerce does, and start from the product's default variation or the first one that can be bought.
* Improvement: The Pro features list in the campaign builder shows a preview of each feature, with a link to its documentation.
* Improvement: Developers can adjust the Mix and Match price preview with the revenue_wow_mix_match_price_preview filter and listen for the revenue:mix-match-preview event.
* Fix: Deleting campaigns from the Bundles list, the Overview and Legacy Campaigns no longer crashes the page on WordPress 7.2. The Legacy Campaigns ID filter, which crashed the same way, is removed.
* Fix: Bundle variation prices match in the builder, on the product page and in the cart, every allowed variation is offered, and each bundle shows one row of variation selectors. Saved bundle prices are recalculated once after updating.
* Fix: A Mix and Match product can no longer reach the cart without its chosen items, through express payment buttons, Order Again or other add-to-cart requests, where it was charged at full price. Shoppers are asked to choose their items on the product page.
* Fix: Mix and Match price previews stay correct when the selection changes quickly or a page shows more than one Mix and Match campaign.

= 3.2.0 – 6 December 2026 =
* New: AI assistant tools (MCP). Create, edit and review campaigns, check campaign performance and change settings from ChatGPT, Claude, Gemini, Claude Code, Cursor, VS Code and other MCP clients. The tools are off by default, only administrators can use them, access can be read only, read and write, or full, and every change is recorded in an activity log. Requires WordPress 6.9 or later and the MCP Adapter plugin.
* Improvement: The Upgrade Pro button in the header shows an animated crown instead of a lock.
* Fix: Legacy Buy X Get Y, Normal Discount and Volume Discount cart rows show the offer price on themes that display the cart without recalculating totals.

[See changelog for all versions](https://plugins.svn.wordpress.org/revenue/trunk/changelog.txt).
