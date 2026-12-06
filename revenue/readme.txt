=== WowRevenue - Product Bundles & Bulk Discounts ===
Contributors: wpxpo, anik4e, jakirhasan
Tags: bundle, product bundles, bogo, bulk discount, bought together
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 3.2.0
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

WowRevenue's campaign features run on your own site and need no external service account. WowRevenue sends no usage telemetry and loads no scripts or fonts from external servers. It contacts an external service only in the optional cases below.

* **AI assistants you connect (MCP).** Off by default. After an administrator turns on the AI tools and connects an assistant, the AI provider receives what the assistant reads: campaign names and settings, product and category names, campaign performance figures and the WowRevenue design settings. Customer details are not returned. The provider's terms and privacy policy apply, for example [OpenAI](https://openai.com/policies/privacy-policy/), [Anthropic](https://www.anthropic.com/legal/privacy) or [Google for Gemini](https://policies.google.com/privacy).
* **AI app sign-in (OAuth).** Only with the AI tools turned on: while an administrator approves a web app such as ChatGPT or Claude, and when that app later renews its sign-in, WowRevenue may download the app's public sign-in details from the app's own host to confirm the app's name and return address. The host receives your server's IP address, the WordPress version and your site address. No store data is sent. Only these hosts are contacted: chatgpt.com and chat.openai.com by OpenAI ([terms](https://openai.com/policies/terms-of-use/), [privacy](https://openai.com/policies/privacy-policy/)), claude.ai and claude.com by Anthropic ([terms](https://www.anthropic.com/legal/consumer-terms), [privacy](https://www.anthropic.com/legal/privacy)), and vscode.dev by Microsoft ([terms](https://www.microsoft.com/servicesagreement), [privacy](https://privacy.microsoft.com/privacystatement)). A site owner can add hosts with the `revenue_mcp_oauth_trusted_hosts` filter.
* **WordPress.org.** Clicking the install button for the MCP Adapter plugin on the Mcp Tools screen uses the WordPress plugin installer, which downloads the plugin from WordPress.org and sends the plugin slug, your server's IP address and WordPress's standard request headers. [Privacy](https://wordpress.org/about/privacy/)

= Campaign activity and local data =

WowRevenue counts campaign views, cart activity and checkout visits on your WooCommerce site. It uses the WooCommerce session to count repeat checkout visits for the same cart only once. WowRevenue stores these measurements locally. An authorized MCP connection can read campaign performance figures, as described above.

= Links to external websites =

No data is sent to the websites below by WowRevenue. They are opened in a new browser tab only when you click a link in the admin screens, and then each site's own terms and privacy policy apply:

* wowrevenue.com and wpxpo.com: documentation, product information and support pages.
* account.wpxpo.com: the account area for the optional add-on.
* wordpress.org: the support forum, reviews and related-plugin directory pages. Related-plugin buttons open these pages in a new browser tab so you can review the plugin; installation and activation are handled separately through WordPress.
* youtube.com and youtu.be: the tutorial video, which is a link and is not embedded in the admin.
* getwholesalex.com and wowoptin.com: product pages of related plugins.
* facebook.com: the WPXPO community group.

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

= 3.2.0 – 6 December 2026 =
* New: AI assistant tools (MCP). Create, edit and review campaigns, check campaign performance and change settings from ChatGPT, Claude, Gemini, Claude Code, Cursor, VS Code and other MCP clients. The tools are off by default, only administrators can use them, access can be read only, read and write, or full, and every change is recorded in an activity log. Requires WordPress 6.9 or later and the MCP Adapter plugin.
* Improvement: The Upgrade Pro button in the header shows an animated crown instead of a lock.
* Fix: Legacy Buy X Get Y, Normal Discount and Volume Discount cart rows show the offer price on themes that display the cart without recalculating totals.

= 3.1.4 – 29 November 2026 =
* Security: Prepare WooCommerce's excluded order statuses in analytics and campaign sorting, simplify the campaign counts query, and prepare schema migration clauses before combining them. 
* Improvement: Frequently Bought Together has no limit on suggested products. The builder now recommends up to 5 products instead.

= 3.1.3 – 26 November 2026 =
* Security: Sanitize and validate storefront add-to-cart requests, including legacy campaigns and the Buy X Get Y product page form.
* Security: Legacy Bundle Discount add-to-cart requests are checked against the saved bundle before the cart changes.
* Improvement: Analytics counters use a plugin-specific object cache group, and counts already queued under the previous group are kept.
* Fix: Campaign output buffers always close in the same place they open, so a campaign can no longer close or leave open a buffer belonging to the theme or another plugin.
* Fix: Analytics counts that fail to save are retried instead of lost, and counts for deleted campaigns are no longer recorded.
* Fix: Bundles and Growth Tools accept products that are available on backorder.
* Fix: Campaigns keep their full width on themes that shift wide-aligned blocks.

= 3.1.2 – 18 November 2026 =
* Security: Validate and sanitize REST input for Analytics, Settings and the Frequently Bought Together preview.
* Improvement: Checkout visits are counted with the WooCommerce session instead of WowRevenue cookies, and the old revenue_cart_hash and revenue_cart_stats cookies are removed.
* Improvement: Suggested privacy policy text describing the campaign activity WowRevenue records on the site.
* Improvement: Activating the plugin no longer redirects to the WowRevenue dashboard.
* Improvement: More accurate Pro feature descriptions in campaign settings and on the Overview upgrade card.
* Fix: Volume Discount campaigns keep their saved offer type when reopened in the builder.
* Fix: Plus separator icons in Bundle and Frequently Bought Together campaigns use the correct background shade.

= 3.1.1 – 29 October 2026 =
* Fix: Volume Discount on variable products shows the variation choices inside each tier and hides WooCommerce's own selector, even when the campaign's saved product differs from the product being viewed.
* Fix: Removed a layout override that left blank space under Add to Cart on flex-based themes, such as Woodmart with Elementor, on mobile.
* Fix: Frequently Bought Together finds its product on the Cart, Checkout and thank-you pages.
* Fix: Cart and Checkout blocks match each campaign to the correct cart line when the product link is unavailable.
* Fix: Next Order Coupon shortcodes in customer order emails render for the recipient's own order.
* Fix: Legacy Buy X Get Y no longer leaves an empty cart row when its trigger product is removed, which could cause a mini-cart error.
* Fix: Legacy campaigns display at the Checkout after-shipping position.
* Fix: Full-width Countdown Timer and Spending Goal bars no longer overflow when they have padding.
* Fix: Volume tiers using the {qty-x} and {qty-y} tags stay recognised as Buy X Get Y offers in the builder.
* Improvement: Activation and deactivation messages show the campaign name instead of its ID.
* Improvement: Clearer Pro feature descriptions and a more compact upgrade card on the Overview page.
* Security: Verify order access before deriving thank-you campaign context and product permissions before linked-product changes.
* Security: Restrict generated legacy design styles, scope shared WooCommerce searches, and filter stock HTML.
* Security: Restrict public Mix and Match previews to eligible offers and validate quantities before variation processing.
* Improvement: Keep mixed-tier dispatch implementation in the compatible extension and remove unused public impression ingestion.
* Improvement: Apply the explicit HTML policy to generated price returns while preserving currency and RTL markup.
* Fix: Preserve legacy popup, sitewide and shortcode styles outside HTML filtering, and keep cart/checkout before and after placements independent.

= 3.1.0 – 27 October 2026 =
* Fix: Preserve legacy campaign styles during late rendering and AJAX updates without repeating shared styles.
* Fix: Apply FBT editor preview discounts once and refresh prices when switching the pricing basis.
* Security: Escape dynamic campaign template attributes.
* Security: Restore published V2 CSS sanitization, Bundle product guards, coupon checks, and verified installation failure handling.
* Fix: Preserve configured AJAX URLs and PHP slider metadata in the legacy storefront scripts.
* Fix: Align Analytics navigation and APIs with WooCommerce report permissions, including Shop Manager access.
* Fix: Handle incomplete legacy offers and reward selections, restore floating Volume output, and load coupon email styling safely.
* Fix: Legacy thank-you-only coupons skip missing My Account placements without PHP warnings.
* Improvement: Versioned integration API and retirement of obsolete integration entry points.
* Fix: Shipping caches now reflect available campaign capabilities when an extension becomes unavailable.
* Fix: Installing a recommended plugin now requires a separate Activate action before enabling it.
* New: Full legacy V2 campaign editor within the V3 administration interface.
* New: Normal Discount creation in the V3 campaign gallery.
* Improvement: Independent V2 data-format and editor API versioning, with protected V2/V3 save boundaries.
* Fix: Preserve legacy settings and campaign ownership when editing, duplicating and managing campaigns.

= 3.0.0 – 11 October 2026 =
* Security: Added nonce verification to cart-total and product-view AJAX requests.
* Fix: Campaign initialization now waits for page content and deferred scripts to load.
* Fix: Frequently Bought Together now respects individual quantity selections and synchronizes companion quantities only when required.
* Fix: Buy X Get Y now respects the repeat-offer setting when calculating reward prices and accepts zero-discount rewards.
* Fix: Volume Discount savings badges respect WooCommerce currency formatting, variable tiers honor the selected price basis, and preview titles match the storefront.
* Fix: Custom campaign theme colors remain synchronized when switching templates.
* Fix: Mix and Match supports decimal tier amounts and displays the selected bundle's regular total in Block Cart.
* Fix: Campaign sales reports account for order status and refunds, and displayed revenue uses the store's currency formatting.
* New: Bundle Product, sell a bundle as a real WooCommerce product.
* New: Mix and Match Product, let shoppers build their own box as a WooCommerce product.
* New: Volume and Buy X Get Y offers now work with the Add to Cart button on the product page.
* New: Notice on campaigns that use features unavailable on the site.
* Improvement: Rebuilt campaign builder and storefront for speed.
* Improvement: No third-party tracking.

= 2.3.2 – 29 September 2026 =
* Improvement: Renamed the plugin to "WowRevenue - Product Bundles & Bulk Discounts" for clarity in the plugin directory and admin list.
* Improvement: Removed the upgrade section from the Overview page.

The full release history is included in changelog.txt in the plugin package.
