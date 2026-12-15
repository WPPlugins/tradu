<?php
/**
 * Settings storage with defaults. Everything is free: there are no locked options.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Settings {

	const OPTION = 'tradupress_settings';

	/** @var array */
	private $data;

	public static function defaults() {
		return array(
			'default_lang'         => self::guess_default_lang(),
			'languages'            => array(),
			'use_language_packs'   => true,

			'engine'               => 'none',
			// Tradu Cloud: the site token from cloud.tradupress.com (connect flow in Settings → Automatic translation).
			'cloud_token'          => '',
			'cloud_site_id'        => '',
			'llm_instructions'     => '',

			'auto_translate'       => false,
			'auto_langs'           => array(),
			'monthly_char_limit'   => 200000,
			'daily_char_limit'     => 0,
			'discovery_per_hour'   => 3000,
			'fuzzy_threshold'      => 75,
			'refresh_fuzzy'        => true,

			'excluded_paths'       => '',
			'excluded_selectors'   => ".notranslate\n#wpadminbar\n.tdp-switcher",
			'page_cache'           => true,
			'slug_translation'     => true,

			'hreflang'             => true,
			'x_default'            => true,
			'sitemap_alternates'   => true,
			'html_lang'            => true,

			'switcher_floating'    => true,
			'switcher_position'    => 'bottom-right',
			'switcher_menu'        => '',
			'switcher_style'       => 'dropdown',
			'switcher_names'       => 'native',
			'switcher_flags'       => false,
			'detect_banner'        => false,

			'translate_customer_emails' => true,
			'dynamic_translation'  => true,
			'dynamic_learn'        => false,
			'require_review'       => false,
			'review_langs'         => array(),
			'url_bases'            => '',
			'hreflang_method'      => 'head',
			'index_min_coverage'   => 80,
			'mt_notice'            => false,
			'delete_on_uninstall'  => true,
		);
	}

	private static function guess_default_lang() {
		$locale = function_exists( 'get_locale' ) ? get_locale() : 'en_US';
		$code   = TraduPress_Languages::code_from_locale( $locale );
		return $code ? $code : 'en';
	}

	public function __construct() {
		$this->reload();
	}

	public function reload() {
		$saved      = get_option( self::OPTION, array() );
		$this->data = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public function get( $key, $fallback = null ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $fallback;
	}

	public function all() {
		return $this->data;
	}

	public function update( array $values ) {
		$this->data = array_merge( $this->data, $values );
		update_option( self::OPTION, $this->data, true );
	}

	/** Default language code. */
	public function default_lang() {
		return (string) $this->data['default_lang'];
	}

	/** Extra (translated) language codes, validated. */
	public function extra_langs() {
		$out = array();
		foreach ( (array) $this->data['languages'] as $code ) {
			if ( TraduPress_Languages::get( $code ) && $code !== $this->default_lang() ) {
				$out[] = $code;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** All languages, default first. */
	public function all_langs() {
		return array_merge( array( $this->default_lang() ), $this->extra_langs() );
	}

	public function is_auto_lang( $lang ) {
		if ( ! $this->data['auto_translate'] || 'none' === $this->data['engine'] ) {
			return false;
		}
		$auto = (array) $this->data['auto_langs'];
		return empty( $auto ) || in_array( $lang, $auto, true );
	}

	/** Lines of a textarea setting. */
	public function lines( $key ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $this->get( $key, '' ) );
		return array_values( array_filter( array_map( 'trim', $lines ), 'strlen' ) );
	}
}
