=== Klarna for WooCommerce ===
Contributors: klarna, krokedil, automattic
Tags: woocommerce, klarna, ecommerce, e-commerce
Donate link: https://klarna.com
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.0
WC requires at least: 5.6.0
WC tested up to: 11.4.1
Stable tag: 4.14.3
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Grow your business for increased sales and enhanced shopping experiences at no extra costs.

== Description ==
=== Millions shop and pay with Klarna ===

Klarna is the preferred payment option for both brands and customers, used by millions of shoppers every month, online and in-store.

| **100M+ Shoppers** | **2.9M+ Daily Transactions** | **720K+ Retailers Globally** |

=== More ways to pay, more purchases ===

Grow your business with our flexible payment options and smart shopping solutions. Unlock higher purchase power for your customers by giving them the full flexibility of how and when they want to pay. Brands using Klarna see:

| **40%** increase in average order value | **20%** increase in conversion | **45%** higher purchase frequency |

You’ll always be paid in full and upfront, while your customers pay at a later date. Klarna supports high value orders, and everyday purchases. Payment options include:

| **Feature**                        | **Description**                                                                                                                |
|------------------------------------|--------------------------------------------------------------------------------------------------------------------------------|
| **Pay Now, with direct payments**  | Pay Now accepts all direct payments for a fast, convenient checkout.                                                           |
| **Buy now, Pay Later**             | Pay Later is a deferred payment that will give shoppers an extra 14 or 30 days before they buy.                                |
| **Pay In N**                       | Pay in N lets you split your payment in several payments, spread over a relatively short amount of time, typically less than 60 days, and does not carry interest. Two most common variations are Pay in 4 and Pay in 3. |
| **Financing**                      | Financing offers long-term, monthly payments to make larger purchases possible for your customers. Available in 6, 12, 18, and 24 month terms. |

Go to [Klarna](https://www.klarna.com) to get details about all payment methods and their availability by market.

=== How to Get Started ===
* [Sign up for Klarna](https://www.klarna.com/international/business/woocommerce/).
* Install the plugin on your site.

=== Smart Solutions to Maximize Sales ===

- **On-site messaging**: Personalized messaging throughout the shopper journey for higher conversion rates.
- **Express checkout**: A faster checkout process to lower the threshold for purchase completion.

=== Standalone payment methods complementing your existing checkout with a Klarna hosted widget ===
For more details, visit the [Klarna Payments page](https://woocommerce.com/products/klarna-payments/).

== Installation ==
1. Upload plugin folder to to the "/wp-content/plugins/" directory.
2. Activate the plugin through the "Plugins" menu in WordPress.
3. Go WooCommerce Settings –> Payment Gateways and configure your Klarna Payments settings.
4. Read more about the configuration process in the [plugin documentation](https://docs.krokedil.com/klarna-payments-for-woocommerce/).

== Frequently Asked Questions ==
= Which countries does this payment gateway support? =
Klarna Payments works for merchants in Australia, Austria, Belgium, Canada, Czech Republic, Denmark, Finland, France, Germany, Greece, Ireland (Republic of Ireland), Italy, Netherlands, New Zealand, Norway, Poland, Portugal, Romania, Spain, Sweden, Switzerland, United Kingdom and United States.

= Where can I find Klarna Payments for WooCommerce documentation? =
For help setting up and configuring Klarna Payments for WooCommerce please refer to our [documentation](https://docs.krokedil.com/klarna-payments-for-woocommerce/).


== Screenshots ==

1. On-site messaging
2. Express checkout

== Changelog ==
= 2026-12-15    - version 4.14.3 =
* Tweak         - The "Export order for support" button in the Klarna order management box now sits directly under Scheduled actions, instead of below the Advanced section.
* Fix           - Fixed the Klarna Express Checkout button being clickable on the product page for a variation that is out of stock, which emptied the customer's cart. Also fixed Klarna Express Checkout failing for variations with an "Any" attribute.
* Fix           - Fixed capture, cancel, update and refund failing with "Klarna Payments credentials are missing" when "Combine EU credentials" is enabled. This affected orders and subscription renewals from purchases made before the setting was enabled.
* Fix           - Fixed Klarna Express Checkout orders being left unpaid with "Klarna payment was not approved." when the customer chose to create an account on the checkout page.

= 2026-12-09    - version 4.14.2 =
* Tweak         - Klarna Express Checkout (one step) now locks the order while Klarna confirms the payment, and puts the order on hold instead of completing it if the order total does not match the amount Klarna authorized.
* Tweak         - The payment authorization callback from Klarna now carries a secret that belongs to the Klarna session, and a callback without it is refused. Repeated callbacks are limited per Klarna session, so the endpoint can no longer be used to queue background jobs and requests to Klarna in volume.
* Tweak         - The key that verifies Klarna Express Checkout notifications is now masked in the log, like other credentials.
* Tweak         - Klarna Express Checkout (two step) no longer sends an order that is already paid to Klarna a second time, so the link to the original Klarna order is kept for capture and refund.
* Tweak         - When a customer with an existing store account signs in with Klarna for the first time, only their address details are updated. Their password, role and other account settings are kept.
* Tweak         - Removed the "Combine payment methods" setting at Klarna's request. Klarna is now always shown as one payment method per Klarna payment category. Stores that had the setting enabled switch back automatically when they update.

= 2026-12-02    - version 4.14.1 =
* Tweak         - The Sign in with Klarna settings now link to the documented siwk_scope filter instead of an outdated external page, and note that every additional scope must be enabled for the client in the Klarna Merchant Portal.
* Tweak         - Order management errors are now logged when Klarna cannot be reached, and the order note includes the reason.
* Tweak         - Resolved findings from the WooCommerce.com code tests.
* Tweak         - The notice about the separate Klarna Order Management plugin is now also shown to merchants who use Kustom Checkout.
* Tweak         - The capture order note now shows the amount actually captured, adds the order total when the two differ, and says whether the Klarna order is fully captured.
* Fix           - The feature availability check now works with older Klarna API credentials that are not prefixed klarna_, so merchants no longer need to generate new credentials to avoid an "Invalid credentials" error when saving the settings.
* Fix           - Klarna Express Checkout (one step) now sends the product ID as the line item reference when a product has no SKU, the same as the regular Klarna checkout, instead of sending an empty reference.
* Fix           - Klarna Express Checkout one-step orders now follow Klarna's fraud assessment in the same way as the regular checkout.
* Fix           - The Klarna On-Site Messaging shortcode now works wherever it is rendered, so placements added through page builders, headers, footers or theme templates show up instead of staying empty.
* Fix           - Klarna Express Checkout (two step) now shows an error notice on the cart and product page when the payment can't be started, instead of doing nothing.
* Fix           - The Klarna order management box no longer offers Capture or Cancel for an order that has order management turned off or has not been paid, and hides the actions dropdown when there is nothing to choose.

= 2026-11-17    - version 4.14.0 =
* Feature       - Added an "Export order for support" button to the Klarna Order Management box on the order page, which downloads the order data, order notes and system status report as a JSON file to send to support.
* Feature       - Added support for passing interoperability data to third party payment providers using Klarna Express Checkout.
* Enhancement   - Klarna Express Checkout now logs every step of a purchase, including webhook notifications that are rejected or fail, and adds order notes when a payment is completed or the customer reaches the order received page before Klarna confirms it. Errors from creating, testing or removing the KEC webhook are now shown on the settings page instead of being lost.
* Tweak         - The WooCommerce system status report now shows all Klarna for WooCommerce settings once, including Express Checkout, On-site messaging, Sign in with Klarna and Order Management, and drops the outdated Klarna Payments request log.
* Tweak         - The "Export order for support" file now includes the order as Klarna has it, masked like the plugin logs, so support can compare the WooCommerce and Klarna sides of an order.
* Tweak         - The integration metadata header sent to Klarna now includes the WooCommerce, WordPress and PHP versions, and is also sent on order management and Express Checkout requests.
* Fix           - Fixed Klarna captures failing with "Captured amount is higher than the remaining authorized amount" for orders paid partly with a YITH gift card, when the order was set to completed from the edit order page.
* Fix           - Fixed a "Klarna is not defined" error in the classic checkout when the Klarna script had not finished loading. This error could also stop the payment widget from appearing on slow connections.
* Fix           - Fixed the order note for a rejected capture not explaining when Klarna could not charge the customer.

= 2026-11-02    - version 4.13.6 =
* Tweak         - Removed the Add-ons tab on the settings page.
* Tweak         - Support tickets now attach the WooCommerce system status report as text, the same report as WooCommerce's "Get system report" button.
* Fix           - Fixed a fatal error in the block checkout that could occur when extended debugging was enabled.

= 2026-10-26    - version 4.13.5 =
* Tweak         - Renamed the "Oceania Market" settings section to "Oceanian Market" to match the European and North American market labels.
* Tweak         - Improved wording and consistency of settings texts for credentials, checkout flow, On-site messaging cart placements, Express Checkout webhook and Sign in with Klarna scopes.
* Fix           - Fixed the krokedil_wp_api_mask_log_data filter not turning off masking for order management and other plugin log entries.
* Fix           - The cart is now emptied after an order is completed with Klarna Express Checkout one-step.
* Fix           - Fixed Klarna Express Checkout one-step reusing a completed order when the customer made another purchase in the same session. Authorization tokens are now URL-encoded in Klarna API requests.
* Fix           - Tightened validation of the Klarna client ID setting.

= 2026-10-12    - version 4.13.4 =
* Enhancement   - Masked customer personal, and other sensitive data and credentials in the plugin log.
* Fix           - Order details are now only added to the pay for order page when WooCommerce would show the payment form: the request carries the order's key, the customer may pay for the order, the order still needs payment, and a guest has confirmed the billing email.

= 2026-10-05    - version 4.13.3 =
* Enhancement   - Improved handling of Klarna authorization callbacks and background processing.
* Enhancement   - Improved handling of client-side checkout diagnostics by applying message size and submission limits to support more reliable and controlled logging.
* Enhancement   - Added a subscription note with the new recurring token when it is replaced, for example when a failed renewal order is paid by the customer.
* Fix           - Fixed recurring shipping options not being shown in the block checkout for subscriptions with a free trial, which prevented the customer from choosing a shipping method for the subscription.

= 2026-09-28    - version 4.13.2 =
* Enhancement   - Made improvements to the handling of the Klarna Express Checkout one step flow.
* Enhancement   - Removed dead code and made general code-quality improvements.
* Fix           - Fixed subscriptions created through a $0 initial checkout never switching to automatic renewals after a renewal order was paid with Klarna.

= 2026-09-14    - version 4.13.1 =
* Fix           - Added origin and nonce verification to the Sign in with Klarna sign-in endpoints. Reported by Ilyess Ghalem of Fraudless.tech (https://fraudless.tech).
* Fix           - Improved capability checks for admin actions.

= 2026-08-25    - version 4.13.0 =
* Feature       - Added support for the Klarna cross border add on. A purchase can now be made in a currency the customer's market does not settle in, signed by the credential set Klarna has granted that market and currency. The credential set used is stored on the order, so order management, subscription renewals and refunds keep using the account that authorized the purchase.

= 2026-08-17    - version 4.12.2 =
* Enhancement   - Added support for selecting a custom WooCommerce order status to trigger Klarna order capture.
* Fix           - Fixed a fatal error on the order-pay page that occurred when the order no longer existed.
* Fix           - Fixed an issue where setting Logging to "Yes (with extra debug data)" disabled the plugin's logging, instead of adding extra debug data to them.
* Fix           - Resolved a compatibility conflict with the "Kustom Checkout for WooCommerce" plugin that could cause WooCommerce refund processing to fail when both plugins were active.

= 2026-08-10    - version 4.12.1 =
* Enhancement   - Improve the JWT token parsing and validation for SIWK.
* Fix           - Fixed an issue where closing the Express Checkout modal during the payment flow caused an error when reopening it.
* Fix           - The order's shipping address is now sent to Klarna when paying for an existing order, instead of falling back to the billing address.
* Fix           - Fixed a JavaScript error ("Uncaught TypeError: Cannot read properties of null (reading 'shadowRoot')") that could occur on pages where the KEC script was enqueued but the KEC button markup was not rendered.

= 2026-08-03    - version 4.12.0 =
* Feature       - On-site messaging functionality is now built directly into the plugin, eliminating the need for external code packages.
* Feature       - Express Checkout functionality is now built directly into the plugin, eliminating the need for external code packages.
* Feature       - Sign in with Klarna functionality is now built directly into the plugin, eliminating the need for external code packages.
* Fix           - The Two-Step Klarna Express Checkout flow now works as expected when the redirect checkout flow is used.
* Fix           - Fixed an issue where Klarna orders could fail to complete on stores using multiple currencies, when the shopper's currency was different from the store's default currency.
* Fix           - Refunds containing zero-value order lines, such as free products or free shipping, no longer fail with a division-by-zero error.

= 2026-06-22    - version 4.11.0 =
* Feature       - Added a new "Combine payment methods" setting. When enabled, Klarna is displayed as a single payment method named "Pay with Klarna" in the checkout, and the customer can choose between the available Klarna payment options inside the Klarna widget.
* Tweak         - Switched from the interoperability token to the network session token.
* Fix           - Fixed an issue where a partial refund could trigger a fatal `DivisionByZeroError` if the product quantity was left at `0`. Thank you [@blenardpazari](https://github.com/blenardpazari)!
* Fix           - Fixed an issue where the cancel action didn't show in some cases.

= 2026-05-25    - version 4.10.7 =
* Fix           - Fixed a PHP warning that occurred when an invalid or missing client ID was provided for boost features.
* Fix           - Fixed a PHP deprecation warning on the checkout page caused by the gateway description being unset.
* Fix           - [KEC] Added a one step flow check to ensure a valid client ID is found before attempting to register module data.
* Fix           - [KOSM] Added a check to ensure a valid client ID is found before attempting to register module data.

= 2026-05-11    - version 4.10.6 =
* Enhancement   - Enhanced error handling for the settings page package, to prevent fatal errors and provide clearer feedback when errors occur.
* Tweak         - Updated the remote settings page config fetch URL to use the main source instead of develop.
* Fix           - wp_debug_backtrace_summary is now used to build the stacktrace included in the plugin logs. This resolves an issue where a fatal error could occur in the order management metabox in some environments.

= 2026-04-28    - version 4.10.5 =
* Tweak         - Added a 'translators' comment to each translatable string that describes whether it is customer-facing or merchant-facing.
* Tweak         - The integrated order management now uses the same logging file and logging setting as the rest of Klarna for WooCommerce.
* Fix           - Added an order note when changing the order status to completed, if no capture request is sent because auto-capture or order management is inactive for the order.
* Fix           - Added an order note when a new recurring token is created after changing the payment method for a subscription order.
* Fix           - Fixed an issue where the manual order management action dropdown would render incorrectly in the order metabox.
* Fix           - Fixed an issue where the payment method name on the order edit page in WooCommerce admin showed an incorrect title for orders not placed through Klarna Payments.

= 2026-04-27    - version 4.10.4 =
* Fix           - [KOSM] Fixed reference to undefined variable in the cart block integration.
* Fix           - [KOSM] Fixed cart being replaced with a dummy element when On-Site Messaging is enabled on the blocks cart page.
* Change        - Changed minimum supported PHP version to 8.0.

= 2026-04-21    - version 4.10.3 =
* Enhancement   - Added error messages to the credentials settings to notify users when an invalid Klarna client ID is entered.
* Fix           - Interoperability token scripts will now only be enqueued if a client ID is present, preventing unnecessary script loading when not required.
* Fix           - Added the request URL as the 2nd parameter to the 'http_headers_useragent' filter so other plugins can use it to modify the user agent string accordingly.
* Fix           - [SIWK] The authentication flow now works in both popup and redirect modes.
* Fix           - [KEC] Clarified the description for the `kec_flow` setting to indicate that the one step flow is now available to all users.

= 2026-04-16    - version 4.10.2 =
* Fix           - Fixed improper registration of AJAX events for order management.

= 2026-04-09    - version 4.10.1 =
* Fix           - Sanitize the client id before using or saving it to the settings.

= 2026-04-08    - version 4.10.0 =
* Feature       - Added an "orders with the same reference" section to the Klarna Order Management admin metabox to show other WooCommerce orders sharing the same Klarna transaction ID, helping merchants identify related or duplicate orders. The filter 'kom_skip_matching_reference_orders' allows the disabling of this feature.
* Enhancement   - Improved performance and accuracy of the scheduled actions query.

= 2026-03-31    - version 4.9.0 =
* Feature       - [KEC] Express Checkout now supports a one-step flow for all users, simplifying the purchase process.
* Feature       - Added support for an optional redirect checkout flow.
* Fix           - Updated the "Set-up guidelines" link on the settings page.
* Tweak         - [Support] Explicitly disabled autoloading the system report option to prevent it from being loaded on every request, as it is only needed when issuing a request, and viewing the system report.

= 2026-03-24    - version 4.8.0 =
* Feature       - Order management functionality is now built directly into the plugin, eliminating the need for external code packages.

= 2026-03-23    - version 4.7.1 =
* Enhancement   - Introduced the `kp_wc_api_request_body_args` filter to provide more specific API request customization and removed duplicate filtering previously applied via `kp_wc_api_request_args`.
* Tweak         - Added a group name to the scheduled action `kp_wc_authorization` to improve filtering of related scheduled actions listed on the order admin page.
* Tweak         - Due to recent changes in WC, a generic error message is displayed when an error occurs during payment processing. This has now been fixed to show the actual error message.

= 2026-02-25    - version 4.7.0 =
* Feature       - Added Integrator tagging to requests, enabling data collection for improved customer experience, performance tracking, and incident resolution.
* Enhancement   - Added filter 'klarna_get_customer_type' to allow overriding Klarna Payments customer_type (b2c/b2b).
* Fix           - Resolved an issue where the credentials section's active/inactive status badge on the settings page did not display correctly.
* Fix           - [SIWK] Resolved an issue where SIWK did not function correctly when using the popup authentication flow.
* Fix           - [SIWK] Resolved notice "_load_textdomain_just_in_time was called incorrectly".
* Tweak         - [Settings page] Removed the "Addons" tab.

= 2026-02-18    - version 4.6.4 =
* Fix           - Fixed an issue where payment would fail due to missing fragment data.

= 2026-02-11    - version 4.6.3 =
* Fix           - Fixed an issue where the amount shown for part payments would not be updated in the Klarna "Learn more" modal when the cart total changed.

= 2026.02.04    - version 4.6.2 =
* Fix           - [KEC] The Klarna Express Checkout webhook setting now only appears when the KEC flow is set to "One step", as intended.
* Fix           - [KOSM] Added support for On-Site messaging on the blocks cart page.
* Fix           - [KOSM] Fixed an issue where the Onsite Messaging debug mode was not functioning as expected.
* Fix           - [Settings page] Fixed an issue where the `system-report.json` file was not correctly attached when submitting support requests via the HelpScout beacon.

= 2026.01.20    - version 4.6.1 =
* Fix           - Resolved a PHP warning ("Undefined array key 'send_shopping_data'") that could occur if plugin settings had not been saved after the latest update.

= 2026.01.19    - version 4.6.0 =
* Feature       - Added setting "Share shopping data with Klarna" to enable Supplementary Purchase Data being sent to Klarna, providing additional transaction context to improve payment outcomes and customer experience.
* Feature       - Added support for the Fluid Checkout for WooCommerce plugin.
* Feature       - [KEC] Added setting to select which flow to use for KEC when both one step checkout and two step flows are available and a AP key exists.
* Fix           - Resolved an API error when capturing zero-value synchronized subscription orders.
* Fix           - Added default values to order customer data to prevent errors when customer information is missing or undefined.
* Fix           - Fixed an issue that could happen when changing API keys and we do not remove an old acquiring partner key that's no longer valid.
* Fix           - [Woocommerce] Improved error handling in 'CartCustomer' by checking the availability of the checkout object before accessing it, preventing potential errors when the checkout is unavailable.
* Fix           - [KEC] Fixed an issue where the one step checkout flow would not be prioritized when both flows were available.

= 2025.12.04    - version 4.5.0 =
* Feature       - [KEC] Add support for Klarna Express Checkout one step checkout for AP partners using the V2 WebSDK.
* Feature       - Set the payment method title for the WooCommerce order based on the payment method used from Klarna.
* Change        - [SIWK, KOSM] Migrated Sign-in with Klarna, Onsite messaging and Klarna interoperability token to Klarna's V2 WebSDK.
* Enhancement   - Updated how we store feature availability in Klarna for API credentials.
* Enhancement   - Improved when we load some Klarna features to prevent them from loading on each page.
* Fix           - Removed a reference to Klarna Checkout in an error message when getting a 403 error from Klarna's API.
* Fix           - Fixed an issue where the customer token was missing for HPP purchases for subscriptions when using the block checkout.

= 2025.11.17    - version 4.4.1 =
* Fix           - Temporarily disabled the interoperability token feature.

= 2025.10.27    - version 4.4.0 =
* Feature       - [KOM] Integrated the metabox package to enhance the order management metabox functionality.
* Feature       - [KOM] Added filter 'kom_skip_scheduled_actions' to allow disabling the display of scheduled actions on the admin order page.
* Fix           - Fixed a fatal error that could occur when accessing the edit cart page from the WordPress admin.

= 2025.10.08    - version 4.3.1 =
* Fix           - Resolved a fatal error that could occur when clearing stored logs using the support package.

= 2025.10.01    - version 4.3.0 =
* Feature       - Klarna Order Management is now built into the plugin.
* Fix           - [KEC] Fixed a potential issue that could happen if we tried to initialize the KEC button before the Klarna Payments script was loaded and had registered the 'Klarna.Payments.Buttons' object in the window.
* Tweak         - The pay button text in the block checkout now displays a different label for free orders: 'Pay with Klarna (free)'. This can be customized using the 'kp_blocks_order_button_label_free' filter.

= 2025.09.01    - version 4.2.0 =
* Feature       - Implemented a support package integration, to enable optional logging and issue reporting in the system report.
* Feature       - Scheduled actions for the current order are now displayed on the admin order view.
* Fix           - Resolved issue with processing subscription renewals in the block checkout.
* Fix           - Resolved issue where virtual product-only orders could be set to order status 'on hold', when using combined EU credentials.
* Tweak         - Tweaked the design of the plugin settings page tabs.
* Tweak         - Updated the 'What is Klarna' link to be unique for Switzerland.

= 2025.06.25    - version 4.1.4 =
* Fix           - [KOSM] Resolved a '_load_textdomain_just_in_time' notice.
* Fix           - [SIWK] Resolved a '_load_textdomain_just_in_time' notice.
* Fix           - Resolved an error that could occur when attempting to set the product type for order line items.
* Fix           - Resolved an 'Undefined array key' warning.

= 2025.05.12    - version 4.1.3 =
* Fix           - Resolved issue with subscription renewal from 'My account' for WooCommerce Subscriptions.
* Fix           - Resolved issue that in certain circumstances could cause the checkout to reload infinitely.
* Tweak         - Improved frontend logging.

= 2025.04.28    - version 4.1.2 =
* Fix           - Resolved the Express Checkout option being shown in the cart for free orders.
* Fix           - Resolved session related issue for pay for order.
* Fix           - Resolved the cart hash not being updated for some cart changes.

= 2025.04.03    - version 4.1.1 =
* Fix           - Removed empty array metadata from Klarna unavailable features request to comply with Klarna's required object format.

= 2025.04.01    - version 4.1.0 =
* Feature       - Added the 'kp_get_customer_type' filter for modifying the customer type.
* Feature       - Added the Klarna interoperability token.
* Fix           - Added a control to check whether the checkout should be reloaded. This should address the issue where if placing orders without an account is disabled caused a checkout error.
* Tweak         - Updated the platform plugin data.

= 2025.03.14    - version 4.0.3 =
* Fix           - Limit the max size of a log message from the frontend to 1000 characters to prevent large logs from being created.

= 2025.02.20    - version 4.0.2 =
* Fix           - Bumped release version.

= 2025.02.20    - version 4.0.1 =
* Fix           - Resolved issue where users with some unavailable Klarna feature set for their credentials, sometimes had KP made unavailable when saving their settings. Settings needs to be saved again for an update to take place, where this is an issue.

= 2025.02.18    - version 4.0.0 =
* Feature       - Added credential-based visibility for the different Klarna features.

= 2025.02.17    - version 3.9.2 =
* Feature       - Added support for subscriptions in the block-based checkout.
* Tweak         - Added a privacy notice under the Credentials section.
* Tweak         - Added environmental information to the order.
* Fix           - Fixed potential for fatal error on check if order is created via block-based checkout or not.

= 2025.01.20    - version 3.9.1 =
* Fix           - Fixed active/inactive badge not always showing the expected status.

= 2025.01.13    - version 3.9.0 =
* Feature       - Added active/inactive badge to features in settings.
* Feature       - [KOSM] Added enable/disable setting for KOSM.
* Tweak         - Orders rejected by Klarna after the order has been placed in WooCommerce will now receive status "failed".
* Tweak         - Added "Select all" country option to credentials section in settings.
* Tweak         - Removed filter for payment method title.
* Fix           - Resolved the Klarna Payments block not showing for the twentytwentyfour theme's blocks checkout.
* Fix           - Resolved "Incompatible with blocks" warning for Klarna Payments in the block checkout editor.
* Fix           - Resolved "Textdomain was called incorrectly" notice.
* Fix           - [KOSM] Resolved "Attempt to read property on null" warning.
* Fix           - [KOSM] Resolved data-environment tag not being set correctly.
* Fix           - [SIWK] Fixed faulty formatting for scope and removed invalid scope.
* Fix           - Bumped release version.

= 2024.11.12    - version 3.8.3 =
* Fix           - Fixed an issue where the customer could place an order on the pay for order page without consenting to the terms and conditions.
* Tweak         - The checkout will be blocked while the checkout is being processed.
* Tweak         - If the locale is modified, the existing session will be dropped, and a new one will be created. This should ensure that Klarna has the correct locale, and improve compatibility with i18n plugins.
* Feature       - [KOSM] Added the 'kosm_show_everywhere' filter hook to allow the placement to be shown on all pages.
* Tweak         - [KOSM] Updated the product description.
* Tweak         - [KEC] The KEC button will remain hidden on a variable product page until a variant is selected.
* Tweak         - [KEC] Updated the product description.
* Tweak         - [SIWK] Updated the product description.
* Fix           - [Settings] Fixed an issue where the preview would still show the old preview after updating the settings until the user refreshes the page.
* Fix           - Bump release version.

= 2024.11.12    - version 3.8.2 =
* Fix           - Fixed an issue where the customer could place an order on the pay for order page without consenting to the terms and conditions.
* Tweak         - The checkout will be blocked while the checkout is being processed.
* Tweak         - If the locale is modified, the existing session will be dropped, and a new one will be created. This should ensure that Klarna has the correct locale, and improve compatibility with i18n plugins.
* Feature       - [KOSM] Added the 'kosm_show_everywhere' filter hook to allow the placement to be shown on all pages.
* Tweak         - [KOSM] Updated the product description.
* Tweak         - [KEC] The KEC button will remain hidden on a variable product page until a variant is selected.
* Tweak         - [KEC] Updated the product description.
* Tweak         - [SIWK] Updated the product description.
* Fix           - [Settings] Fixed an issue where the preview would still show the old preview after updating the settings until the user refreshes the page.

= 2024.10.30    - version 3.8.1 =
* Fix           - [SIWK] Fixed and issue with the "Sign in with Klarna" showing even when the feature was disabled.

= 2024.10.25    - version 3.8.0 =
* Feature       - Added support for "Sign in with Klarna" for an improved way to drive shoppers straight to the checkout, with all their preferences already set.

= 2024.10.23    - version 3.7.4 =
* Fix           - Fixed an undefined index warning related to new settings.
* Fix           - [KOSM] Fixed the On-site messaging preview not changing to reflect the selected theme.
* Fix           - [KOSM] Fixed an uncaught error when rendering the On-site messaging preview.
* Tweak         - [KEC] The Klarna Express Checkout ("KEC") button will now be hidden on a variable product page until a variant is selected.
* Tweak         - [Settings] Added links to plugin and additional resources.

= 2024.09.13    - version 3.7.3 =
* Fix           - Fix an issue with getting the correct credentials in some cases when not using the combined setting for EU countries.

= 2024.09.12    - version 3.7.2 =
* Fix           - Fixed a undefined index warning related to new settings.

= 2024.09.11    - version 3.7.1 =
* Fix           - Fixed a issue with getting the correct client id when not combining all EU countries into a single setting.
* Tweak         - Bumped version for krokedil/woocommerce dependency.

= 2024.09.11    - version 3.7.0 =
* Changed       - Changed the settings page to follow a new design that's more streamlined and matching with Klarnas other products.
* Changed       - Changed the payment method name to be Klarna instead of Klarna Payments.
* Feature       - Added a setting to combine all EU country credentials into a single setting field, for cases where you use the same merchant id and secret for multiple countries that you sell to with Klarna Payments.
* Feature       - Added settings for each region to have their own Client ID that can be used by On-Site Messaging, Express Checkout and other products from Klarna instead of these having to add the setting separately. This will also allow for more control of the regions these features are available in.
* Feature       - Added a setting to set what countries are available for the payment method. This will be skipped if it is empty to prevent issues until stores can update the setting properly.
* Feature       - Added a Support tab on the settings page for the gateway. This will allow stores to open a support ticket directly with Krokedil from the plugin, and has the ability to attach the system report. And has links to other resources such as plugin documentation and information.
* Feature       - Added a Addons tab on the settings page for the gateway. This will show other plugins developed by Krokedil that work well together with the plugin that can provide additional features to the WooCommerce store.
* Fix           - Fixed potential issues caused by other plugins having similar composer dependencies but with different versions by scoping the plugins dependencies.
* Fix           - Fixed some issues in the credentials check that runs when settings are saved.

= 2024.09.09    - version 3.6.2 =
* Enhancement   - Performance improvements related to session management.

= 2024.08.28    - version 3.6.1 =
* Fix           - Fixed a critical error when retrieving PW gift card from a Woo order.
* Fix           - Fixed a division by zero when calculating the tax rate.
* Fix           - Fixed an undefined index warning by ensuring that PW gift card exists before attempting retrieval.
* Fix           - Resolved an issue where Chrome ignored the autocomplete attribute for Australian credentials.
* Fix           - Fixed an issue where the product image URLs where sent to Klarna even when the setting was disabled.
* Tweak         - Updated the default Klarna logo.

= 2024.08.19    - version 3.6.0 =
* Feature       - Added compatibility with "Linear Checkout for WooCommerce" plugin.
* Feature       - Added the 'kp_blocks_order_button_label' filter to change the order button label in the Klarna Payments block.
* Fix           - Fixed divide by zero error when calculating the tax rate.
* Tweak         - Addressed various Woo Quality Insights recommendations.
* Tweak         - You can now overwrite the recurring payment token from the admin Subscription page.
* Feature       - [KOSM] Added support for Slovakia.
* Feature       - [KOSM] Added support for Hungary.
* Feature       - [KOSM] Added 'kosm_hide_placement' filter hook for conditionally hiding the placement.

= 2024.05.13    - version 3.5.4 =
* Fix           - Fixed a critical error due to undefined method call.

= 2024.05.13    - version 3.5.3 =
* Fix           - [KOSM] Restored the theme setting "custom" (previously known as "none").
* Fix           - [KOSM] Resolved deprecation warning in PHP 8.2.
* Fix           - [KOSM] The disable KOSM admin banner will now only show if the KOSM plugin is enabled (previously it would always show as long as the KOSM plugin is installed).
* Fix           - [KOSM] The shortcode should now work as intended on non-shop pages.
* Tweak         - Enhanced compatibility with third-party gift card and coupon plugins.
* Tweak         - The "Klarna order id" label will now only be added to the email template if the Klarna order ID is set.

= 2024.04.23    - version 3.5.2 =
* Fix           - Update package version.

= 2024.04.22    - version 3.5.1 =
* Fix           - Fixed a critical error that happened under certain conditions if the KOSM plugin is active.

= 2024.04.22    - version 3.5.0 =
* Feature       - On-site messaging is now part of the Klarna Payments plugin. With this change we've moved to the new Web SDK and resolved deprecation warnings.
* Tweak         - Redacted sensitive information from the log.
* Fix           - Fixed an issue where multiple KEC buttons would appear on a variable product page every time the user picked a different variant option.
* Fix           - Moved to client_key which should resolve the client_id deprecation warning.

= 2024.04.02    - version 3.4.2 =
* Fix           - Retrieve the currency from the order where applicable. This should enhance compatibility with custom currency switchers.
* Fix           - Prevent order from being processed more than once through callbacks.
* Fix           - Resolve an issue where if the customer was redirected back to the store from the hosted payment page, an HTTP 409 error could occur.
* Tweak         - Use shipping country if the billing country field is unset. Defaults to store location if none is available.

= 2024.03.12    - version 3.4.1 =
* Fix           - Fixed an issue where the name of the previous payment gateway was set on the order after changing to, and paying with Klarna Payments.
* Fix           - Setting multiple tax rates with different priorities in WooCommerce tax settings should now work as expected.
* Fix           - Fixed an issue introduced in WooCommerce version 8.7.0 where a critical error would occur if the cart contained any coupon.

= 2024.01.31    - version 3.4.0 =
* Feature       - Add support to pass locale to Klarna Express Checkout.
* Fix           - Klarna Express Checkout will no longer compare the shipping address to the KEC provided address when delivery address is forced to be the billing address.
* Fix           - Fixed an issue with WooCommerce Subscriptions that would cause a recursion error when canceling a subscription with a Klarna Payments payment method.

= 2024.01.16    - version 3.3.1 =
* Fix           - Remove the required flag from the KEC client identifier setting.

= 2024.01.15    - version 3.3.0 =
* Feature       - Added support for Klarna Express Checkout.
* Feature       - Added support for Post Purchase Upsell.
* Fix           - Fixed an issue with a undefined index when reading the enabled setting before it has been saved.
* Tweak         - Changed author and author uri for the plugin.

= 2023.12.06    - version 3.2.4 =
* Fix           – Added a check to ensure that a Klarna order is always, at most, processed once. This should prevent accidental order re-processing.
* Fix           - Fixed PHP 8 deprecation warnings.
* Tweak         - The API password fields in the plugin settings is now treated as a password field.
* Tweak         - Improved performance when retrieving the order. This is especially noticeable in stores with many orders (thanks @fitimvata!).
* Tweak         - Added an extra integrity check when verifying AJAX requests.

= 2023.11.07    - version 3.2.3 =
* Fix           - If Klarna Payment is the preferred payment gateway, the first payment category should be selected by default rather than the last one (current behavior).

= 2023.10.09    - version 3.2.2 =
* Fix           - Fixed a critical error due to the class "KP_Api" being undefined.
* Fix           - The plugin will no longer cause a critical error when its dependency, WooCommerce, is disabled.
* Fix           - Fixed an issue related to subscriptions where the incorrect "intent" would be set.
* Fix           - Pay for order should now work as expected.

= 2023.08.31    - version 3.2.1 =
* Fix           - Fix fatal error due to subscriptions class not available.

= 2023.08.31    - version 3.2.0 =
* Feature       - Added support for WC subscriptions.
* Enhancement   - You can now use the 'klarna_base_region' filter to change the regional endpoint (EU, US or OC).
* Tweak         - The KP regions in the settings should now appear in alphabetic order.
* Fix           - Revert changes related to the setting "What is Klarna". Enabling the setting should now hide the link (like it used to) instead of making it appear.

= 2023.07.26    - version 3.1.3 =
* Fix           - Fixed an issue where the customer type defaulted to B2C even when B2B was chosen in the settings.

= 2023.07.25    - version 3.1.2 =
* Fix           - The Klarna logo will now correctly be fetched from the session as originally intended, rather than defaulting to the use of the standard logo.
- Tweak         - We have removed the settings tab from the "Klarna Add-ons" page because its functionalities have been transferred to the plugin.
* Tweak         - We will now validate the API credentials based on the active mode, whether it's test or production. This enhancement should prevent the plugin from inaccurately attempting to verify production credentials when the test mode is in operation.

= 2023.06.28    - version 3.1.1 =
* Fix           - Fixed an issue with how we made our meta queries when trying to find orders based on a the Klarna session ID.
* Enhancement   - Added a validation to ensure that the order returned by our meta query actually is the correct order by verifying that the Klarna session ID stored matches the one we searched for.

= 2023.06.20    - version 3.1.0 =
* Feature       - The plugin now supports WooCommerce's "High-Performance Order Storage" ("HPOS") feature.
* Feature       - Added support for Hungary.
* Enhancement   - We will now use the WooCommerce JavaScript method $.scroll_to_notices() to scroll to notices when errors happen during checkout. This allows for custom overrides of the method. Thank you [@oxyc](https://github.com/oxyc)!
* Fix           - Fixed the compatibility with YITH Giftcards.
* Fix           - Fixed the compatibility with WooCommerce Advanced Shipping Packages


= 2023.05.16    - version 3.0.7 =
* Fix           - Fixed a critical error related to calculating the cart total sum. Previously, a fatal error would occur on certain PHP versions if a non-numeric item was encountered during the calculation (thanks @tobyaherbert!)
* Fix           - Fixed an issue where essential meta data required for proper order management was missing during the pay for order payment process.
* Fix           - Fixed an issue where the table rate shipping method used a different identifier during checkout compared to order management.

= 2023.04.11    - version 3.0.6 =
* Fix           - Fixed an issue where the client token would disappear due to a conflict with a third-party plugin, causing the Klarna payment options to not appear.
* Fix           - Pay for order should now work as expected.
* Fix           - When the order is being placed, the billing country should now be retrieved from the order directly. This should fix an issue with "Fluid Checkout PRO".
* Tweak         - API errors are now only displayed on the front-end if test mode is enabled. They will still be logged provided that logging is enabled.

= 2023.03.02    - version 3.0.5 =
* Fix           - Fixed an issue where using Smart Coupons would cause a BAD_VALUE if the coupon amount was greater than the total sum of the cart content.
* Fix           - Removed an extraneous comma which would result in a fatal error when using PHP version older than 7.3. Note: the minimum PHP version is 7.4.

= 2023.02.27    - version 3.0.4 =
* Fix           - Fixed an error message that could happen when updating your settings.
* Fix           - Fixed an issue where we would sometimes attempt to create sessions with Klarna for countries that you do not have settings for.
* Fix           - Fixed an issue in the logger where WordPress returns a boolean for the current WP_Hook instead of an array.

= 2023.02.24    - version 3.0.3 =
* Fix           - Fixed an issue with shipping not being present when loading the checkout page if the cart needs shipping.

= 2023.02.22    - version 3.0.2 =
* Fix           - Fixed an issue with cart fees not being processed properly, causing a potential error.
* Fix           - Fixed a notice caused by a new setting not being set.

= 2023.02.21    - version 3.0.1 =
* Fix           - Fixed an issue with the live api url for Klarna Payments.

= 2023.02.20    - version 3.0.0 =
* Feature       - Added support for WooCommerce Checkout blocks using Klarna Payments.
* Feature       - Added support for Romania.
* Feature       - Added a lot more filters to everything in the requests to Klarna, to make it easier to customize the data as needed.
* Enhancement   - Improved the logs for each request, with the ability to add a lot more information to each log. This will help with debugging issues faster.
* Enhancement   - Reduced the amount of requests needed to place an order with Klarna.
* Note          - This version contains a lot of major changes to the plugin, so please test thoroughly before updating to this version to ensure that it works as expected on your store.

= 2022.10.27    - version 2.12.1 =
* Fix           - Fixed a critical error when trying to clear the session.

= 2022.10.26    - version 2.12.0 =
* Feature       - Added support for "PW WooCommerce Gift Cards".
* Fix           – Fixed an issue where “null” is returned if the tax rate could not be retrieved.
* Tweak         - If Klarna Payments is enabled, it should now be available through the 'woocommerce_available_payment_gateways' filter. This is changed from being only available on the checkout page or when performing AJAX calls.
* Enhancement   – You can now use the ‘kp_locale’ filter to change the Klarna locale.

= 2022.09.27    - version 2.11.5 =
* Fix           - Fix the token fragment not being updated under certain conditions (thanks !@clifgriffin).
* Tweak         - It should no longer be any issue when KP and KCO are enabled simultaneously on the checkout.

= 2022.07.25    - version 2.11.4 =
* Fix           - Fix bug that prevent scripts from properly loading, making the checkout appear to freeze.

= 2022.07.25    - version 2.11.3 =
* Fix           - Fix undefined index.

= 2022.07.18    - version 2.11.2 =
* Fix           - Fix purchase country not being updated when the billing country is changed on the checkout page.

= 2022.07.13    - version 2.11.1 =
* Fix - Fixed an issue that would cause a critical error on versions of PHP older than 7.3. The WooCommerce team [strongly recommends](https://woocommerce.com/document/update-php-wordpress/) upgrading to PHP 7.4 for better performance and security.

= 2022.07.12    - version 2.11.0 =
* Enhancement   - Enhanced the checkout experience.
* Tweak         - Improved compatibility with third-party theme (thanks @swarnat!)

= 2021.05.30    - version 2.10.0 =
* Feature       - Add support for Greece locale (el_GR).
* Fix           - Fix incorrect shipping tax sometimes happening on non-integer VATs (thank you Avaroth!).
* Fix           - Fix "Internal server error" sometimes happening when the store's country and customer's country do not match region-wise.
* Fix           - Fix undefined index happening due to unsupported countries.
* Fix           - Fix issue where you could not switch between KP and KCO when both plugins were enabled in the checkout at the same time.
* Enhancement   - Klarna Payments is now available on the admin page which should improve compatibility with some third-party plugins.

= 2021.04.27    - version 2.9.1 =
* Fix           - Make sure that the checkout is fully unlocked after the Klarna popup window is closed by a customer.
* Fix           - Check if a country is supported before getting the currency. Fixes a undefined index error message.

= 2021.04.13    - version 2.9.0 =
* Feature       - Added support for Greece and Czech Republic.
* Enhancement   - The debug log messages that are saved on errors to the database are no longer autoloaded by us, and will only be loaded when asked for directly.
* Fix           - Fixed an issue with the Mexico support.
* Fix           - Fixed an issue that could occur where some plugins would strip the hashtag from the hex color in the settings, causing an error.

= 2021.01.19    - version 2.8.1 =
* Fix           - Fixed a potential fatal error when the create session request does not return a OK response.

= 2021.01.19    - version 2.8.0 =
* Feature       - Add support for Mexico.
* Fix           - Fixerd an issue causing the wrong payment method name to be set in some cases when using pay for order.
* Fix           - Fixed a error notice if the WooCommerce customer object is not set.

= 2021.12.07    - version 2.7.1 =
* Enhancement   - Countries that you have entered credentials for now show up on the status page.
* Enhancement   - We will now warn you if you have put Klarna into test mode without having any test credentials filled in.
* Enhancement   - Added an option to permanently remove the go-live banner on the admin page.
* Fix           - Fixed an issue that could let customers press the place order button multiple times that could cause double orders.

= 2021.11.17    - version 2.7.0 =
* Feature       - Add support for Ireland.
* Feature       - Add support for Portugal.
* Enhancement   - Add support for YITH Giftcards.
* Enhancement   - Add the request URL to the log for the plugin log. Thank you Maksim Kuzmin (github KuzMaxOriginal)
* Fix           - Fixed a notice on a permalinks check. Thank you Maksim Kuzmin (github KuzMaxOriginal)

= 2021.10.26    - version 2.6.1 =
* Fix           - Prevent any load events from happening during the checkout completion stage.
* Fix           - Fixed some undefined index errors.
* Tweak         - Change the Klarna documentation URL in the email setting.

= 2021.09.01    - version 2.6.0 =
* Feature       - Added support for the Polish market.
* Feature       - We will now save the last 15 requests to Klarna that had an API error and display them on the WooCommerce status page. This should help with getting error messages when you need to debug issues without going through the logs. These will also be in the status report that you can send to us for support tickets.
* Enhancement   - Added a warning message if you are not using pretty permalinks for your permalinks setting in WooCommerce.
* Enhancement   - Added translations for multiple languages for the text that is printed in Emails to customers when using Klarna as a payment method.
* Fix           - Removed a banner from the settings page that was added incorrectly.
* Fix           - Fixed compatibility issues with PHP 8.0 that would cause some error notices in the logs.

= 2021.06.16    - version 2.5.1 =
* Fix           - Fixed the logging of AJAX errors. Should no longer be logged as [object, Object].

= 2021.06.16    - version 2.5.0 =
* Feature       - Added support to have Klarna Payments working on a combined cart and checkout page.
* Fix           - Fixed an issue with pay for order causing it to not work.
* Fix           - Included wc-checkout and jquery-blockui as dependencies for our JavaScript file. If blockui was missing from the checkout page it could cause a JavaScript error.
* Fix           - We will no longer send a request to Klarna if the cart is empty.

= 2021.05.19    - version 2.4.4 =
* Enhancement   - Remove the need for URL fragments/hashtag URL when completing the checkout process.

= 2021.03.23    - version 2.4.3 =
* Fix           - Fixed an issue causing us to send a create session before totals had been calculated. This did not break anything, but caused a request to Klarna to fail in the background.

= 2021.03.19    - version 2.4.2 =
* Fix           - Fixed an incorrectly named variable causing an error on some pages.

= 2021.03.18    - version 2.4.1 =
* Fix           - Fixed a critical error when the settings for Klarna Payments has not been saved properly.

= 2021.03.16    - version 2.4.0 =
* Enhancement   - Change how and when we do calculations and send data to Klarna. Before we did this on the JS event "updated_checkout". This has been changed to rather do it after WooCommerce does their calculations, using the action "woocommerce_after_calculate_totals".
* Feature       - Added support for the plugin Checkout Addons due to the above change.
* Feature       - Added a filter on the order lines sent to Klarna, "kp_wc_api_order_lines". Thank you Ernesto Ruge (github the-infinity).
* Fix           - Removed unsupported color settings for the Klarna Payments iframe.

= 2021.03.09    - version 2.3.2 =
* Fix           - Fixed an issue with the checkout freezing trying to pay for an order and not using a Klarna payments method.

= 2021.03.04    - version 2.3.1 =
* Fix           - Fixed an issue with the checkout not being unblocked when Klarna rejected a purchase.

= 2021.03.02    - version 2.3.0 =
* Feature       - Added support for Pay for order links. You can now send payment links for orders that are created in the Admin page to customers and they can complete them through Klarna Payments. This can also be used to send previously unsuccessful orders to the customers again to have them retry the same purchase again.

= 2021.01.27    - version 2.2.0 =
* Feature       - Added support for Klarnas authentication callback. After a purchase is authenticated we schedule a check after 2 minutes to possibly complete an order where the customer was not properly returned to the checkout page from the 3DS step.
* Enhancement   - Klarna Addons now have better support for WooCommerce Admins navigation feature. Thank you to Joshua Flowers ( github joshuatf )!
* Enhancement   - Added additional links to support and documentation on the settings page for the payment method.
* Enhancement   - Added translation for the "What is Klarna?" string.

= 2020.11.10    - version 2.1.4 =
* Enhancement   - Added compatibility for Smart Coupons.
* Enhancement   - Improved coupon handling on the checkout.
* Enhancement   - Add a default icon if we are not on the checkout page and have an icon set from Klarna.
* Fix           - Fixed an issue with sending the wrong country code for the UK when testing credentials after saving settings.
* Fix           - Fixed an issue that caused the customer to be redirected to a 404 page on an error in the checkout.

= 2020.09.30    - version 2.1.3 =
* Enhancement   - Added proper user-agent to test-credentials check requests.
* Fix           - Fixed an issue with saving the incorrect value as the Klarna environment used. Caused Live orders to show as test orders in the Klarna Order management meta box.

= 2020.09.07    - version 2.1.2 =
* Enhancement   - Added compatibility with the plugin WooCommerce Gift Cards. https://woocommerce.com/products/gift-cards/
* Fix           - Fixed so you can now hide the Klarna banner from the admin pages.
* Fix           - Klarna banner no longer shows on all admin pages. Only the Dashboard and the Klarna Payments settings page.

= 2020.07.28    - version 2.1.1 =
* Fix           - Fixed support for Finish locale again.

= 2020.07.02    - version 2.1.0 =
* Feature       - Check if credentials are correct on saving them. If they are not an error message will be displayed with more information.
* Feature       - Added new countries to the plugin. We have now added support for BE, ES, IT, FR, NZ.
* Enhancement   - Updated admin page banners with a new design.

= 2020.06.02    - version 2.0.9 =
* Enhancement   - Removed fallback icons for payment methods. Could cause a timeout when we tried to verify a URL endpoint.
* Enhancement   - Updated all API requests to have a default timeout of 10 seconds.
* Enhancement    - Force payment category to be an array in the template. Prevents issues when updating from a 1.x version to 2.x.
* Fix           - Prevent errors on failed requests.
* Fix           - Removed the clearing of a snippet before logging requests. Caused errors for some people.

= 2020.05.15     - version 2.0.8 =
* Fix           - Modified redirect url set in process_payment function to improve checkout flow.

= 2020.04.09  	- version 2.0.7 =
* Fix			- Added security checks to the Klarna Addons page to prevent unauthorized changes to plugins.

= 2020.02.25  	- version 2.0.6 =
* Fix           - Fixed an issue with nonce calculation when creating an account on the checkout page after an order is placed.
* Fix			- Fixed an issue regarding how we handle a WP_Error, could cause a critical error for some users.
* Feature		- Added a setting to add Klarna information to the order confirmation email sent to a customer.
* Enhancement   - Changed the what is Klarna URL to klarna.com
* Enhancement   - Added the WooCommerce version to the user-agent for the api requests.
* Enhancement   - Changed the text in the order note on a failed auth call to say Authorization instead of Payment.

= 2020.01.22  	- version 2.0.5 =
* Fix           - Fixed so we are now sending iFrame options on update calls.
* Feature		- Added support for Australia.

= 2019.11.27  	- version 2.0.4 =
* Fix           - Better logic for handling null responses on update session API calls.
* Fix           - Switched the default for customer type to be Person instead of Business.

= 2019.11.20  	- version 2.0.3 =
* Fix			- Fixed a rare issue with client token being invalid if changing country from a non valid Klarna Payments country to a valid one and Klarna Payments was not the default payment method.
* Fix           - Fixed an issue with sessions not being cleared
* Fix           - Added round to order line shipping tax amount.
* Enhancement   - Removed an old filter that forced phone numbers to go through. No longer needed due to new architecture.

= 2019.11.07  	- version 2.0.2 =
* Fix			- Fixed an issue where Client tokens where not set correctly if KP was not set as the default gateway.

= 2019.11.04  	- version 2.0.1 =
* Fix           - Properly set testmode.

= 2019.11.04  	- version 2.0.0 =
* Enhancement   - Complete rewrite of the plugin structure.
* Enhancement   - Less requests being sent to Klarna for each purchase.
* Enhancement   - Added Canada as a supported country with CAD as the currency.

= 2019.10.22  	- version 1.9.2 =
* Enhancement   - Added separate error message to order if customer leaves the iframe by them selves.

= 2019.09.25  	- version 1.9.1 =
* Fix           - Added check to only add shipping to order lines if shipping is needed for the order.

= 2019.08.13  	- version 1.9.0 =
* Feature       - Added support for WooCommerce Store Credit plugin.
* Tweak         - Added console logging for Authorize ajax call.
* Tweak         - Changed shipping reference logic for order data sent to Klarna. To be better compatible with future versions of Klarna Order Management plugin.
* Fix           - Limit reference field sent to Klarna to 64 characters.

= 2019.08.13  	- version 1.8.4 =
* Fix           - Send address data to Klarna from checkout form on load call for US stores. Plugin rewrite caused payment method iframe not to be displayed for US stores.

= 2019.08.10  	- version 1.8.3 =
* Enhancement	- We now use order data for authorization calls. This prevents issues with difference in formating of adress details between create order and authorization.
* Enhancement	- Changed the text added to the order note to "Payment rejected by Klarna" on a failed authorization calls.
* Fix			- Fixed issue with Sofort, removed a flag that was not needed to be sent with the authorization call.
* Fix			- Fixed an issue where billing_company field could softblock the checkout.
* Fix			- Get currency from the order instead of the WooCommerce default.

= 2019.07.31  	- version 1.8.2 =
* Fix			- Added handling for failed authorization calls.

= 2019.07.30  	- version 1.8.1 =
* Enhancement	- Improved JavaScript selectors for some elements. Should increase compatibility with custom themes.
* Enhancement	- Added a failsafe for orders not properly being placed with Klarna.
* Fix			- Fixed issue when it comes to separate sales tax for American merchants.

= 2019.07.23  	- version 1.8.0 =
* Feature		- Full rewrite of the order flow. Should now be more compatible with other plugin and themes.
* Feature		- Improved debug logging.
* Feature		- Added support for a lot more locales.
* Tweak         - Updated title description for Klarna Payments settings.
* Misc			- Cleaned up JS code. Removed unused functionality.

= 2019.06.11  	- version 1.7.0 =
* Feature       - Added new Klarna Add-ons page.
* Feature       - Added Klarna On-site Messaging & Klarna order management as available add-ons.

= 2019.06.03  	- version 1.6.5 =
* Tweak			- Improved logging for debugging purpose.
* Tweak			- Added support for Swedish locale for Finish stores.
* Tweak         - No longer tries to send company name on a B2C purchase.

= 2019.02.06  	- version 1.6.4 =
* Tweak			- Removed validation of required fields in the Payment method area. Caused an issue with Authorize.net payment gateway.
* Tweak         - Removed the disable on the Place order button since it is no longer needed to catch invalid fields.
* Tweak         - Changed JS library endpoint.
* Tweak         - Added extended description to the payment method title to clarify what it does.

= 2018.11.27  	- version 1.6.3 =
* Feature		- Added setting to hide "What is Klarna?" link.
* Tweak			- Added filter wc_kp_remove_postcode_spaces to enable removing whitespace from postcode posted to Klarna.
* Tweak			- Removed update order on visibility change.
* Tweak			- Default customer type to b2c if setting is not saved in db.
* Tweak			- Plugin WordPress 5.0 compatible.
* Fix			- Added support for additional required fields (other than Woo standard) on checkout. Prevents Klarna iframe from showing before all fields are entered.
* Fix			- Narrowed search for checkout field changes. Prevents some themes from entering infinite loop that loads the Klarna iframe.
* Fix			- Made payment method title editable again.
* Fix			- Add round to fees sent to Klarna.

= 2018.10.19  	- version 1.6.2 =
* Enhancement 	- Changed so all payment methods have the same ID in frontend as in the factory gateway. Adds support for payment gateway based fees and similar plugins.
* Fix 			- Fixed no tax being applied to negative fee.

= 2018.09.25  	- version 1.6.1 =
* Fix		    - Fixed 409 error caused by missing Organization name field.
* Fix		    - Better support for Switzerland.

= 2018.09.20  	- version 1.6.0 =
* Feature		- Added support for B2B purchases.
* Feature		- Added support Switzerland.

= 2018.08.30  	- version 1.5.4 =
* Tweak			- Added Payment method name settings field.
* Tweak			- Added filter wc_klarna_payments_default_checkout_fields. Makes it possible to select which checkout fields should be used when sending customer data via javascript to Klarna.
* Tweak			- Logging improvments.

= 2018.08.17  	- version 1.5.3 =
* Tweak			- Added filter kp_wc_api_request_args to be able to override order data sent to Klarna.
* Tweak			- Added filter wc_klarna_payments_available_payment_categories to be able to override wich payment methods that should be available.
* Tweak			- Logging improvements in klarna_payments_session_ajax_update function if request fails.
* Tweak			- Added button for hiding Klarna banner in WP admin. Stays hidden for 6 days and then reappears again (if plugin still is in test mode).
* Fix			- KP payment method not available on Order pay page (to avoid compatibility issues with Realex payment plugin).

= 2018.07.23  	- version 1.5.2 =
* Tweak			- Add max width to payment method icons.
* Enhancement	- Added Klarna LEAP functionality (URL's for new customer signup & onboarding).
* Fix			- Added fallback image for 404 on payment gateway icon URL.

= 2018.06.21  	- version 1.5.1 =
* Tweak			- Payment gateway icons now fetched from Klarnas CDN.

= 2018.06.08  	- version 1.5.0 =
* Feature		- Switches to Klarnas new /payments endpoint. Displays each Klarna payment method as its own payment option in checkout.
* Feature		- Added support for wp_add_privacy_policy_content (for GDPR compliance). More info: https://core.trac.wordpress.org/attachment/ticket/43473/PRIVACY-POLICY-CONTENT-HOOK.md.
* Tweak			- Switches to $product->get_name() for Klara order line name.
* Tweak			- Adds Klarna dashboard banners and settings page sidebar.
* Tweak			- Added PHP version and Krokedil to user agent.
* Tweak			- Only log messages if enabled in settings.
* Tweak			- Added logging of error response in Klarna create & update session.
* Tweak			- Added function to hide iframes when not needed.
* Tweak			- Added action klarna_payments_template to template. Action used in plugin to maybe create or update session.
* Fix			- Changes the check in set_klarna_country(). No longer uses is_checkout(). Just check for customer country if WC_Customer exist.

= 2018.01.29  	- version 1.4.2 =
* Fix           - Cleans up translation strings.
* Enhancement   - process_payment method refactoring.

= 2018.01.25  	- version 1.4.1 =
* Fix           - Fixes WC 3.3 notices.
* Tweak         - Stores Klarna order transaction ID as soon as possible.
* Tweak         - Adds "can't edit order" admin note.

= 1.0 =
* Initial release.

== Upgrade Notice ==

= 3.5.4 =
This version fixes a critical error due to undefined method call. Upgrade immediately
