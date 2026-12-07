<?php
/**
 * Plugin Name: Airsoft Defence for WooCommerce
 * Description: Capture an Airsoft Defence member reference and verify submitted orders for retailer review.
 * Version: 0.5.8
 * Requires at least: 6.4
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 7.9
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: airsoft-defence-for-woocommerce
 */

declare(strict_types=1);

namespace AirsoftDefence\WooCommerce;

defined('ABSPATH') || exit;

const VERSION = '0.5.8';
const PLUGIN_FILE = __FILE__;

require __DIR__ . '/src/UpdateNotice.php';

register_deactivation_hook(PLUGIN_FILE, static function (): void {
    wp_clear_scheduled_hook(UpdateNotice::CHECK_HOOK);
});

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', PLUGIN_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', PLUGIN_FILE, true);
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce') || version_compare(WC_VERSION, '7.9', '<')
        || !extension_loaded('openssl')) {
        add_action('admin_notices', static function (): void {
            if (get_current_screen()?->id !== 'plugins' || !current_user_can('activate_plugins')) {
                return;
            }
            echo '<div class="notice notice-error"><p>';
            echo esc_html__('Airsoft Defence requires WooCommerce 7.9 or later, and PHP OpenSSL.', 'airsoft-defence-for-woocommerce');
            echo '</p></div>';
        });
        return;
    }

    require __DIR__ . '/lib/connector/src/Exception/ApiException.php';
    require __DIR__ . '/lib/connector/src/Exception/TransportException.php';
    require __DIR__ . '/lib/connector/src/Client.php';
    require __DIR__ . '/src/Connection.php';
    require __DIR__ . '/src/Orders.php';
    require __DIR__ . '/src/Admin.php';

    $connection = new Connection();
    $orders = new Orders($connection);
    $orders->register();
    (new Admin($connection, $orders))->register();
    (new UpdateNotice())->register();
}, 20);
