<?php
/**
 * Compatibility: never touch page-builder editors, previews of builders, customizer,
 * or non-HTML responses. This is what keeps Elementor / Divi / Bricks / Breakdance /
 * Oxygen / Beaver / WPBakery editors working.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Compat {

	/** Query vars that mean "a page builder editor (or its iframe) is loading". */
	const BUILDER_PARAMS = array(
		'elementor-preview', 'elementor_library', 'et_fb', 'et_pb_preview', 'bricks', 'breakdance', 'breakdance_iframe',
		'fl_builder', 'ct_builder', 'oxygen_iframe', 'vc_editable', 'vcv-action', 'vcv-editable', 'tve', 'brizy-edit',
		'brizy-edit-iframe', 'customize_changeset_uuid', 'wp_customize', 'zion_builder_active', 'cs-render', 'tatsu',
		'fusion_load_nonce', 'builder', 'uxb_iframe', 'siteorigin_panels_live_editor', 'pagelayer-live', 'pagelayer-iframe',
		'spectra-preview', 'kubio-preview', 'op3editor', 'livecanvas', 'lc_action_launch_editing', 'gutenberg_editor',
	);

	public static function is_builder_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only tells that a page builder is loading the page; nothing is changed.
		foreach ( self::BUILDER_PARAMS as $p ) {
			if ( isset( $_GET[ $p ] ) ) {
				return true;
			}
		}
		if ( isset( $_GET['action'] ) && in_array( sanitize_key( wp_unslash( $_GET['action'] ) ), array( 'elementor', 'edit' ), true ) ) {
			return true;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return true;
		}
		return (bool) apply_filters( 'tradupress_is_builder_request', false );
	}

	public static function is_bot() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
		if ( '' === $ua ) {
			return true;
		}
		return (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|headless|python|curl|wget|httpclient|java\/|go-http|okhttp|axios|node-fetch|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|scan|semrush|ahrefs|mj12|dataforseo|bytespider|gptbot|claude|perplexity|ccbot|amazonbot|applebot|petalbot|yandex|baidu/', $ua );
	}

	/** Known multilingual plugins that would conflict. */
	public static function conflicting_plugins() {
		$found = array();
		$map   = array(
			'TRP_Translate_Press'  => 'TranslatePress',
			'SitePress'            => 'WPML',
			'Polylang'             => 'Polylang',
			'WeglotWP\\Bootstrap_Weglot' => 'Weglot',
			'GTranslate'           => 'GTranslate',
		);
		foreach ( $map as $class => $name ) {
			if ( class_exists( $class ) ) {
				$found[] = $name;
			}
		}
		if ( defined( 'POLYLANG_VERSION' ) ) {
			$found[] = 'Polylang';
		}
		if ( defined( 'WEGLOT_VERSION' ) ) {
			$found[] = 'Weglot';
		}
		return array_values( array_unique( $found ) );
	}

	/** Plugins we have specific handling for (shown on the Health screen). */
	public static function detected_integrations() {
		$out = array();
		$map = array(
			'WooCommerce'  => class_exists( 'WooCommerce' ),
			'Elementor'    => defined( 'ELEMENTOR_VERSION' ),
			'Divi'         => function_exists( 'et_setup_theme' ) || defined( 'ET_BUILDER_VERSION' ),
			'Bricks'       => defined( 'BRICKS_VERSION' ),
			'Breakdance'   => defined( '__BREAKDANCE_VERSION' ) || defined( 'BREAKDANCE_VERSION' ),
			'Oxygen'       => defined( 'CT_VERSION' ),
			'Beaver Builder' => class_exists( 'FLBuilder' ),
			'WPBakery'     => defined( 'WPB_VC_VERSION' ),
			'Yoast SEO'    => defined( 'WPSEO_VERSION' ),
			'Rank Math'    => defined( 'RANK_MATH_VERSION' ),
			'WP Rocket'    => defined( 'WP_ROCKET_VERSION' ),
			'LiteSpeed Cache' => defined( 'LSCWP_V' ),
			'W3 Total Cache'  => defined( 'W3TC' ),
			'WP Super Cache'  => function_exists( 'wp_cache_phase2' ),
		);
		foreach ( $map as $name => $on ) {
			if ( $on ) {
				$out[] = $name;
			}
		}
		return $out;
	}
}
