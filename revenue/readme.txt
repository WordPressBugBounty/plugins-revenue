=== WowRevenue - Product Bundles & Bulk Discounts ===
Contributors: wpxpo, anik4e, jakirhasan
Tags: bundle discount, product bundles, woocommerce product bundle, bulk discount, bundle
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 3.2.2
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

AI-powered product bundle plugin for WooCommerce with fixed bundle, mix and match bundle, bulk discounts, MCP support, and more.

== Description ==

🔥 All-in-One Product Bundle Plugin for WooCommerce

🎁 Fixed Bundle and Mix and Match Bundle

📦 Quantity-Based Bulk Discount

✨ Free Variable Product Support

💝 AI-Powered Bundle Creation with MCP Support

👉 [View Demo](https://demo.wpxpo.com/wowrevenue/) | 💪 [Get WowRevenue Pro](https://www.wowrevenue.com/)

WowRevenue is an AI-powered WooCommerce plugin for product bundles and bulk discount offers. Build every offer in a visual product bundle builder with a live preview, or create bundles from AI assistants like ChatGPT, Claude, and Gemini with MCP support.

== AI-Powered Product Bundles Plugin For WooCommerce With Variable Product Support For Free! ==

[youtube https://www.youtube.com/watch?v=ljl3NivisrQ]

Note: This video also shows Pro features.

Create product bundles, bulk discounts and upsell offers in a visual builder, or let AI assistants build them for you with MCP support.

* **Fixed Bundle:** Group several products into one bundle and sell it as a real WooCommerce product with a discount and featured image.
* **Mix and Match Bundle:** Let shoppers build their own bundle by picking items from a set of products you choose.
* **Volume/Bulk Discount:** Set quantity tiers so customers save more as they buy more.
* **Frequently Bought Together:** Show matching products under the main product so shoppers can add them all to the cart in one click.
* **Buy X Get Y Free/Discount:** Run BOGO and Buy 2 Get 1 Free offers, with the extra products given free or at a discount.

= Pro Features (Requires the WowRevenue Pro Add-on) =

These features are not part of the free plugin. They become available with the WowRevenue Pro plugin.

* **Additional Discount Options:** Add a fixed bundle price, fixed discount, or product-specific discounts.
* **Bundle Gifts and Upsells:** Add free gift items and optional upsell products inside a fixed bundle.
* **Advanced Mix and Match:** Split a box into sections, set tiered discounts, and unlock free gifts as shoppers add more items.
* **Smart Frequently Bought Together:** Fill suggestions automatically from sources such as WooCommerce upsells, and show offers in grid layouts.
* **Growth Tools:** Add a free shipping bar, spending goal, stock scarcity message, countdown timer, double order offer, and next order coupon.

👉 [Explore all Pro Features](https://www.wowrevenue.com/)

= Source code and build tools =

Source repository: [v3-release branch](https://bitbucket.org/wpstabon/revenue/src/v3-release/). Development builds for version 3.2.2 use Node.js 24.11.1: run `npm ci --include=dev`, then `npm run build` from the corresponding source checkout. The installable ZIP contains runtime files and THIRD-PARTY-NOTICES.txt.

= Translations =

WowRevenue is translation-ready and works with WPML and Loco Translate. You can contribute translations on [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/revenue/).

== External services ==

**AI assistants (MCP):** Connected AI provider receives WowRevenue data, server IP, WordPress version and site URL. MCP Adapter plugin is downloaded from [wordpress.org](https://wordpress.org/) will receive your IP ([Privacy](https://wordpress.org/about/privacy/))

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

= Does WowRevenue support variable products in the free version? =

Yes. You can add variable products to bundles, bulk discounts and other campaigns without Pro, and shoppers can pick the variation they want.

= What campaign types are included for free? =

The free plugin includes Fixed Bundles, Mix and Match Bundles, Volume/Bulk Discounts, Frequently Bought Together and Buy X Get Y offers. Pro adds bundle gifts and upsells, advanced Mix and Match, smart Frequently Bought Together and growth tools.

= Can I create bundles with AI? =

Yes, with MCP support. An admin can turn on the AI tools and connect an assistant such as ChatGPT or Claude to create and manage campaigns. It is off by default, and no customer details are shared with the AI provider.

It needs WordPress 6.9 or later. Install the free MCP Adapter plugin, turn on WowRevenue > Mcp Tools and follow the connection steps on that screen. Desktop and command-line assistants, such as Claude Desktop, Claude Code, Cursor, VS Code and Gemini CLI, connect with an application password. The web versions of ChatGPT, Claude and Gemini use the server address and built-in OAuth sign-in. Approve each connection with an administrator account. Your site needs a public HTTPS address for these web clients. Only administrators can use the tools.

= Will I get support? =

Yes. Please use the plugin's support forum on WordPress.org.

== Screenshots ==

1. Bulk Discounts
2. Fixed Product Bundle
3. Mix and Match Products
4. Frequently Bought Together (FBT)
5. Buy X Get Y

== Changelog ==

= 3.2.2 – 17 December 2026 =
* Improvement: Pro feature previews in the campaign builder point to their Preview button, open above or below it to fit the screen, show one at a time, and close when you open one of their links.
* Improvement: Mix and Match passes each section's spend to extensions, so spending-based section discounts and gifts are priced the same in the preview and the cart.
* Fix: Bundle and Mix and Match products keep the shopper's chosen items when WPC AJAX Add to Cart is active.
* Fix: The Free Shipping preview in the Bundle, Buy X Get Y, Frequently Bought Together and Mix and Match Pro feature lists links to that campaign's documentation.

= 3.2.1 – 14 December 2026 =
* Improvement: Compatible with WordPress 7.2.
* Improvement: Variation selectors in campaigns grey out options that are out of stock or unavailable, as WooCommerce does, and start from the product's default variation or the first one that can be bought.
* Improvement: The Pro features list in the campaign builder shows a preview of each feature, with a link to its documentation.
* Improvement: Developers can adjust the Mix and Match price preview with the revenue_wow_mix_match_price_preview filter and listen for the revenue:mix-match-preview event.
* Fix: Deleting campaigns from the Bundles list, the Overview and Legacy Campaigns no longer crashes the page on WordPress 7.2. The Legacy Campaigns ID filter, which crashed the same way, is removed.
* Fix: Bundle variation prices match in the builder, on the product page and in the cart, every allowed variation is offered, and each bundle shows one row of variation selectors. Saved bundle prices are recalculated once after updating.
* Fix: A Mix and Match product can no longer reach the cart without its chosen items, through express payment buttons, Order Again or other add-to-cart requests, where it was charged at full price. Shoppers are asked to choose their items on the product page.
* Fix: Mix and Match price previews stay correct when the selection changes quickly or a page shows more than one Mix and Match campaign.

[See changelog for all versions](https://plugins.svn.wordpress.org/revenue/trunk/changelog.txt).
