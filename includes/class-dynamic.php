<?php
/**
 * Dynamic content: text that appears after the page loads (AJAX filters, live search,
 * popups, form messages, quick views, infinite scroll).
 *
 * A small script watches the DOM on translated pages and asks a lookup endpoint for the
 * translations of the new text. Two routes, with different rules:
 *
 *  - /lookup is public and only reads. It returns translations that already exist, of text
 *    that is on a page anybody may view, and nothing else: it stores nothing, queues nothing,
 *    never calls a translation service and does not look at who is asking. At most 100
 *    strings of 2,000 characters per request. The review gate applies (machine output is
 *    hidden when review is required).
 *  - /learn saves text that is new to the site, so that it can be translated. It is only for
 *    logged-in translators of the language, and only while the site's administrator has
 *    switched on "Learn dynamic text" (off by default). The page the text was seen on is
 *    checked on the server, and text that already exists is never linked to another page.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Dynamic {

	const MAX_ITEMS = 100;

	/** Parts of a page whose text is never translated or saved by the script. */
	const SKIP = array( '.notranslate', '[translate="no"]', '[data-no-translation]', '#wpadminbar', '.tdp-switcher', 'script', 'style', 'code', 'pre', 'textarea', '[contenteditable]', '[role="textbox"]' );

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'route' ) );
	}

	public static function assets() {
		$p = tradupress();
		if ( ! $p->settings->get( 'dynamic_translation' ) || $p->router->is_default() || TraduPress_Compat::is_builder_request() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only tells that the page is shown inside the visual editor.
		if ( isset( $_GET['tradupress_editor'] ) ) {
			return;
		}
		wp_enqueue_script( 'tradupress-dynamic', TRADUPRESS_URL . 'assets/dynamic.js', array(), TRADUPRESS_VERSION, true );
		$lang  = $p->router->current();
		$learn = $p->settings->get( 'dynamic_learn' ) && TraduPress_Roles::can_translate( $lang );
		wp_localize_script(
			'tradupress-dynamic',
			'tradupressDynamic',
			array(
				'endpoint' => esc_url_raw( rest_url( TraduPress_Rest::NS . '/lookup' ) ),
				'lang'     => $lang,
				// Only for a translator, and only while "Learn dynamic text" is on: where new
				// text is sent, the login proof for that request, and the page it was seen on.
				'learn'    => $learn ? esc_url_raw( rest_url( TraduPress_Rest::NS . '/learn' ) ) : '',
				'nonce'    => $learn ? wp_create_nonce( 'wp_rest' ) : '',
				'page'     => $learn ? $p->router->original_url() : '',
				'post'     => $learn && is_singular() ? (int) get_queried_object_id() : 0,
				'skip'     => array_values( array_unique( array_merge( self::SKIP, $p->settings->lines( 'excluded_selectors' ) ) ) ),
			)
		);
	}

	public static function route() {
		$lang  = array(
			'required'          => true,
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_key',
		);
		$texts = array(
			'required' => true,
			'type'     => 'array',
			'maxItems' => self::MAX_ITEMS,
			'items'    => array( 'type' => 'string' ),
		);
		register_rest_route(
			TraduPress_Rest::NS,
			'/lookup',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'lookup' ),
				// Intentionally public, and read-only: it returns translations that are already
				// shown on the site's public pages, and writes nothing (see lookup()).
				'permission_callback' => '__return_true',
				'args'                => array(
					'lang'  => $lang,
					'texts' => $texts,
				),
			)
		);
		register_rest_route(
			TraduPress_Rest::NS,
			'/learn',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'learn' ),
				// Logged-in translators of the language only.
				'permission_callback' => array( 'TraduPress_Rest', 'can_lang' ),
				'args'                => array(
					'lang'  => $lang,
					'page'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'esc_url_raw',
					),
					'post'  => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'texts' => $texts,
				),
			)
		);
	}

	/**
	 * The page a translator's dynamic text was seen on, checked on the server: it must be a
	 * URL of this site, and the post it resolves to must be the post that was sent (so a
	 * post's URL cannot be passed off as a non-singular page with post = 0, or the other way
	 * round). Returns '' when the page cannot be trusted.
	 *
	 * @param string $url     Page URL sent by the script.
	 * @param int    $post_id Post ID sent by the script, 0 for non-singular pages.
	 * @return string
	 */
	private static function page_url( $url, $post_id ) {
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( ! $url ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host || strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return '';
		}
		$resolved = (int) url_to_postid( $url );
		// The blog page (Settings > Reading) and the WooCommerce shop page are archives: they
		// render with post = 0.
		$archives = array( (int) get_option( 'page_for_posts' ), function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0 );
		if ( $resolved && in_array( $resolved, $archives, true ) ) {
			$resolved = 0;
		}
		return $resolved === (int) $post_id ? $url : '';
	}

	/**
	 * The texts of a request, cleaned: hash => text. Text that is too long, has no letters, or
	 * looks like an e-mail address or a phone number is dropped (dynamic text often repeats
	 * what a visitor typed: validation messages, search terms).
	 *
	 * @param WP_REST_Request $r Request.
	 * @return array
	 */
	private static function texts( WP_REST_Request $r ) {
		$src = array();
		foreach ( array_slice( (array) $r->get_param( 'texts' ), 0, self::MAX_ITEMS ) as $t ) {
			if ( ! is_string( $t ) || strlen( $t ) > 2000 ) {
				continue;
			}
			$n = TraduPress_Html::normalize_ws( $t );
			if ( TraduPress_Html::has_letters( $n ) && ! TraduPress_Translator::looks_personal( $n ) ) {
				$src[ TraduPress_Html::hash( $n ) ] = $n;
			}
		}
		return $src;
	}

	/**
	 * Public and read-only: the translations, if they exist, of text that is on a page anybody
	 * may view. Nothing is stored or queued, and the answer is the same for everybody.
	 */
	public static function lookup( WP_REST_Request $r ) {
		$p    = tradupress();
		$lang = sanitize_key( (string) $r->get_param( 'lang' ) );
		if ( ! in_array( $lang, $p->settings->extra_langs(), true ) || ! $p->settings->get( 'dynamic_translation' ) ) {
			return new WP_Error( 'tradupress_lang', __( 'Unknown language.', 'tradu' ), array( 'status' => 400 ) );
		}
		$out = array();
		$src = self::texts( $r );
		if ( $src ) {
			$found  = $p->store->lookup_public( array_keys( $src ), $lang );
			$review = TraduPress_Translator::review_required( $lang );
			foreach ( $src as $h => $s ) {
				if ( ! isset( $found[ $h ] ) || null === $found[ $h ]['translation'] ) {
					continue;
				}
				if ( $review && TraduPress_Store::MACHINE === (int) $found[ $h ]['status'] ) {
					continue; // Approved translations only: machine output waits for a reviewer.
				}
				$out[ $s ] = TraduPress_Html::plain( $found[ $h ]['translation'] );
			}
		}
		$res = new WP_REST_Response( array( 't' => (object) $out ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Save text that scripts added to a page in a translator's browser, so that it can be
	 * translated. For logged-in translators of the language (see the route), and only while
	 * "Learn dynamic text" is switched on.
	 *
	 * Only text that is new to the site is saved and linked to the page it was seen on (it is
	 * public exactly when that page is). Text that already exists, from private, draft or
	 * password-protected content or from another page, is never attached to a page here, so
	 * it can never become public, or stay public after it was removed, through this route.
	 */
	public static function learn( WP_REST_Request $r ) {
		$p = tradupress();
		if ( ! $p->settings->get( 'dynamic_translation' ) || ! $p->settings->get( 'dynamic_learn' ) ) {
			return new WP_Error( 'tradupress_off', __( 'Learning dynamic text is switched off.', 'tradu' ), array( 'status' => 403 ) );
		}
		$saved   = 0;
		$src     = self::texts( $r );
		$post_id = absint( $r->get_param( 'post' ) );
		$url     = self::page_url( (string) $r->get_param( 'page' ), $post_id );
		if ( $src && $url && ( ! $post_id || current_user_can( 'read_post', $post_id ) ) ) {
			$new = array_diff_key( $src, $p->store->ids( array_keys( $src ) ) );
			if ( $new && TraduPress_Queue::rate_ok( count( $new ) ) ) {
				$ids = $p->store->ensure( $new, 'dynamic' );
				$p->store->link_strings( TraduPress_Translator::page_key_for( $post_id, $url ), $url, $post_id, array_values( $ids ) );
				$p->queue->enqueue_missing( $ids );
				$saved = count( $ids );
			}
		}
		return array( 'saved' => $saved );
	}
}
