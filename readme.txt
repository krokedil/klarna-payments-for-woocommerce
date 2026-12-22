=== Klarna for WooCommerce ===
Contributors: klarna, krokedil, automattic
Tags: woocommerce, klarna, ecommerce, e-commerce
Donate link: https://klarna.com
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.0
WC requires at least: 5.6.0
WC tested up to: 11.3.2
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

[See changelog for all versions](https://plugins.svn.wordpress.org/klarna-payments-for-woocommerce/trunk/changelog.txt).

== Upgrade Notice ==

= 3.5.4 =
This version fixes a critical error due to undefined method call. Upgrade immediately
