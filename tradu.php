<?php
/**
 * Plugin Name:       Tradu – Visual Website Translator
 * Plugin URI:        https://tradupress.com/
 * Description:       Translate your whole site from the front end. Translations survive edits, keep their links and get SEO-friendly URLs.
 * Version:           0.1.4
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Tradu
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tradu
 */

defined( 'ABSPATH' ) || exit;

define( 'TRADUPRESS_VERSION', '0.1.4' );
define( 'TRADUPRESS_DB_VERSION', 2 );
define( 'TRADUPRESS_FILE', __FILE__ );
define( 'TRADUPRESS_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRADUPRESS_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'TraduPress_' ) ) {
			return;
		}
		$slug = strtolower( str_replace( '_', '-', substr( $class, strlen( 'TraduPress_' ) ) ) );
		foreach ( array( 'includes/', 'includes/engines/', 'includes/admin/' ) as $dir ) {
			$file = TRADUPRESS_DIR . $dir . 'class-' . $slug . '.php';
			if ( is_readable( $file ) ) {
				require $file;
				return;
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'TraduPress_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TraduPress_Installer', 'deactivate' ) );

// WooCommerce: orders are read and written only through the order CRUD API (HPOS-safe),
// and the block cart/checkout is never modified.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Main accessor.
 *
 * @return TraduPress_Plugin
 */
function tradupress() {
	return TraduPress_Plugin::instance();
}

// The router must run as early as possible: before WordPress parses the request.
tradupress()->boot();

/**
 * Template tag: print the language switcher.
 *
 * @param array $args Same as the [tradupress_switcher] shortcode attributes.
 */
function tradupress_switcher( $args = array() ) {
	echo wp_kses( TraduPress_Switcher::render( $args ), TraduPress_Switcher::allowed_html() );
}

/**
 * Current language code.
 *
 * @return string
 */
function tradupress_current_language() {
	return tradupress()->router->current();
}

/**
 * Get the URL of $url in language $lang.
 *
 * @param string $url  Any internal URL (default-language form).
 * @param string $lang Language code.
 * @return string
 */
function tradupress_url( $url, $lang ) {
	return tradupress()->router->localize_url( $url, $lang );
}
