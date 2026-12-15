<?php
/**
 * Front-end pipeline: translate the final HTML of a page.
 *
 * Speed:
 *  - One database query per page (all segments at once).
 *  - The lookup result of a page is cached per (page, language, translation generation):
 *    a cached page costs one small file read instead of a query.
 *  - Machine translation never happens during a page view (it is queued).
 *
 * Safety:
 *  - Only full HTML documents are touched. JSON, XML, REST, AJAX, feeds, emails,
 *    builder editors: untouched. No markup is ever injected into gettext strings,
 *    so nothing leaks into orders, PDFs or APIs.
 *  - Any error returns the original page.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Translator {

	private $settings;
	private $router;
	private $store;
	private $queue;

	/** @var string */
	private $page_key = '';

	/** @var int */
	private $post_id = 0;

	/** @var bool */
	private $started = false;

	/** @var array Units of the last translated page (editor). */
	private $editor_units = array();

	public function __construct( TraduPress_Settings $settings, TraduPress_Router $router, TraduPress_Store $store, TraduPress_Queue $queue ) {
		$this->settings = $settings;
		$this->router   = $router;
		$this->store    = $store;
		$this->queue    = $queue;
	}

	public function hooks() {
		add_action( 'template_redirect', array( $this, 'start' ), 1 );
	}

	public function editor_mode() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a flag in the address that opens the visual editor; the permission is checked right here.
		return isset( $_GET['tradupress_editor'] ) && TraduPress_Roles::can_translate( $this->router->current() );
	}

	private function should_process() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( is_feed() || is_robots() || is_trackback() || ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
			return false;
		}
		if ( TraduPress_Compat::is_builder_request() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows an editor the page without translation; nothing is changed.
		if ( isset( $_GET['tradupress_off'] ) && current_user_can( 'edit_posts' ) ) {
			return false;
		}
		if ( ! $this->settings->extra_langs() ) {
			return false;
		}
		$path = (string) wp_parse_url( $this->router->original_url(), PHP_URL_PATH );
		$rel  = '/' . ltrim( (string) substr( $path, strlen( TraduPress_Router::home_path() ) ), '/' );
		if ( $this->router->path_excluded( $rel ) ) {
			return false;
		}
		return (bool) apply_filters( 'tradupress_should_translate', true );
	}

	/** Per-page control: is the current singular excluded for the current language? */
	public function page_excluded( $lang = null ) {
		$lang = $lang ? $lang : $this->router->current();
		if ( ! is_singular() ) {
			return false;
		}
		$ex = get_post_meta( get_queried_object_id(), '_tradupress_exclude', true );
		return is_array( $ex ) && in_array( $lang, $ex, true );
	}

	public function start() {
		if ( $this->started || ! $this->should_process() ) {
			return;
		}
		$this->started  = true;
		$this->post_id  = is_singular() ? (int) get_queried_object_id() : 0;
		$this->page_key = self::page_key_for( $this->post_id, $this->router->original_url() );
		if ( self::is_order_received() ) {
			// All order-received pages share one template: one key (not one per order), separate from checkout.
			$this->page_key = md5( 'wc:order-received' );
		}

		if ( $this->router->is_default() ) {
			$this->discover_now = $this->discovery_allowed();
			TraduPress_Buffer::html( array( $this, 'discover_callback' ) );
			return;
		}
		if ( $this->page_excluded() ) {
			return;
		}
		TraduPress_Buffer::html( array( $this, 'translate_callback' ) );
	}

	public static function page_key_for( $post_id, $url ) {
		if ( $post_id ) {
			return md5( 'post:' . $post_id );
		}
		return md5( 'url:' . strtok( (string) wp_parse_url( $url, PHP_URL_PATH ), '?' ) );
	}

	private static function is_html_response( $html ) {
		foreach ( headers_list() as $h ) {
			if ( 0 === stripos( $h, 'content-type:' ) && false === stripos( $h, 'text/html' ) ) {
				return false;
			}
		}
		return false !== stripos( $html, '<html' ) || false !== stripos( $html, '<body' );
	}

	/* --------------------------------------------------------------- discovery */

	/** Parameters in an address that never change what the page says (page numbers, campaign tags). */
	const PLAIN_ARGS = array( 'paged', 'page', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid' );

	/**
	 * May the page that is being served be read for new text?
	 *
	 * Only a plain view of a page by a visitor who is not logged in, and for whom nothing on
	 * the page was made personal: no bots, no search results, no submitted forms, no order
	 * pages, no addresses with filter parameters, and no browser that holds a cookie which
	 * makes WordPress or WooCommerce build the page for that one visitor (see personal_cookie()).
	 */
	private function discovery_allowed() {
		if ( TraduPress_Compat::is_bot() || is_search() || is_404() || is_preview() ) {
			return false;
		}
		if ( 'GET' !== self::request_method() ) {
			return false; // The answer to a submitted form can repeat what the visitor typed.
		}
		if ( is_user_logged_in() ) {
			// A logged-in view can show what only that user may see (their name and account,
			// members-only text, private posts in listings): it is never recorded. When an
			// editor browses the site, the page is read the way a visitor sees it instead.
			if ( current_user_can( 'edit_posts' ) && ! get_transient( 'tradupress_disc_' . $this->page_key ) ) {
				add_action( 'shutdown', array( $this, 'read_as_visitor' ) );
			}
			return false;
		}
		if ( self::is_order_received() || self::personal_cookie() ) {
			return false; // An order, a cart, a comment waiting for moderation, a protected post.
		}
		if ( self::extra_query_args() ) {
			return false; // Filter / cart / random query URLs: crawler traps.
		}
		return ! get_transient( 'tradupress_disc_' . $this->page_key );
	}

	/** The request method, in capitals (GET when it is not known, as on the command line). */
	private static function request_method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Names of the parameters in the address that are not in PLAIN_ARGS. Only the names
	 * matter: each one is compared with that list, the values are never used.
	 *
	 * @return string[]
	 */
	private static function extra_query_args() {
		wp_parse_str( (string) wp_parse_url( TraduPress_Router::request_uri(), PHP_URL_QUERY ), $params );
		return array_values( array_diff( array_map( 'strval', array_keys( $params ) ), self::PLAIN_ARGS ) );
	}

	/**
	 * Does the browser hold a cookie that makes WordPress or WooCommerce build the page for
	 * this visitor alone? The name and e-mail of somebody who left a comment (WordPress then
	 * shows them their own comment while it waits for moderation), the password of a protected
	 * post, a shop session (a cart, a delivery address, a coupon). Such a view is not read.
	 * Only these named cookies are looked for, and only whether they are there: their values
	 * are never used.
	 */
	private static function personal_cookie() {
		$hash  = defined( 'COOKIEHASH' ) ? COOKIEHASH : '';
		$names = array(
			'comment_author_' . $hash,
			'comment_author_email_' . $hash,
			'wp-postpass_' . $hash,
			'wp_woocommerce_session_' . $hash,
			'woocommerce_items_in_cart',
			'woocommerce_cart_hash',
			'edd_items_in_cart',
		);
		/**
		 * Filters the names of the cookies that make a page personal: a view by a browser that
		 * holds one of them is not read for new text.
		 *
		 * @param string[] $names Cookie names.
		 */
		foreach ( (array) apply_filters( 'tradupress_personal_cookies', $names ) as $name ) {
			if ( is_string( $name ) && '' !== $name && isset( $_COOKIE[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_order_received() {
		return function_exists( 'is_wc_endpoint_url' ) && ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'view-order' ) );
	}

	/**
	 * Never store personal data as translatable strings: customer details on order pages,
	 * and - everywhere - any text containing an e-mail address or a phone-like number.
	 */
	const PII_SELECTORS = array(
		'.woocommerce-customer-details', 'address', '.order-customer-note', '.woocommerce-order-overview__email', '.woocommerce-order-overview__order',
		'.woocommerce-order-overview__date', '.woocommerce-order-overview__total', '.wc-block-order-confirmation-billing-address',
		'.wc-block-order-confirmation-shipping-address', '.wc-block-components-address-card', '.wp-block-woocommerce-order-confirmation-billing-address',
		'.wp-block-woocommerce-order-confirmation-shipping-address', '.wp-block-woocommerce-order-confirmation-summary', '.woocommerce-MyAccount-content address',
	);

	public static function looks_personal( $source ) {
		$plain = TraduPress_Html::plain( $source );
		return (bool) preg_match( '/[^\s@<>]+@[^\s@<>]+\.[a-z]{2,}|(?:\+?\d[\s().-]?){7,}/i', $plain );
	}

	/** @var bool */
	private $discover_now = false;

	/**
	 * Load the current page once more without the editor's login (non-blocking, like core's
	 * spawn_cron()), so its text is recorded as an anonymous visitor sees it.
	 */
	public function read_as_visitor() {
		$url = $this->router->original_url();
		if ( ! $url || wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return;
		}
		wp_remote_get(
			$url,
			array(
				'timeout'    => 0.01,
				'blocking'   => false,
				'cookies'    => array(),
				// No site address in it: a domain with "bot", "scan" or "monitor" in its name
				// would make the reader look like a crawler to TraduPress_Compat::is_bot().
				'user-agent' => 'Mozilla/5.0 (compatible; Tradu page reader)',
				'sslverify'  => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own loopback filter (as in spawn_cron()).
			)
		);
	}

	public function discover_callback( $html ) {
		try {
			if ( ! self::is_html_response( $html ) ) {
				return $html;
			}
			$html = TraduPress_Blocks::filter_html( $html, $this->router->current() );
			if ( $this->discover_now && 200 === http_response_code() ) {
				$this->discover( $html );
			}
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'discover: ' . $e->getMessage() );
		}
		return $html;
	}

	/**
	 * Record which strings this page uses; carry translations over edited sentences; queue new ones.
	 */
	public function discover( $html, $page_key = null, $url = null, $post_id = null ) {
		$page_key = $page_key ? $page_key : $this->page_key;
		$url      = $url ? $url : $this->router->original_url();
		$post_id  = null === $post_id ? $this->post_id : $post_id;
		set_transient( 'tradupress_disc_' . $page_key, 1, 10 * MINUTE_IN_SECONDS );

		$sel      = $this->settings->lines( 'excluded_selectors' );
		$personal = self::is_order_received() || ( function_exists( 'is_account_page' ) && is_account_page() );
		if ( $personal ) {
			$sel = array_merge( $sel, self::PII_SELECTORS );
		}
		$doc     = new TraduPress_Html( $html, $sel );
		$sources = array();
		foreach ( $doc->units as $u ) {
			// On pages that show a customer's data, also skip anything that looks like an e-mail or phone
			// number. Elsewhere such text is public site content (a shop's own phone number) and translatable.
			if ( ! $personal || ! self::looks_personal( $u['source'] ) ) {
				$sources[ $u['hash'] ] = $u['source'];
			}
		}
		ksort( $sources );
		$fp = md5( implode( ',', array_keys( $sources ) ) );
		if ( $this->store->page_fingerprint( $page_key ) === $fp ) {
			return;
		}
		if ( ! TraduPress_Queue::rate_ok( count( $sources ) ) && ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$ids = $this->store->ensure( $sources );

		// Strings new to this page vs strings that left it -> translation memory.
		$known   = array();
		$removed = array();
		foreach ( $this->settings->extra_langs() as $lang ) {
			foreach ( $this->store->orphans( $page_key, $lang, array_values( $ids ) ) as $oid => $row ) {
				$removed[ $oid ] = $row['source'];
			}
		}
		if ( $removed ) {
			global $wpdb;
			$usage = TraduPress_Installer::table( 'usage' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$known = array_flip( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT string_id FROM %i WHERE page_key = %s', $usage, $page_key ) ) ) );
			$added = array();
			foreach ( $ids as $hash => $id ) {
				if ( ! isset( $known[ $id ] ) ) {
					$added[ $id ] = $sources[ $hash ];
				}
			}
			TraduPress_Memory::carry_over( $removed, $added );
		}

		$this->store->record_page( $page_key, $url, $post_id, $fp, array_values( $ids ) );
		$this->queue->enqueue_missing( $ids );
	}

	/* --------------------------------------------------------------- translation */

	public function translate_callback( $html ) {
		try {
			if ( ! self::is_html_response( $html ) ) {
				return $html;
			}
			return $this->translate_html( $html, $this->router->current() );
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'translate: ' . $e->getMessage() );
			return $html;
		}
	}

	/** Max cached pages per language and generation (hard cap on disk use). */
	const CACHE_MAX_FILES = 20000;

	/**
	 * Translation-lookup cache, one small data file per (page, language, generation).
	 *
	 * We cache the *lookup result* (segment hash => translation), not the rendered HTML:
	 * pages that contain per-request bytes (random ids, nonces, tracking scripts, shuffled
	 * classes) still hit, and disk use is bounded by the number of real pages, not by traffic.
	 *
	 * The files hold JSON, never code. They live in the uploads folder of the current site
	 * (every site of a network has its own), in a folder that refuses web requests, and their
	 * names are a keyed hash that cannot be guessed from the page, its language or its URL.
	 */
	private function map_file( $lang ) {
		$dir = self::cache_dir();
		if ( '' === $this->page_key || '' === $dir || ! preg_match( '/^[a-z0-9_-]+$/', (string) $lang ) ) {
			return '';
		}
		$gen  = (int) $this->store->gen( $lang );
		$name = hash_hmac( 'sha256', get_current_blog_id() . '|' . $lang . '|' . $gen . '|' . $this->page_key, wp_salt() );
		return $dir . $lang . '/' . $gen . '/' . substr( $name, 0, 2 ) . '/' . $name . '.json';
	}

	private static function read_map( $file ) {
		if ( ! $file || ! is_readable( $file ) || ( time() - (int) filemtime( $file ) ) > DAY_IN_SECONDS ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local cache file, not a remote URL.
		$map = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $map ) || ! isset( $map['f'] ) || ! is_array( $map['f'] ) ) {
			return null;
		}
		$map['fz'] = isset( $map['fz'] ) && is_array( $map['fz'] ) ? $map['fz'] : array();
		return $map;
	}

	private function write_map( $file, array $map ) {
		if ( ! $file || count( $map['f'] ) > 5000 ) {
			return; // No cache folder, or a pathological page: don't cache.
		}
		$json = wp_json_encode( $map, JSON_UNESCAPED_UNICODE );
		$dir  = dirname( $file );
		if ( ! is_string( $json ) || '' === $json || ! self::cache_ready() ) {
			return;
		}
		if ( ! is_file( $file ) ) {
			// One counter per language, reset whenever the generation changes.
			$lang = basename( dirname( dirname( $dir ) ) );
			$gen  = basename( dirname( $dir ) );
			$c    = get_option( 'tradupress_cache_n', array() );
			$c    = is_array( $c ) ? $c : array();
			$cur  = isset( $c[ $lang ] ) && (string) $c[ $lang ][0] === $gen ? (int) $c[ $lang ][1] : 0;
			if ( $cur >= self::CACHE_MAX_FILES ) {
				return;
			}
			$c[ $lang ] = array( $gen, $cur + 1 );
			update_option( 'tradupress_cache_n', $c, false );
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}
		// The file is written under a random name and then renamed, so a concurrent request never
		// reads half of it. WP_Filesystem cannot do this: its move() is not atomic and it may ask
		// for FTP credentials, which a front-end page view cannot give.
		$tmp = $dir . '/' . wp_generate_password( 32, false ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- see the comment above.
		if ( false === file_put_contents( $tmp, $json ) ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- see the comment above.
		if ( ! @rename( $tmp, $file ) ) {
			wp_delete_file( $tmp );
		}
	}

	/**
	 * The plugin's own folder in the uploads folder of the current site: uploads/tradu/.
	 * Empty string when the site has no usable uploads folder.
	 */
	private static function data_dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		return trailingslashit( $uploads['basedir'] ) . 'tradu/';
	}

	/**
	 * Folder of the lookup cache of the current site: uploads/tradu/cache/<site id>/.
	 * The site id is part of the path so that two sites can never read each other's files,
	 * also on networks whose sites share one uploads folder.
	 */
	public static function cache_dir() {
		$dir = self::data_dir();
		return '' === $dir ? '' : $dir . 'cache/' . get_current_blog_id() . '/';
	}

	/**
	 * Create the cache folder of the current site and close it to web requests: deny rules
	 * for Apache in uploads/tradu/ (they cover everything below it) and empty index files
	 * against directory listings. Servers that ignore .htaccess cannot serve the cache
	 * either, because its file names cannot be guessed (see map_file()).
	 *
	 * @return bool Whether the folder can be used.
	 */
	public static function cache_ready() {
		$root = self::data_dir();
		$dir  = self::cache_dir();
		if ( '' === $dir || ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) ) {
			return false;
		}
		if ( is_file( $root . '.htaccess' ) && is_file( $dir . 'index.html' ) ) {
			return true;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- four small guard files in the plugin's own uploads folder, written while a front-end page is served (WP_Filesystem may ask for credentials there).
		file_put_contents( $root . '.htaccess', "# Tradu: data files, never served.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n" );
		file_put_contents( $root . 'index.html', '' );
		file_put_contents( $root . 'cache/index.html', '' );
		file_put_contents( $dir . 'index.html', '' );
		// phpcs:enable
		// Without the deny rules in place nothing is cached.
		return is_file( $root . '.htaccess' ) && is_file( $dir . 'index.html' );
	}

	/**
	 * May the lookup result of this request be kept in the cache? A post has its own entry.
	 * Every other page is told apart by its path alone, so search results and addresses with
	 * filter parameters, which share the path of the page they filter, are not cached: they
	 * would fill that page's entry with text that is not on it.
	 */
	private function cache_allowed() {
		if ( is_search() || 'GET' !== self::request_method() ) {
			return false;
		}
		return $this->post_id || ! array_diff( self::extra_query_args(), array( 'lang' ) );
	}

	public function translate_html( $html, $lang ) {
		$editor    = $this->editor_mode();
		$cacheable = $this->settings->get( 'page_cache' ) && ! $editor && ! is_user_logged_in() && 200 === http_response_code() && ! self::is_order_received() && $this->cache_allowed();
		$t0        = microtime( true );
		$html      = TraduPress_Blocks::filter_html( $html, $lang );
		$doc       = new TraduPress_Html( $html, $this->settings->lines( 'excluded_selectors' ) );

		$hashes = array();
		foreach ( $doc->units as $u ) {
			$hashes[ $u['hash'] ] = true;
		}
		$hashes = array_keys( $hashes );

		// Lookup cache: only hashes the cached map does not know yet go to the database.
		$file    = $cacheable ? $this->map_file( $lang ) : '';
		$map     = $file ? self::read_map( $file ) : null;
		$map     = $map ? $map : array(
			'f'  => array(),
			'fz' => array(),
		);
		$need    = array_values( array_diff( $hashes, array_keys( $map['f'] ) ) );
		$dirty   = false;
		$queries = 0;
		if ( $need ) {
			$fresh = $this->store->lookup( $need, $lang );
			$queries++;
			foreach ( $need as $h ) {
				// Unknown strings are remembered as null too, so they are not looked up again.
				$map['f'][ $h ] = isset( $fresh[ $h ] ) ? array( $fresh[ $h ]['id'], $fresh[ $h ]['translation'], $fresh[ $h ]['status'] ) : null;
			}
			$dirty = true;
		}
		$found = array();
		foreach ( $hashes as $h ) {
			if ( isset( $map['f'][ $h ] ) ) {
				$found[ $h ] = array(
					'id'          => (int) $map['f'][ $h ][0],
					'translation' => $map['f'][ $h ][1],
					'status'      => (int) $map['f'][ $h ][2],
				);
			}
		}
		$review  = self::review_required( $lang ) && ! $editor;
		$tr      = array();
		$missing = array();
		foreach ( $doc->units as $u ) {
			$h = $u['hash'];
			if ( isset( $found[ $h ] ) && null !== $found[ $h ]['translation'] ) {
				if ( $review && TraduPress_Store::MACHINE === (int) $found[ $h ]['status'] ) {
					continue; // Approved translations only: machine output waits for a reviewer.
				}
				$tr[ $h ] = $found[ $h ]['translation'];
			} else {
				$missing[ $h ] = $u['source'];
			}
		}

		// Sentence edited but default-language page not re-visited yet: show the closest old translation.
		// Results (also "no match") are cached in the map, so this runs once per new sentence.
		$fz_todo = array();
		foreach ( $missing as $h => $src ) {
			if ( array_key_exists( $h, $map['fz'] ) ) {
				if ( null !== $map['fz'][ $h ] ) {
					$tr[ $h ] = $map['fz'][ $h ];
				}
			} else {
				$fz_todo[ $h ] = $src;
			}
		}
		if ( $fz_todo && $this->page_key ) {
			$ids = array();
			foreach ( $found as $f ) {
				$ids[] = $f['id'];
			}
			$orphans = $this->store->orphans( $this->page_key, $lang, $ids );
			$queries++;
			$cands   = array();
			foreach ( array_slice( $orphans, 0, 150, true ) as $oid => $row ) {
				$cands[ $oid ] = $row['source'];
			}
			$n        = 0;
			$deadline = microtime( true ) + 0.03; // Hard 30 ms budget: a visitor never waits for fuzzy matching.
			foreach ( $fz_todo as $h => $src ) {
				$hit = null;
				if ( microtime( true ) > $deadline ) {
					break; // Not marked as checked: the next view continues where this one stopped.
				}
				if ( $cands && ++$n <= 40 ) {
					$best = TraduPress_Fuzzy::best( $src, $cands, (int) $this->settings->get( 'fuzzy_threshold', 75 ) );
					if ( $best ) {
						$hit = TraduPress_Memory::adapt( $orphans[ $best[0] ]['translation'], $cands[ $best[0] ], $src );
						unset( $cands[ $best[0] ] );
					}
				}
				$map['fz'][ $h ] = $hit;
				if ( null !== $hit ) {
					$tr[ $h ] = $hit;
				}
			}
			$dirty = true;
		}

		// Queue known-but-untranslated strings (never strings first seen on a translated page).
		if ( $this->settings->is_auto_lang( $lang ) && ! TraduPress_Compat::is_bot() ) {
			$queue = array();
			foreach ( $missing as $h => $src ) {
				if ( isset( $found[ $h ] ) && ! isset( $tr[ $h ] ) ) {
					$queue[] = $found[ $h ]['id'];
				}
			}
			if ( $queue && $dirty ) {
				// Only when this page brought new information: a cached page never re-queues on every view.
				$this->store->enqueue( $queue, $lang );
			}
		}

		$router = $this->router;
		$tag_cb = static function ( $tag, $name ) use ( $router, $lang ) {
			return TraduPress_Translator::rewrite_tag( $tag, $name, $lang, $router );
		};
		$wrap = null;
		if ( $editor ) {
			$this->editor_units = array( $doc, $found, $tr );
			$wrap               = static function ( $fragment, $u, $done ) {
				if ( empty( $u['body'] ) || in_array( $u['ctx'], array( 'title', 'option', 'optgroup' ), true ) ) {
					return $fragment; // Not wrappable: listed in the sidebar only.
				}
				return '<tdp-t data-tdp="' . $u['hash'] . '"' . ( $done ? '' : ' data-tdp-missing="1"' ) . '>' . $fragment . '</tdp-t>';
			};
		}
		$out = $doc->render( $tr, $tag_cb, $wrap );
		$out = self::translate_jsonld( $out, $lang, $router, $review );
		if ( $this->settings->get( 'mt_notice' ) && ! $editor ) {
			$machine = 0;
			foreach ( $tr as $h => $unused ) {
				if ( isset( $found[ $h ] ) && TraduPress_Store::MACHINE === (int) $found[ $h ]['status'] ) {
					$machine++;
				}
			}
			if ( $machine ) {
				$out = self::add_mt_notice( $out, $lang );
			}
		}

		if ( $editor ) {
			$out = TraduPress_Editor::inject( $out, $doc, $found, $tr, $lang );
		}
		$ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! headers_sent() ) {
			$state = ! $cacheable ? 'no-cache' : ( $queries ? 'cache-miss' : 'cache-hit' );
			header( 'X-TraduPress: ' . $state . '; ' . $ms . 'ms; ' . count( $doc->units ) . ' segments; ' . $queries . ' queries' );
		}
		if ( $cacheable && $dirty ) {
			// Every saved translation bumps the generation, so a stale map is never read.
			$this->write_map( $file, $map );
		}
		return $out;
	}

	const MT_NOTICE = 'Parts of this page were translated automatically.';

	/**
	 * Small, accessible "translated automatically" note (Google recommends disclosing
	 * automated content). Its own text is translated like any other string.
	 */
	public static function add_mt_notice( $html, $lang ) {
		$store = tradupress()->store;
		$h     = TraduPress_Html::hash( self::MT_NOTICE );
		$f     = $store->lookup( array( $h ), $lang );
		$text  = isset( $f[ $h ] ) && null !== $f[ $h ]['translation'] ? TraduPress_Html::plain( $f[ $h ]['translation'] ) : null;
		if ( null === $text ) {
			$ids = $store->ensure( array( $h => self::MT_NOTICE ) );
			if ( ! TraduPress_Compat::is_bot() ) {
				tradupress()->queue->enqueue_missing( $ids );
			}
			$text = self::MT_NOTICE;
		}
		$note = '<p class="tdp-mt-notice" role="note" data-tdp-skip style="margin:1em auto;max-width:72ch;padding:.5em .8em;font-size:.85em;opacity:.8;border-left:3px solid currentColor">'
			. esc_html( $text ) . ' <a href="' . esc_url( tradupress()->router->original_url() ) . '" hreflang="' . esc_attr( TraduPress_Languages::tag( tradupress()->settings->default_lang() ) ) . '" data-tdp-keep>' . esc_html( TraduPress_Languages::name( tradupress()->settings->default_lang(), true ) ) . '</a></p>';
		$pos  = strripos( $html, '</body>' );
		return false === $pos ? $html : substr( $html, 0, $pos ) . $note . substr( $html, $pos );
	}

	/** Must machine translations be approved before visitors see them? */
	public static function review_required( $lang ) {
		$s = tradupress()->settings;
		if ( ! $s->get( 'require_review' ) ) {
			return false;
		}
		$langs = (array) $s->get( 'review_langs' );
		return empty( $langs ) || in_array( $lang, $langs, true );
	}

	/** JSON keys whose values are human-readable text in schema.org data. */
	const JSONLD_TEXT = array( 'name', 'headline', 'alternativeHeadline', 'description', 'text', 'caption', 'alternateName', 'articleSection', 'keywords', 'slogan', 'disambiguatingDescription', 'reviewBody', 'acceptedAnswer' );

	/** JSON keys whose values are URLs to localize. */
	const JSONLD_URL = array( 'url', '@id', 'item', 'mainEntityOfPage', 'target', 'urlTemplate' );

	/**
	 * Translate schema.org JSON-LD (Yoast, Rank Math, WooCommerce…): text values via the
	 * existing translations (lookup only), URLs localized, inLanguage set.
	 */
	public static function translate_jsonld( $html, $lang, TraduPress_Router $router, $review = false ) {
		if ( false === stripos( $html, 'application/ld+json' ) ) {
			return $html;
		}
		return preg_replace_callback(
			'#(<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>)(.*?)(</script>)#is',
			static function ( $m ) use ( $lang, $router, $review ) {
				$data = json_decode( trim( $m[2] ), true );
				if ( ! is_array( $data ) ) {
					return $m[0];
				}
				$texts = array();
				array_walk_recursive(
					$data,
					static function ( $v, $k ) use ( &$texts ) {
						if ( is_string( $v ) && in_array( $k, TraduPress_Translator::JSONLD_TEXT, true ) ) {
							$n = TraduPress_Html::normalize_ws( html_entity_decode( wp_strip_all_tags( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
							if ( TraduPress_Html::has_letters( $n ) ) {
								$texts[ TraduPress_Html::hash( $n ) ] = $n;
							}
						}
					}
				);
				$found = $texts ? tradupress()->store->lookup( array_keys( $texts ), $lang ) : array();
				$walk  = static function ( &$node ) use ( &$walk, $found, $lang, $router, $review ) {
					foreach ( $node as $k => &$v ) {
						if ( is_array( $v ) ) {
							$walk( $v );
						} elseif ( is_string( $v ) ) {
							if ( in_array( $k, TraduPress_Translator::JSONLD_URL, true ) ) {
								$v = $router->localize_url( $v, $lang );
							} elseif ( 'inLanguage' === $k ) {
								$v = TraduPress_Languages::tag( $lang );
							} elseif ( in_array( $k, TraduPress_Translator::JSONLD_TEXT, true ) ) {
								$h = TraduPress_Html::hash( TraduPress_Html::normalize_ws( html_entity_decode( wp_strip_all_tags( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
								if ( isset( $found[ $h ] ) && null !== $found[ $h ]['translation'] && ! ( $review && TraduPress_Store::MACHINE === (int) $found[ $h ]['status'] ) ) {
									$v = TraduPress_Html::plain( $found[ $h ]['translation'] );
								}
							}
						}
					}
				};
				$walk( $data );
				$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
				return $json ? $m[1] . $json . $m[3] : $m[0];
			},
			$html
		);
	}


	/**
	 * Rewrite URLs / language attributes inside a tag.
	 */
	public static function rewrite_tag( $tag, $name, $lang, TraduPress_Router $router ) {
		switch ( $name ) {
			case 'a':
			case 'area':
				if ( false === stripos( $tag, 'href' ) || false !== stripos( $tag, 'hreflang' ) || false !== stripos( $tag, 'data-tdp-keep' ) || false !== stripos( $tag, 'data-no-translation' ) ) {
					return $tag;
				}
				return self::rewrite_attr( $tag, 'href', $lang, $router );
			case 'img':
				return false !== strpos( $tag, 'wp-image-' ) ? TraduPress_Media::swap_img( $tag, $lang ) : $tag;
			case 'form':
				return false !== stripos( $tag, 'action' ) ? self::rewrite_attr( $tag, 'action', $lang, $router ) : $tag;
			case 'link':
				if ( preg_match( '/\srel\s*=\s*["\']?(?:canonical|next|prev|prefetch|prerender)\b/i', $tag ) && false === stripos( $tag, 'hreflang' ) ) {
					return self::rewrite_attr( $tag, 'href', $lang, $router );
				}
				return $tag;
			case 'meta':
				if ( preg_match( '/property\s*=\s*["\']og:url["\']/i', $tag ) ) {
					return self::rewrite_attr( $tag, 'content', $lang, $router );
				}
				if ( preg_match( '/property\s*=\s*["\']og:locale["\']/i', $tag ) ) {
					return TraduPress_Html::set_attr( $tag, 'content', TraduPress_Languages::locale( $lang ) );
				}
				return $tag;
			case 'html':
				if ( tradupress()->settings->get( 'html_lang' ) ) {
					$tag = TraduPress_Html::set_attr( $tag, 'lang', TraduPress_Languages::tag( $lang ) );
					if ( TraduPress_Languages::is_rtl( $lang ) ) {
						$tag = TraduPress_Html::set_attr( $tag, 'dir', 'rtl' );
					}
				}
				return $tag;
		}
		return $tag;
	}

	private static function rewrite_attr( $tag, $attr, $lang, TraduPress_Router $router ) {
		$a = TraduPress_Html::attrs( $tag );
		if ( ! isset( $a[ $attr ] ) || '' === $a[ $attr ] ) {
			return $tag;
		}
		$new = $router->localize_url( $a[ $attr ], $lang );
		return $new === $a[ $attr ] ? $tag : TraduPress_Html::set_attr( $tag, $attr, $new );
	}

	/** Remove the page cache of the current site. */
	public static function flush_cache() {
		self::remove_dir( self::cache_dir() );
		delete_option( 'tradupress_cache_n' );
	}

	/** Folders directly inside $dir (full paths with a trailing slash). */
	private static function subdirs( $dir ) {
		$out   = array();
		$names = is_dir( $dir ) ? scandir( $dir ) : false;
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( '.' !== $name && '..' !== $name && is_dir( $dir . $name ) ) {
				$out[] = $dir . $name . '/';
			}
		}
		return $out;
	}

	/**
	 * Delete cache files in $dir and below, and the folders that are empty afterwards.
	 * Nothing outside the plugin's own uploads folder is ever touched.
	 *
	 * @param string $dir     Folder inside uploads/tradu/.
	 * @param int    $max_age Only delete files not modified for this many seconds (0 = all files).
	 * @param bool   $self    Also remove $dir itself when it ends up empty.
	 * @return int Number of files left in place.
	 */
	private static function remove_dir( $dir, $max_age = 0, $self = true ) {
		$root = self::data_dir();
		$kept = 0;
		if ( '' === $root || '' === (string) $dir || ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( trailingslashit( $dir ) ), wp_normalize_path( $root ) ) ) {
			return $kept;
		}
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				if ( $f->isDir() ) {
					self::drop_dir( $f->getPathname() );
				} elseif ( ! $max_age || time() - $f->getMTime() > $max_age ) {
					wp_delete_file( $f->getPathname() );
				} else {
					$kept++;
				}
			}
		} catch ( Exception $e ) {
			return $kept; // An unreadable folder: left for the next clean-up.
		}
		if ( $self ) {
			self::drop_dir( $dir );
		}
		return $kept;
	}

	/** Remove a cache folder if it is empty. */
	private static function drop_dir( $dir ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- rmdir() only removes an empty folder; one that still has files (a request is writing to it) is left for the next clean-up. These folders were created by PHP while serving a page, so WP_Filesystem (which may need FTP credentials) is not used.
		@rmdir( $dir );
	}

	/**
	 * Remove the cache folders of earlier generations (every minute, with the background
	 * queue). Once a translation changes nothing reads them any more, and on a site that is
	 * being translated they would pile up until the daily clean-up. Generations only grow, so
	 * a folder a request has just created for a newer one is never touched.
	 */
	public static function drop_old_generations() {
		$store = tradupress()->store;
		foreach ( self::subdirs( self::cache_dir() ) as $langdir ) {
			$keep = (int) $store->gen( basename( $langdir ) );
			foreach ( self::subdirs( $langdir ) as $gendir ) {
				if ( (int) basename( $gendir ) < $keep ) {
					self::remove_dir( $gendir );
				}
			}
		}
	}

	/** Delete stale cache files of the current site (daily). */
	public static function gc_cache() {
		$store = tradupress()->store;
		$count = array();
		foreach ( self::subdirs( self::cache_dir() ) as $langdir ) {
			$lang = basename( $langdir );
			$keep = (string) $store->gen( $lang );
			foreach ( self::subdirs( $langdir ) as $gendir ) {
				if ( basename( $gendir ) !== $keep ) {
					self::remove_dir( $gendir ); // An old generation: nothing reads it any more.
				} else {
					// Maps unused for a day (they expire anyway). The file counter of write_map()
					// follows what is really left on disk.
					$count[ $lang ] = array( $keep, self::remove_dir( $gendir, DAY_IN_SECONDS, false ) );
				}
			}
		}
		update_option( 'tradupress_cache_n', $count, false );
	}

	/**
	 * Versions before 0.1.4 kept this cache in the "cache/tradupress" folder of the content
	 * directory, shared by all sites of a network. Remove what they left there (run once, from
	 * TraduPress_Installer::maybe_upgrade_data()).
	 */
	public static function remove_legacy_cache() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( ! WP_Filesystem() ) {
				return;
			}
		}
		if ( ! is_object( $wp_filesystem ) ) {
			return;
		}
		$content = $wp_filesystem->wp_content_dir();
		if ( $content && $wp_filesystem->is_dir( $content . 'cache/tradupress' ) ) {
			$wp_filesystem->delete( $content . 'cache/tradupress', true );
		}
	}
}
