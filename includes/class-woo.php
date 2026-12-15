<?php
/**
 * WooCommerce integration.
 *
 * What we do NOT do (and why Woo stays intact): we never wrap gettext strings in markup,
 * never touch JSON / REST / AJAX payloads (except the HTML cart fragments, which are HTML),
 * never translate input values, names or payment-gateway fields.
 *
 * What we do: remember the customer's language on the order, keep the language through
 * checkout redirects, translate mini-cart fragments and customer e-mails.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Woo {

	public static function hooks() {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order_lang' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'save_order_lang' ), 10, 1 );
		foreach ( array( 'woocommerce_get_checkout_order_received_url', 'woocommerce_get_return_url', 'woocommerce_get_cart_url', 'woocommerce_get_checkout_url', 'woocommerce_get_myaccount_page_permalink' ) as $f ) {
			add_filter( $f, array( __CLASS__, 'localize' ), 99 );
		}
		add_filter( 'woocommerce_add_to_cart_fragments', array( __CLASS__, 'fragments' ), 999 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'variation' ), 999 );
		add_action( 'wp_login', array( __CLASS__, 'remember_user_lang' ), 10, 2 );
		add_filter( 'woocommerce_admin_order_preview_get_order_details', array( __CLASS__, 'noop' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'admin_order_lang' ) );
	}

	public static function noop( $v ) {
		return $v;
	}

	public static function save_order_lang( $order ) {
		$lang = tradupress()->router->current();
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( '_tradupress_lang', $lang );
		}
		if ( get_current_user_id() ) {
			// A user option of this site: on a network, each site remembers its own language for a customer.
			update_user_option( get_current_user_id(), 'tradupress_lang', $lang );
		}
	}

	public static function remember_user_lang( $login, $user ) {
		update_user_option( $user->ID, 'tradupress_lang', tradupress()->router->current() );
	}

	public static function localize( $url ) {
		$r = tradupress()->router;
		if ( $r->is_default() || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $url;
		}
		return $r->localize_url( $url, $r->current() );
	}

	/** Mini-cart & other fragments are HTML: translate them (lookup only, no discovery). */
	public static function fragments( $fragments ) {
		$r = tradupress()->router;
		if ( $r->is_default() || ! is_array( $fragments ) ) {
			return $fragments;
		}
		foreach ( $fragments as $sel => $html ) {
			if ( is_string( $html ) && false !== strpos( $html, '<' ) ) {
				$fragments[ $sel ] = TraduPress_Email::translate_html( $html, $r->current(), false );
			}
		}
		return $fragments;
	}

	/**
	 * Variation data (JSON in data-product_variations and the get_variation AJAX answer):
	 * translate its HTML/text fields; attribute values are slugs and stay untouched.
	 */
	public static function variation( $data ) {
		$r = tradupress()->router;
		if ( $r->is_default() || ! is_array( $data ) ) {
			return $data;
		}
		foreach ( array( 'variation_description', 'availability_html', 'price_html' ) as $k ) {
			if ( ! empty( $data[ $k ] ) && is_string( $data[ $k ] ) ) {
				$data[ $k ] = TraduPress_Email::translate_html( $data[ $k ], $r->current(), true );
			}
		}
		if ( ! empty( $data['image']['alt'] ) ) {
			$data['image']['alt'] = TraduPress_Email::translate_text( $data['image']['alt'], $r->current(), false );
		}
		return $data;
	}

	public static function admin_order_lang( $order ) {
		$lang = $order->get_meta( '_tradupress_lang' );
		if ( $lang ) {
			echo '<p class="form-field form-field-wide"><strong>' . esc_html__( 'Customer language:', 'tradu' ) . '</strong> ' . esc_html( TraduPress_Languages::name( $lang ) ) . '</p>';
		}
	}
}
