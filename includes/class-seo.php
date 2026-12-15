<?php
/**
 * SEO (all free): hreflang + x-default, html lang/dir, canonical & og:url per language
 * (done in the output pass), og:locale, and hreflang alternates inside the WordPress core,
 * Yoast and Rank Math sitemaps.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Seo {

	/** @var TraduPress_Router */
	private static $router;

	/** @var TraduPress_Settings */
	private static $settings;

	public static function hooks( TraduPress_Router $router, TraduPress_Settings $settings ) {
		self::$router   = $router;
		self::$settings = $settings;
		add_action( 'wp_head', array( __CLASS__, 'head' ), 1 );
		add_filter( 'language_attributes', array( __CLASS__, 'language_attributes' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'wp_robots' ), 99 );
		add_filter( 'wpseo_robots', array( __CLASS__, 'yoast_robots' ), 99 );
		add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'rankmath_robots' ), 99 );
		// Rule #12: one hreflang method only. "head" (default) or "sitemap".
		if ( $settings->get( 'hreflang' ) && 'sitemap' === $settings->get( 'hreflang_method', 'head' ) && self::is_sitemap_request() && ! self::sitemap_mode_blocked() ) {
			TraduPress_Buffer::open( array( __CLASS__, 'sitemap_callback' ) );
		}
	}

	public static function language_attributes( $out ) {
		if ( self::$router->is_default() || is_admin() ) {
			return $out;
		}
		$lang = self::$router->current();
		$out  = preg_replace( '/lang="[^"]*"/', 'lang="' . esc_attr( TraduPress_Languages::tag( $lang ) ) . '"', $out );
		if ( TraduPress_Languages::is_rtl( $lang ) && false === strpos( $out, 'dir=' ) ) {
			$out .= ' dir="rtl"';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Which language versions of a page may be indexed / announced.
	 *
	 * Google rules (docs/research/google-seo-rules.md):
	 *  #21/#40 hreflang and sitemap alternates only to indexable, 200, canonical URLs;
	 *  #3/#24  a "translation" whose main content is still in the original language is a
	 *          duplicate - so a language version is indexed only once enough of its main
	 *          content is translated (and approved, if review is required);
	 *  #12     one hreflang method (HTML head OR sitemap), never both.
	 * ------------------------------------------------------------------ */

	/** Is the original page itself noindex (WooCommerce cart/checkout/account, SEO plugin, WP)? */
	public static function original_noindex( $post_id = 0 ) {
		if ( $post_id ) {
			if ( function_exists( 'wc_get_page_id' ) && in_array( (int) $post_id, array_map( 'intval', array( wc_get_page_id( 'cart' ), wc_get_page_id( 'checkout' ), wc_get_page_id( 'myaccount' ) ) ), true ) ) {
				return true;
			}
			if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
				return true;
			}
			$rm = get_post_meta( $post_id, 'rank_math_robots', true );
			if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) {
				return true;
			}
			if ( 'publish' !== get_post_status( $post_id ) ) {
				return true;
			}
		}
		return false;
	}

	/** Main-content translation coverage (0-100) of a post in $lang, or null when unknown. */
	public static function coverage( $post_id, $lang ) {
		$ids = get_post_meta( $post_id, '_tradupress_main_ids', true );
		if ( ! is_array( $ids ) || ! $ids ) {
			return null;
		}
		$store = tradupress()->store;
		$gen   = $store->gen( $lang );
		$cache = get_post_meta( $post_id, '_tradupress_cov', true );
		$cache = is_array( $cache ) ? $cache : array();
		if ( isset( $cache[ $lang ] ) && (int) $cache[ $lang ][1] === $gen ) {
			return (int) $cache[ $lang ][0];
		}
		global $wpdb;
		$ids    = array_map( 'intval', $ids );
		$ph     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$review = TraduPress_Translator::review_required( $lang );
		// Weight by words: a translated heading counts less than a translated paragraph.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders -- table names via %i; IN() list is one %d per id.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT s.words, t.status FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE s.id IN (' . $ph . ')', array_merge( array( TraduPress_Installer::table( 'strings' ), TraduPress_Installer::table( 'translations' ), $lang ), $ids ) ), ARRAY_A );
		$total = 0;
		$done  = 0;
		foreach ( (array) $rows as $r ) {
			$w      = max( 1, (int) $r['words'] );
			$total += $w;
			if ( null !== $r['status'] && ! ( $review && TraduPress_Store::MACHINE === (int) $r['status'] ) ) {
				$done += $w;
			}
		}
		$pct             = $total ? (int) floor( 100 * $done / $total ) : 100;
		$cache[ $lang ] = array( $pct, $gen );
		update_post_meta( $post_id, '_tradupress_cov', $cache );
		return $pct;
	}

	/** May the $lang version of $post_id (0 = non-singular page) be indexed? */
	public static function lang_indexable( $post_id, $lang, $rel_path = null ) {
		if ( $lang === self::$settings->default_lang() ) {
			return true;
		}
		if ( null !== $rel_path && self::$router->path_excluded( $rel_path ) ) {
			return false;
		}
		if ( $post_id ) {
			$ex = get_post_meta( $post_id, '_tradupress_exclude', true );
			if ( is_array( $ex ) && in_array( $lang, $ex, true ) ) {
				return false;
			}
			$min = (int) self::$settings->get( 'index_min_coverage', 0 );
			if ( $min > 0 ) {
				$cov = self::coverage( $post_id, $lang );
				if ( null !== $cov && $cov < $min ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Indexable versions of a page: lang => absolute URL. Empty when the original is noindex.
	 */
	public static function versions( $orig_url, $post_id = 0 ) {
		if ( self::original_noindex( $post_id ) ) {
			return array();
		}
		$path = (string) wp_parse_url( $orig_url, PHP_URL_PATH );
		$rel  = '/' . ltrim( (string) substr( $path, strlen( TraduPress_Router::home_path() ) ), '/' );
		$out  = array();
		foreach ( self::$settings->all_langs() as $lang ) {
			if ( self::lang_indexable( $post_id, $lang, $rel ) ) {
				$out[ $lang ] = self::$router->url_for( $lang, $orig_url );
			}
		}
		return count( $out ) > 1 ? $out : array();
	}

	/** Current request's original URL without tracking/query noise (paged kept). */
	private static function clean_original() {
		$orig = preg_replace( '/[?#].*$/', '', self::$router->original_url() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination number, cast to int.
		$paged = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 0;
		if ( $paged ) {
			$orig = add_query_arg( 'paged', $paged, $orig );
		}
		return $orig;
	}

	/** Should the current (translated) page carry noindex? */
	public static function current_noindex() {
		if ( self::$router->is_default() ) {
			return false;
		}
		$post_id = is_singular() ? (int) get_queried_object_id() : 0;
		$path    = (string) wp_parse_url( self::$router->original_url(), PHP_URL_PATH );
		$rel     = '/' . ltrim( (string) substr( $path, strlen( TraduPress_Router::home_path() ) ), '/' );
		return ! self::lang_indexable( $post_id, self::$router->current(), $rel );
	}

	public static function wp_robots( $robots ) {
		if ( self::current_noindex() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'] );
		}
		return $robots;
	}

	public static function yoast_robots( $robots ) {
		return self::current_noindex() ? 'noindex, follow' : $robots;
	}

	public static function rankmath_robots( $robots ) {
		if ( self::current_noindex() && is_array( $robots ) ) {
			$robots['index'] = 'noindex';
		}
		return $robots;
	}

	/**
	 * Effective hreflang method. All in One SEO discards every output buffer before printing
	 * its sitemaps, so sitemap mode cannot work there: fall back to <head> links (one method).
	 */
	public static function method() {
		$m = self::$settings->get( 'hreflang_method', 'head' );
		if ( 'sitemap' === $m && self::sitemap_mode_blocked() ) {
			return 'head';
		}
		return 'sitemap' === $m ? 'sitemap' : 'head';
	}

	public static function sitemap_mode_blocked() {
		return defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' );
	}

	public static function head() {
		if ( is_404() || is_search() || ! self::$settings->extra_langs() ) {
			return;
		}
		if ( ! self::$settings->get( 'hreflang' ) || 'head' !== self::method() ) {
			return;
		}
		if ( self::current_noindex() ) {
			return; // A noindex page must not announce alternates.
		}
		$post_id = is_singular() ? (int) get_queried_object_id() : 0;
		$orig    = self::clean_original();
		$vers    = self::versions( $orig, $post_id );
		foreach ( $vers as $lang => $url ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( TraduPress_Languages::tag( $lang ) ), esc_url( $url ) );
		}
		if ( $vers && self::$settings->get( 'x_default' ) ) {
			printf( '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n", esc_url( $vers[ self::$settings->default_lang() ] ) );
		}
	}

	public static function is_sitemap_request() {
		if ( is_admin() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}
		$uri = strtolower( TraduPress_Router::request_uri() );
		if ( false !== strpos( $uri, 'sitemap' ) && preg_match( '/\.xml(\?|$)/', $uri ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only tells that the request is for a sitemap.
		return isset( $_GET['sitemap'] ) || isset( $_GET['sitemap-subtype'] );
	}

	public static function sitemap_callback( $xml ) {
		try {
			return self::add_alternates( $xml );
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'sitemap: ' . $e->getMessage() );
			return $xml;
		}
	}

	public static function add_alternates( $xml ) {
		if ( false === strpos( $xml, '<urlset' ) ) {
			return $xml;
		}
		$langs  = self::$settings->all_langs();
		$router = self::$router;
		$xml    = preg_replace_callback(
			'#<url>(.*?)</url>#s',
			static function ( $m ) use ( $langs, $router ) {
				if ( false !== strpos( $m[1], 'xhtml:link' ) || ! preg_match( '#<loc>\s*(.*?)\s*</loc>#s', $m[1], $loc ) ) {
					return $m[0];
				}
				$url = html_entity_decode( str_replace( array( '<![CDATA[', ']]>' ), '', $loc[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
				if ( $router->lang_of_url( $url ) ) {
					return $m[0];
				}
				$post_id = (int) url_to_postid( $url );
				$vers    = TraduPress_Seo::versions( $url, $post_id );
				if ( ! $vers ) {
					return $m[0]; // Noindex original or no indexable translation: no alternates.
				}
				$links = '';
				foreach ( $vers as $lang => $href ) {
					$links .= "\n\t\t" . '<xhtml:link rel="alternate" hreflang="' . esc_attr( TraduPress_Languages::tag( $lang ) ) . '" href="' . esc_url( $href ) . '"/>';
				}
				if ( tradupress()->settings->get( 'x_default' ) ) {
					$links .= "\n\t\t" . '<xhtml:link rel="alternate" hreflang="x-default" href="' . esc_url( $url ) . '"/>';
				}
				// Google rule #38: every version is its own <url> with the identical alternate set.
				$out = '<url>' . $m[1] . $links . "\n\t</url>";
				foreach ( $vers as $lang => $href ) {
					if ( $href !== $url ) {
						$out .= "\n\t<url>\n\t\t<loc>" . esc_url( $href ) . '</loc>' . $links . "\n\t</url>";
					}
				}
				return $out;
			},
			$xml
		);
		if ( false === strpos( $xml, 'xmlns:xhtml' ) ) {
			$xml = preg_replace( '/<urlset\b/', '<urlset xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xml, 1 );
		}
		return $xml;
	}
}
