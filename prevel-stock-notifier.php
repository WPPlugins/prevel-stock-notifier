<?php
/**
 * Plugin Name:          Prevel Stock Notifier for WooCommerce
 * Plugin URI:           https://getprevel.com/plugins/prevel-stock-notifier/
 * Description:          Back-in-stock email alerts for out-of-stock products and variations. Stock-aware waves, double opt-in and queued sending that never slows the store down.
 * Version:              2.1.2
 * Requires at least:    6.7
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.4
 * Author:               Prevel
 * Author URI:           https://getprevel.com/
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          prevel-stock-notifier
 * Domain Path:          /languages
 *
 * Design decisions (read before changing):
 *
 * 1. Sending never happens in the request that changes the stock. A stock change only queues
 *    work (Action Scheduler). Stock updates often arrive from an ERP or marketplace integration;
 *    sending inside that request makes it time out and the integration retries it, which would
 *    send every notification twice.
 * 2. Notifications can use their own SMTP account, so they never use up the mail quota that
 *    order emails depend on. The site-wide mail configuration is not touched.
 * 3. Stock is checked again at sending time, not at queueing time. If the product sells out in
 *    the middle of a wave, the rest stay waiting and do not need to subscribe again.
 * 4. Waves are used only when stock is short: with enough stock everyone is notified at once;
 *    with less stock than people waiting, stock x multiplier people are notified first.
 * 5. Two attribution paths: the tracked link in the notification, and matching the order's
 *    email or phone. A customer who buys two days later without clicking is still counted.
 * 6. Theme integrations are optional. The bell on Flatsome swatches is an extra; every other
 *    theme gets the standard button.
 * 7. Channels are pluggable (PREVELSTOCK_Queue::kanallar()). Email is built in; an extension adds
 *    another channel through the prevelstock_channels filter and the queue treats it the same way.
 *
 * @package PREVELSTOCK
 */

defined( 'ABSPATH' ) || exit;

define( 'PREVELSTOCK_VERSION', '2.1.2' );
define( 'PREVELSTOCK_FILE', __FILE__ );
define( 'PREVELSTOCK_DIR', plugin_dir_path( __FILE__ ) );
define( 'PREVELSTOCK_URL', plugin_dir_url( __FILE__ ) );
define( 'PREVELSTOCK_MIN_PHP', '7.4' );
define( 'PREVELSTOCK_MIN_WP', '6.7' );
define( 'PREVELSTOCK_MIN_WC', '8.0' );

require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-requirements.php';
require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-database.php';
require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-phone.php';
require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-settings.php';

/*
 * WooCommerce feature compatibility. Order data is read only through the CRUD API (HPOS safe);
 * nothing is added to the cart or checkout, so the block checkout is unaffected.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PREVELSTOCK_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PREVELSTOCK_FILE, true );
		}
	}
);

// Bundled translations (languages/), loaded on init. Language packs from translate.wordpress.org take priority when installed.
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'prevel-stock-notifier', false, dirname( plugin_basename( PREVELSTOCK_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Bundled translations.
	},
	1
);

// Activation: create the tables (does not depend on WooCommerce being loaded).
register_activation_hook( __FILE__, array( 'PREVELSTOCK_Database', 'kur' ) );

/*
 * Deactivation stops scheduled work only. Alerts are never deleted here: a plugin switched off by
 * mistake must not lose its subscribers. Data is removed on uninstall, and only when asked for.
 *
 * Alerts that were queued go back to waiting; their sending jobs are cancelled, and without this
 * they would stay "queued" for ever. (Before 0.17.0 this hook named jobs that do not exist, so
 * nothing was cancelled and the jobs failed with "no callback" while the plugin was off.)
 */
register_deactivation_hook(
	__FILE__,
	static function () {
		global $wpdb;

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'prevel-stock-notifier' );
		}

		$onceki = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}prevelstock_subscribers SET durum = %s WHERE durum = %s", 'bekliyor', 'kuyrukta' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $onceki );
	}
);

add_action(
	'plugins_loaded',
	static function () {
		$eksik = PREVELSTOCK_Requirements::check();

		if ( ! empty( $eksik ) ) {
			PREVELSTOCK_Requirements::show_notice( $eksik );
			return;
		}

		PREVELSTOCK_Database::sema_kontrol();

		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-subscription.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-link.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-email.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-queue.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-frontend.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-account.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-orders.php';
		require_once PREVELSTOCK_DIR . 'includes/class-prevelstock-privacy.php';

		PREVELSTOCK_Email::baslat();
		PREVELSTOCK_Queue::baslat();
		PREVELSTOCK_Orders::baslat();
		PREVELSTOCK_Privacy::baslat();
		PREVELSTOCK_Account::baslat();

		add_action( 'admin_init', array( 'PREVELSTOCK_Settings', 'polylang_kaydet' ) );

		if ( ! is_admin() ) {
			PREVELSTOCK_Frontend::baslat();
		} else {
			require_once PREVELSTOCK_DIR . 'includes/admin/class-prevelstock-list-table.php';
			require_once PREVELSTOCK_DIR . 'includes/admin/class-prevelstock-report-table.php';
			require_once PREVELSTOCK_DIR . 'includes/admin/class-prevelstock-admin.php';

			PREVELSTOCK_Admin::baslat();
		}

		// AJAX requests report is_admin() = true but come from the storefront.
		if ( wp_doing_ajax() ) {
			PREVELSTOCK_Frontend::baslat();
		}

		/**
		 * The plugin is loaded (extensions hook in here).
		 */
		do_action( 'prevelstock_loaded' );
	},
	20
);
