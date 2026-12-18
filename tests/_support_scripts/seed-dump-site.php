<?php
/**
 * Seeds the freshly installed tests/_wordpress site that build-dump.sh exports:
 * plugins, theme, store options, the checkout page, one product and placeholder
 * Klarna Payments settings. Boots WordPress itself, so WP-CLI is not needed.
 *
 * The Klarna test credentials are placeholders, which
 * tests/_mu-plugins/02-klarna-test-credentials.php replaces at request time. The admin
 * password is whatever tests/_mu-plugins/05-klarna-test-admin-password.php sets from
 * WORDPRESS_ADMIN_PASSWORD, since it runs on every WordPress boot, the export's too.
 * Both are fine in the dump, which is gitignored and never uploaded.
 */

$root = dirname(__DIR__, 2);

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';

// No cron request to a running built-in server: it would race the export.
define('DISABLE_WP_CRON', true);

require $root . '/tests/_wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$admin = get_user_by('login', 'admin');

// Dismissed the way an admin would: WooCommerce's "Cha-ching! Order number one" modal
// covers the first order screen of every test.
update_user_meta($admin->ID, '_wc_egg_opted_out', '1');
update_site_option('can_compress_scripts', 0);
update_option('blogname', 'Klarna Payments Test');

update_option('permalink_structure', '/%postname%/');

foreach (['woocommerce/woocommerce.php', 'klarna-payments-for-woocommerce/klarna-payments-for-woocommerce.php'] as $file) {
    $result = activate_plugin($file);
    if (is_wp_error($result)) {
        fwrite(STDERR, "Could not activate {$file}: " . $result->get_error_message() . "\n");
        exit(1);
    }
}

switch_theme('storefront');

foreach ([
    'woocommerce_default_country'         => 'SE',
    'woocommerce_currency'                => 'SEK',
    'woocommerce_store_address'           => 'Test Street 1',
    'woocommerce_store_city'              => 'Stockholm',
    'woocommerce_store_postcode'          => '11122',
    'woocommerce_calc_taxes'              => 'yes',
    'woocommerce_admin_install_timestamp' => time(),
    // Fresh installs launch in "coming soon" mode, which hides the shop from a logged-out browser.
    'woocommerce_coming_soon'             => 'no',
    // The E2E suite reads orders from wp_posts and opens them on post.php, so orders stay
    // in posts storage, which a fresh install no longer defaults to.
    'woocommerce_custom_orders_table_enabled' => 'no',
    // The checkout fields as the block checkout leaves them, which WooCommerce only
    // writes when it first reads the checkout page as a block. The shortcode put in below
    // would otherwise fall back to a required phone and a visible company field.
    'woocommerce_checkout_phone_field'        => 'optional',
    'woocommerce_checkout_company_field'      => 'hidden',
    'woocommerce_checkout_address_2_field'    => 'optional',
] as $option => $value) {
    update_option($option, $value);
}
delete_transient('_wc_activation_redirect');

// The shortcode checkout, which the E2E suite drives, rather than the checkout block.
$checkout_id = wc_get_page_id('checkout');
if ($checkout_id <= 0) {
    fwrite(STDERR, "Checkout page not found.\n");
    exit(1);
}
wp_update_post(['ID' => $checkout_id, 'post_content' => '[woocommerce_checkout]', 'post_status' => 'publish']);

$product = new WC_Product_Simple();
$product->set_name('Test Product');
$product->set_slug('test-product');
$product->set_regular_price('100');
$product->set_status('publish');
$product->save();

update_option(
    'woocommerce_klarna_payments_settings',
    [
        'enabled'               => 'yes',
        'testmode'              => 'yes',
        'logging'               => 'yes',
        'customer_type'         => 'b2c',
        'test_merchant_id_se'   => 'placeholder',
        'test_shared_secret_se' => 'placeholder',
    ]
);

flush_rewrite_rules(true);

echo "Seeded the dump site.\n";
