<?php
/**
 * Language URLs: /fr/translated-slug/ -> WordPress sees /original-slug/.
 *
 * - Default language has no prefix; /en/... (default code) 301s to the unprefixed URL.
 * - No cookie or browser-language redirects (the usual cause of redirect loops and
 *   of search engines only ever seeing one language).
 * - Old translated slugs 301 to the current one.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Router {

	/** @var TraduPress_Settings */
	private $settings;

	/** @var string */
	private $current;

	/** @var string|null Request URI as WordPress sees it (default-language form). */
	private $original_uri;

	/** @var string|null */
	private $pending_redirect;

	/** @var bool Language came from the referer (AJAX / REST). */
	private $from_referer = false;

	/** Entry files in the folder WordPress is installed in. They are addresses, never pages. */
	const ENTRY_FILES = array( 'wp-login.php', 'xmlrpc.php', 'wp-cron.php', 'wp-signup.php', 'wp-activate.php' );

	/** @var string[] Pattern of the site's own addresses that are never pages, by site id. */
	private static $system = array();

	public function __construct( TraduPress_Settings $settings ) {
		$this->settings = $settings;
		$this->current  = $settings->default_lang();
	}

	public function current() {
		return $this->current;
	}

	public function is_default() {
		return $this->current === $this->settings->default_lang();
	}

	public function set_current( $lang ) {
		if ( in_array( $lang, $this->settings->all_langs(), true ) ) {
			$this->current = $lang;
		}
	}

	public function from_referer() {
		return $this->from_referer;
	}

	public static function plain_permalinks() {
		return '' === (string) get_option( 'permalink_structure' );
	}

	public static function home_path() {
		$p = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return rtrim( $p ? $p : '/', '/' );
	}

	/**
	 * The current request URI, sanitized as a URL path (keeps percent-encoding, strips
	 * characters that are not valid in a URL, including encoded line breaks).
	 */
	public static function request_uri() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return '/';
		}
		$uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		return ( '' !== $uri && '/' === $uri[0] ) ? $uri : '/';
	}

	public static function home_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Detect language from the URL and rewrite REQUEST_URI before WordPress parses it.
	 */
	public function early_parse() {
		if ( empty( $_SERVER['REQUEST_URI'] ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$uri   = self::request_uri();
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$extra = $this->settings->extra_langs();
		$home  = self::home_path();

		if ( $home && 0 !== strpos( $path, $home . '/' ) && $path !== $home ) {
			return;
		}
		$rel = '/' . ltrim( (string) substr( $path, strlen( $home ) ), '/' );

		// Background requests: language comes from the page that made them.
		if ( $this->is_background_request( $rel, $query ) ) {
			$this->detect_from_referer();
			$this->add_locale_filter();
			return;
		}

		if ( self::plain_permalinks() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the language of the page with plain permalinks (?lang=fr); checked against the configured languages.
			$lang = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
			if ( in_array( $lang, $extra, true ) ) {
				$this->current = $lang;
			}
			$this->original_uri = $uri;
			$this->add_locale_filter();
			return;
		}

		$segs  = explode( '/', ltrim( $rel, '/' ) );
		$first = strtolower( rawurldecode( $segs[0] ) );

		if ( $first === $this->settings->default_lang() && $first && ! self::exists_as_slug( $first ) ) {
			// /en/about -> /about (default language never has a prefix).
			$rest                   = implode( '/', array_slice( $segs, 1 ) );
			$this->pending_redirect = home_url( '/' . $rest ) . ( $query ? '?' . $query : '' );
			$this->original_uri     = $uri;
			return;
		}

		if ( ! in_array( $first, $extra, true ) ) {
			$this->original_uri = $uri;
			return;
		}

		$this->current = $first;
		$rest          = array_slice( $segs, 1 );
		// Google treats URL paths as case-sensitive: /FR/… must not duplicate /fr/….
		$redirect      = rawurldecode( $segs[0] ) !== $first;
		$orig          = array();
		$rest_path     = '/' . implode( '/', $rest );

		if ( ! self::is_system_path( $rest_path ) && ! TraduPress_Slugs::too_long( $rest ) ) {
			foreach ( $rest as $seg ) {
				if ( '' === $seg ) {
					$orig[] = $seg;
					continue;
				}
				$found = TraduPress_Slugs::original_segment( TraduPress_Slugs::norm( $seg ), $first );
				if ( $found ) {
					$orig[] = $found['original'];
					if ( $found['history'] ) {
						$redirect = true;
					}
				} else {
					$orig[] = $seg;
					// Original slug used under a language that has a translated slug: canonical redirect.
					$map = TraduPress_Slugs::map( $first );
					if ( isset( $map[ TraduPress_Slugs::norm( $seg ) ] ) ) {
						$redirect = true;
					}
				}
			}
		} else {
			$orig = $rest;
		}

		$new_path                = $home . '/' . implode( '/', $orig );
		$this->original_uri      = $new_path . ( '' !== $query ? '?' . $query : '' );
		$_SERVER['REQUEST_URI']  = $this->original_uri;
		$GLOBALS['tradupress_lang_path'] = $first;

		$orig_rel = '/' . ltrim( (string) substr( $new_path, strlen( $home ) ), '/' );
		if ( '/' !== $orig_rel && $this->path_excluded( $orig_rel ) && ! self::is_system_path( $orig_rel ) ) {
			// Excluded from translation: one URL only (no untranslated duplicate under /fr/).
			$this->current          = $this->settings->default_lang();
			$this->pending_redirect = $this->scheme_host() . $this->original_uri;
			return;
		}
		if ( $redirect ) {
			$this->pending_redirect = $this->localize_url( $this->scheme_host() . $this->original_uri, $first );
		}
		$this->add_locale_filter();
	}

	private static function exists_as_slug( $slug ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-row lookup by slug while the address is parsed, before post types are registered.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_status = %s LIMIT 1', $wpdb->posts, $slug, 'publish' ) );
	}

	private function is_background_request( $rel, $query ) {
		if ( wp_doing_ajax() ) {
			return true;
		}
		$rest = trim( (string) rest_get_url_prefix(), '/' );
		if ( ( '' !== $rest && 0 === strpos( $rel, '/' . $rest . '/' ) ) || false !== strpos( $query, 'wc-ajax=' ) || false !== strpos( $query, 'rest_route=' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Is this path (relative to the home address) one of the site's own addresses that are
	 * never pages: the admin, the login and the other entry files, the content, plugins and
	 * includes folders, the REST API? Such an address never carries a language.
	 *
	 * Where they are is asked from WordPress instead of assumed: a site can keep WordPress in
	 * its own folder, move the content folder or change the prefix of the REST API.
	 *
	 * @param string $rel Path relative to the home address, with a leading slash.
	 */
	public static function is_system_path( $rel ) {
		return 1 === preg_match( self::system_pattern(), (string) $rel );
	}

	private static function system_pattern() {
		$site = get_current_blog_id();
		if ( isset( self::$system[ $site ] ) ) {
			return self::$system[ $site ];
		}
		// Not the uploads folder: it is normally inside the content folder, links to files are
		// left alone anyway (see localize_url()), and asking for it this early would make
		// WordPress keep an answer that the theme and later plugins can no longer change.
		$urls = array( admin_url(), includes_url(), content_url(), plugins_url() );
		foreach ( self::ENTRY_FILES as $file ) {
			$urls[] = site_url( $file );
		}
		// Answered by WordPress at the home address itself.
		$paths = array( '/robots.txt', '/favicon.ico', '/' . trim( (string) rest_get_url_prefix(), '/' ) );
		foreach ( $urls as $url ) {
			$paths[] = self::path_in_site( $url );
		}
		$parts = array();
		foreach ( array_unique( $paths ) as $path ) {
			if ( '' !== $path && '/' !== $path ) { // Never the home address itself.
				$parts[] = preg_quote( $path, '#' );
			}
		}
		$pattern = '#^(?:' . implode( '|', $parts ) . ')(?:/|$|\?)#i';
		// Other plugins and the theme can still change these addresses while WordPress loads:
		// the answer is kept only once everything is loaded.
		if ( did_action( 'wp_loaded' ) ) {
			self::$system[ $site ] = $pattern;
		}
		return $pattern;
	}

	/**
	 * The path of one of the site's own URLs, relative to the home address. Empty when the
	 * URL is on another host (a CDN) or outside the home address: such a URL is never given a
	 * language anyway.
	 */
	private static function path_in_site( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( ! is_array( $p ) || empty( $p['path'] ) || ( isset( $p['host'] ) && strtolower( $p['host'] ) !== self::home_host() ) ) {
			return '';
		}
		$path = '/' . trim( $p['path'], '/' );
		$home = self::home_path();
		if ( '' === $home || 0 === strpos( $path . '/', $home . '/' ) ) {
			return '/' . ltrim( (string) substr( $path, strlen( $home ) ), '/' );
		}
		if ( is_multisite() ) {
			// A site in a sub-folder of a network: WordPress's own rewrite rules answer the
			// content, admin and includes folders under /site/… the same as under the network.
			$network = rtrim( (string) wp_parse_url( network_home_url( '/' ), PHP_URL_PATH ), '/' );
			if ( '' === $network || 0 === strpos( $path . '/', $network . '/' ) ) {
				return '/' . ltrim( (string) substr( $path, strlen( $network ) ), '/' );
			}
		}
		return '';
	}

	private function detect_from_referer() {
		$ref = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		if ( ! $ref ) {
			return;
		}
		$lang = $this->lang_of_url( $ref );
		if ( $lang ) {
			$this->current      = $lang;
			$this->from_referer = true;
		}
	}

	/** Language of a (localized) URL, or '' for the default. */
	public function lang_of_url( $url ) {
		if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== self::home_host() ) {
			return '';
		}
		if ( self::plain_permalinks() ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			return isset( $q['lang'] ) && in_array( $q['lang'], $this->settings->extra_langs(), true ) ? $q['lang'] : '';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$rel  = ltrim( (string) substr( $path, strlen( self::home_path() ) ), '/' );
		$seg  = strtolower( strtok( $rel, '/' ) );
		return in_array( $seg, $this->settings->extra_langs(), true ) ? $seg : '';
	}

	private function add_locale_filter() {
		if ( $this->is_default() || ! $this->settings->get( 'use_language_packs' ) ) {
			return;
		}
		$locale = TraduPress_Languages::locale( $this->current );
		add_filter(
			'locale',
			static function ( $l ) use ( $locale ) {
				return is_admin() && ! wp_doing_ajax() ? $l : $locale;
			},
			20
		);
	}

	public function hooks() {
		add_action( 'template_redirect', array( $this, 'do_pending_redirect' ), 0 );
		add_filter( 'redirect_canonical', array( $this, 'filter_redirect' ), 99 );
		add_filter( 'wp_redirect', array( $this, 'filter_redirect' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		if ( $this->pending_redirect ) {
			add_action( 'parse_request', array( $this, 'do_pending_redirect' ), 0 );
		}
	}

	public function query_vars( $vars ) {
		if ( self::plain_permalinks() ) {
			$vars[] = 'lang';
		}
		return $vars;
	}

	public function do_pending_redirect() {
		if ( ! $this->pending_redirect ) {
			return;
		}
		$to                     = $this->pending_redirect;
		$this->pending_redirect = null;
		wp_safe_redirect( $to, 301, 'Tradu' );
		exit;
	}

	/**
	 * Keep the visitor's language through WordPress / plugin redirects.
	 */
	public function filter_redirect( $location ) {
		if ( ! $location || $this->is_default() || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $location;
		}
		return $this->localize_url( $location, $this->current );
	}

	public function scheme_host() {
		$p    = wp_parse_url( home_url() );
		$port = isset( $p['port'] ) ? ':' . $p['port'] : '';
		return $p['scheme'] . '://' . $p['host'] . $port;
	}

	/** Default-language URL of the current request. */
	public function original_url() {
		$uri = null !== $this->original_uri ? $this->original_uri : self::request_uri();
		if ( self::plain_permalinks() ) {
			$uri = remove_query_arg( 'lang', $uri );
		}
		return $this->scheme_host() . $uri;
	}

	/** Current page in $lang. */
	public function url_for( $lang, $url = null ) {
		$url = $url ? $url : $this->original_url();
		return $lang === $this->settings->default_lang() ? $url : $this->localize_url( $url, $lang );
	}

	/**
	 * Is the default-language path excluded from translation by settings?
	 */
	public function path_excluded( $rel_path ) {
		foreach ( $this->settings->lines( 'excluded_paths' ) as $pattern ) {
			$pattern = '/' . ltrim( $pattern, '/' );
			if ( fnmatch( $pattern, $rel_path ) || rtrim( $pattern, '/' ) === rtrim( $rel_path, '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Translate an internal default-language URL into $lang. Non-internal URLs are returned unchanged.
	 */
	public function localize_url( $url, $lang ) {
		if ( ! is_string( $url ) || '' === $url || ! in_array( $lang, $this->settings->extra_langs(), true ) ) {
			return $url;
		}
		$first = $url[0];
		if ( '#' === $first || '?' === $first ) {
			return $url;
		}
		$p = wp_parse_url( $url );
		if ( false === $p ) {
			return $url;
		}
		if ( isset( $p['scheme'] ) && ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return $url;
		}
		$abs = isset( $p['host'] );
		if ( $abs && strtolower( $p['host'] ) !== self::home_host() ) {
			return $url;
		}
		if ( ! $abs && ( ! isset( $p['path'] ) || '/' !== substr( $p['path'], 0, 1 ) || '//' === substr( $url, 0, 2 ) ) ) {
			return $url; // Relative URL: resolves against the (already localized) page.
		}
		$path = isset( $p['path'] ) ? $p['path'] : '/';
		$home = self::home_path();
		if ( $home && 0 !== strpos( $path, $home . '/' ) && $path !== $home ) {
			return $url;
		}
		$rel = '/' . ltrim( (string) substr( $path, strlen( $home ) ), '/' );
		if ( self::is_system_path( $rel ) ) {
			return $url;
		}
		$last = basename( $rel );
		if ( false !== strpos( $last, '.' ) && ! preg_match( '/\.(html?|php)$/i', $last ) ) {
			return $url; // Files: images, PDFs, sitemaps...
		}
		if ( $this->path_excluded( $rel ) ) {
			return $url;
		}
		$query = isset( $p['query'] ) ? $p['query'] : '';
		$frag  = isset( $p['fragment'] ) ? '#' . $p['fragment'] : '';

		if ( self::plain_permalinks() ) {
			parse_str( $query, $q );
			if ( isset( $q['lang'] ) ) {
				return $url;
			}
			$query = ( '' !== $query ? $query . '&' : '' ) . 'lang=' . rawurlencode( $lang );
			$base  = $abs ? $this->scheme_host() : '';
			return $base . $path . '?' . $query . $frag;
		}

		$segs = explode( '/', ltrim( $rel, '/' ) );
		if ( in_array( strtolower( $segs[0] ), $this->settings->all_langs(), true ) && ! self::looks_like_page( $segs[0] ) ) {
			return $url; // Already localized.
		}
		// The address of a page that does not exist (the language switcher links to it in
		// every language) only gets its language prefix: its segments are whatever somebody
		// typed, not slugs of the site.
		$missing = did_action( 'wp' ) && is_404() && $url === $this->original_url();
		if ( $this->settings->get( 'slug_translation' ) && ! $missing && ! TraduPress_Slugs::too_long( $segs ) ) {
			foreach ( $segs as $i => $seg ) {
				if ( '' !== $seg && ! preg_match( '/^(?:page|feed|\d+)$/', $seg ) ) {
					$tr = TraduPress_Slugs::translate_segment( TraduPress_Slugs::norm( $seg ), $lang );
					if ( $tr ) {
						$segs[ $i ] = $tr;
					}
				}
			}
		}
		$new  = $home . '/' . $lang . '/' . implode( '/', $segs );
		$new  = preg_replace( '#/{2,}#', '/', $new );
		$base = $abs ? $this->scheme_host() : '';
		return $base . $new . ( '' !== $query ? '?' . $query : '' ) . $frag;
	}

	private static function looks_like_page( $seg ) {
		return false; // Language codes are reserved as first path segment.
	}

	/** Inverse of localize_url: localized URL -> default-language URL. */
	public function unlocalize_url( $url ) {
		$lang = $this->lang_of_url( $url );
		if ( ! $lang ) {
			return $url;
		}
		if ( self::plain_permalinks() ) {
			return remove_query_arg( 'lang', $url );
		}
		$p    = wp_parse_url( $url );
		$home = self::home_path();
		$rel  = ltrim( (string) substr( $p['path'], strlen( $home ) ), '/' );
		$segs = array_slice( explode( '/', $rel ), 1 );
		foreach ( $segs as $i => $seg ) {
			if ( '' === $seg ) {
				continue;
			}
			$f = TraduPress_Slugs::original_segment( TraduPress_Slugs::norm( $seg ), $lang );
			if ( $f ) {
				$segs[ $i ] = $f['original'];
			}
		}
		return $this->scheme_host() . $home . '/' . implode( '/', $segs ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' ) . ( isset( $p['fragment'] ) ? '#' . $p['fragment'] : '' );
	}
}
