<?php
/**
 * "Translate whole site": a background job that finds every published post, page, product,
 * term and menu item, queues what is not translated yet for the chosen languages, and works the
 * queue through at the pace Tradu Cloud asks for.
 *
 * - Runs without a browser tab: it continues itself with a loopback request, and WP-Cron (or an
 *   admin page view) restarts it if a loopback is ever lost.
 * - Resumable: progress is a cursor in an option, so failures, restarts and plugin updates only
 *   pause it.
 * - Never more than one worker per site: the queue lock (TraduPress_Queue) still applies.
 * - Edits an admin is waiting for (interactive) always go first; the job is only the backlog.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Site_Job {

	const OPTION     = 'tradupress_site_job';
	const TOKEN      = 'tradupress_site_job_token';
	const TICK_LOCK  = 'tradupress_site_job_tick';
	const AJAX       = 'tradupress_site_job';
	const TICK_SECS  = 50;   // One tick's time budget (below the usual 60 s PHP / proxy limits).
	const STALLED    = 150;  // Seconds without a tick before the watchdog restarts the chain.
	const CHARS_WORD = 6;    // Characters per word, for the "about N words" estimates.

	public static function hooks() {
		add_action( 'wp_ajax_nopriv_' . self::AJAX, array( __CLASS__, 'handle_loopback' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'handle_loopback' ) );
		add_action( 'tradupress_cron', array( __CLASS__, 'watchdog' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'watchdog' ) );
	}

	/**
	 * @param bool $fresh Read the database, not this request's option cache: an admin may have
	 *                    paused or stopped the job from another request while this one works.
	 */
	public static function get( $fresh = false ) {
		if ( $fresh ) {
			wp_cache_delete( self::OPTION, 'options' );
		}
		$j = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $j ) ? $j : array(),
			array(
				'state'     => 'idle', // idle | running | paused | done
				'langs'     => array(),
				'phase'     => 'posts', // posts | terms | menus | chrome | translate
				'cursor'    => 0,
				'found'     => 0,       // Strings found while scanning (before de-duplication).
				'started'   => 0,
				'last_tick' => 0,
				'finished'  => 0,
				'scope'     => array(), // Optional: types / taxonomies / menus (ids). Empty = everything public.
				'skipped'   => array(), // Languages left out: automatic translation does not cover them yet.
			)
		);
	}

	private static function save( array $j ) {
		update_option( self::OPTION, $j, false );
	}

	/**
	 * Save a tick's progress without undoing what an admin did meanwhile: a pause or stop made
	 * from another request wins over the tick's own (older) copy of the state.
	 *
	 * @return array The job as saved.
	 */
	private static function save_progress( array $j ) {
		$now = self::get( true );
		if ( 'running' !== $now['state'] ) {
			if ( 'idle' === $now['state'] ) {
				return $now; // Stopped: the job is gone, do not bring it back.
			}
			$j['state'] = $now['state'];
		}
		self::save( $j );
		return $j;
	}

	public static function bulk_paused() {
		$j = self::get( true );
		return 'paused' === $j['state'];
	}

	/* ------------------------------------------------------------------ admin actions */

	/**
	 * @param array $scope Optional limits: 'types' (post types), 'taxonomies', 'menus' (menu ids).
	 */
	public static function start( array $langs, array $scope = array() ) {
		$valid = tradupress()->settings->extra_langs();
		$langs = array_values( array_intersect( array_map( 'sanitize_key', $langs ), $valid ) );
		if ( ! $langs ) {
			return new WP_Error( 'tradupress_job_langs', __( 'Choose at least one language.', 'tradu' ) );
		}
		$engine = TraduPress_Engines::get();
		if ( ! $engine || ! $engine->ready() ) {
			return new WP_Error( 'tradupress_no_engine', __( 'Connect Tradu Cloud first (Settings → Automatic translation).', 'tradu' ) );
		}
		$skipped = array();
		if ( $engine instanceof TraduPress_Engine_Cloud ) {
			$engine->status(); // Makes sure the list of covered languages is known.
			foreach ( $langs as $l ) {
				if ( ! TraduPress_Engine_Cloud::supports( $l ) ) {
					$skipped[] = $l;
				}
			}
			$langs = array_values( array_diff( $langs, $skipped ) );
			if ( ! $langs ) {
				return new WP_Error( 'tradupress_cloud_language', TraduPress_Engine_Cloud::unsupported_message( $skipped[0] ) );
			}
		}
		update_option( self::TOKEN, wp_generate_password( 32, false ), false );
		self::save(
			array(
				'state'     => 'running',
				'langs'     => $langs,
				'phase'     => 'posts',
				'cursor'    => 0,
				'found'     => 0,
				'started'   => time(),
				'last_tick' => 0,
				'finished'  => 0,
				'scope'     => array_intersect_key( $scope, array_flip( array( 'types', 'taxonomies', 'menus' ) ) ),
				'skipped'   => $skipped,
			)
		);
		self::dispatch();
		return self::get();
	}

	public static function pause() {
		$j = self::get();
		if ( 'running' === $j['state'] ) {
			$j['state'] = 'paused';
			self::save( $j );
		}
		return $j;
	}

	public static function resume() {
		$j = self::get();
		if ( 'paused' === $j['state'] ) {
			$j['state'] = 'running';
			self::save( $j );
			self::dispatch();
		}
		return $j;
	}

	/** Cancel: forget the job and drop its not-yet-sent backlog (translations already made stay). */
	public static function stop() {
		global $wpdb;
		$j = self::get();
		foreach ( (array) $j['langs'] as $l ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE state = 'pending' AND priority = %d AND lang = %s", TraduPress_Installer::table( 'queue' ), TraduPress_Queue::PRIORITY_BULK, $l ) );
		}
		$j['state'] = 'idle';
		self::save( $j );
		return $j;
	}

	/* ------------------------------------------------------------------ running */

	/** Start (or continue) a tick in the background with a non-blocking loopback request. */
	public static function dispatch() {
		$j = self::get();
		if ( 'running' !== $j['state'] ) {
			return false;
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'cookies'   => array(),
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own loopback filter (as in spawn_cron()).
				'body'      => array(
					'action' => self::AJAX,
					'token'  => (string) get_option( self::TOKEN, '' ),
				),
			)
		);
		return true;
	}

	public static function handle_loopback() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- authenticated by the per-job secret token instead.
		$want  = (string) get_option( self::TOKEN, '' );
		if ( '' === $want || '' === $token || ! hash_equals( $want, $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			// Room for one tick plus one slow engine request; many hosts default to 30 s.
			set_time_limit( self::TICK_SECS + 150 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- background worker request.
		}
		self::tick();
		if ( 'running' === self::get( true )['state'] ) {
			self::dispatch(); // Chain the next tick.
		}
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Restart a stalled chain (lost loopback, server restart, plugin update). Runs on every
	 * Tradu cron tick and admin page view; if loopbacks seem blocked, works a tick inline.
	 */
	public static function watchdog() {
		$j = self::get();
		if ( 'running' !== $j['state'] || time() - (int) $j['last_tick'] < self::STALLED ) {
			return;
		}
		if ( wp_doing_cron() && $j['last_tick'] && time() - (int) $j['last_tick'] > 2 * self::STALLED ) {
			self::tick(); // Loopbacks never arrive on this host: keep going from WP-Cron instead.
			return;
		}
		self::dispatch();
	}

	/** One slice of work: scan the next part of the site, then translate with the time left. */
	public static function tick() {
		$j = self::get( true );
		if ( 'running' !== $j['state'] ) {
			return $j;
		}
		$lock = (int) get_option( self::TICK_LOCK, 0 );
		if ( $lock && time() - $lock < TraduPress_Queue::LOCK_TTL ) {
			return $j; // Another tick is working.
		}
		delete_option( self::TICK_LOCK );
		if ( ! add_option( self::TICK_LOCK, time(), '', 'no' ) ) {
			return $j;
		}
		$start  = time();
		$budget = self::TICK_SECS;
		$limit  = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 ) {
			// Leave room for one engine request (up to 120 s) after the budget runs out.
			$budget = max( 10, min( $budget, $limit - 125 ) );
		}
		try {
			$j['last_tick'] = time();
			$j              = self::save_progress( $j );
			while ( 'running' === $j['state'] && 'translate' !== $j['phase'] && time() - $start < min( 20, $budget ) ) {
				$j = self::scan_step( $j );
				update_option( self::TICK_LOCK, time(), false );
				$j = self::save_progress( $j );
			}
			if ( 'running' === $j['state'] && 'translate' === $j['phase'] ) {
				$left = $budget - ( time() - $start );
				if ( $left > 5 ) {
					tradupress()->queue->process( $left, '', true );
				}
				if ( ! self::pending_rows( $j['langs'] ) ) {
					$j['state']    = 'done';
					$j['finished'] = time();
				}
			}
			$j['last_tick'] = time();
			$j              = self::save_progress( $j );
		} finally {
			delete_option( self::TICK_LOCK );
		}
		return $j;
	}

	/** Scan the next batch of the current phase; move on to the next phase when one is done. */
	private static function scan_step( array $j ) {
		$store = tradupress()->store;
		if ( 'posts' === $j['phase'] ) {
			global $wpdb;
			$types = ! empty( $j['scope']['types'] ) ? array_values( (array) $j['scope']['types'] ) : array_values( get_post_types( array( 'public' => true ) ) );
			$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %s placeholders (one per post type), all values passed to prepare().
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_status = %s AND post_type IN (' . $placeholders . ') AND ID > %d ORDER BY ID ASC LIMIT 25', array_merge( array( $wpdb->posts, 'publish' ), $types, array( (int) $j['cursor'] ) ) ) );
			if ( ! $ids ) {
				$j['phase']  = 'terms';
				$j['cursor'] = 0;
				return $j;
			}
			foreach ( $ids as $id ) {
				$p = get_post( (int) $id );
				if ( ! $p || get_post_meta( $p->ID, '_tradupress_exclude', true ) ) {
					$j['cursor'] = (int) $id;
					continue;
				}
				$src = TraduPress_Content_Watcher::sources( $p );
				$sid = $store->ensure( $src );
				TraduPress_Content_Watcher::remember_main( $p->ID, $sid );
				$store->record_page( TraduPress_Translator::page_key_for( $p->ID, '' ), get_permalink( $p ), $p->ID, '', array_values( $sid ) );
				self::enqueue( $sid, $j['langs'] );
				$j['found'] += count( $sid );
				$j['cursor'] = (int) $id;
			}
			return $j;
		}
		if ( 'terms' === $j['phase'] ) {
			$terms = get_terms(
				array(
					'taxonomy'   => ! empty( $j['scope']['taxonomies'] ) ? array_values( (array) $j['scope']['taxonomies'] ) : array_values( get_taxonomies( array( 'public' => true ) ) ),
					'hide_empty' => false,
					'number'     => 200,
					'offset'     => (int) $j['cursor'],
					'orderby'    => 'term_id',
					'order'      => 'ASC',
				)
			);
			if ( is_wp_error( $terms ) || ! $terms ) {
				$j['phase']  = 'menus';
				$j['cursor'] = 0;
				return $j;
			}
			$html = '';
			foreach ( $terms as $t ) {
				$html .= '<p>' . esc_html( $t->name ) . '</p>' . ( '' !== $t->description ? '<div>' . wpautop( esc_html( $t->description ) ) . '</div>' : '' );
			}
			$sid = $store->ensure( TraduPress_Html::extract( $html ) );
			self::enqueue( $sid, $j['langs'] );
			$j['found']  += count( $sid );
			$j['cursor'] += count( $terms );
			return $j;
		}
		if ( 'menus' === $j['phase'] ) {
			$html = '';
			$menus = isset( $j['scope']['menus'] ) ? array_filter( array_map( 'wp_get_nav_menu_object', (array) $j['scope']['menus'] ) ) : self::shown_menus();
			foreach ( $menus as $menu ) {
				foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
					$html .= '<li>' . esc_html( wp_strip_all_tags( $item->title ) ) . '</li>' . ( $item->attr_title ? '<li>' . esc_html( $item->attr_title ) . '</li>' : '' );
				}
			}
			if ( '' !== $html ) {
				$sid = $store->ensure( TraduPress_Html::extract( '<ul>' . $html . '</ul>' ) );
				self::enqueue( $sid, $j['langs'] );
				$j['found'] += count( $sid );
			}
			// A whole-site job also translates the theme's text (header, footer, widgets) that visitors
			// see on the site's pages; a job limited to some content types does not.
			$j['phase']  = empty( $j['scope'] ) ? 'chrome' : 'translate';
			$j['cursor'] = 0;
			return $j;
		}
		if ( 'chrome' === $j['phase'] ) {
			$next = 0; // Lowest last id among the languages that filled a whole batch (they have more).
			foreach ( $j['langs'] as $l ) {
				$ids = $store->untranslated_live_ids( $l, 500, (int) $j['cursor'] );
				if ( $ids ) {
					$store->enqueue( $ids, $l, array(), TraduPress_Queue::PRIORITY_BULK );
					$j['found'] += count( $ids );
					if ( 500 === count( $ids ) ) {
						$next = $next ? min( $next, max( $ids ) ) : max( $ids );
					}
				}
			}
			if ( $next ) {
				$j['cursor'] = $next;
			} else {
				$j['phase']  = 'translate';
				$j['cursor'] = 0;
			}
		}
		return $j;
	}

	/**
	 * The menus the site shows: the ones assigned to a place of the theme, and the ones used
	 * by a menu widget in a sidebar. A menu that is not shown anywhere is not collected; if a
	 * page displays it in some other way, its text is found when that page is read.
	 *
	 * @return WP_Term[]
	 */
	private static function shown_menus() {
		$ids      = array_map( 'intval', array_values( (array) get_nav_menu_locations() ) );
		$widgets  = get_option( 'widget_nav_menu', array() );
		$sidebars = get_option( 'sidebars_widgets', array() );
		foreach ( is_array( $sidebars ) ? $sidebars : array() as $sidebar => $in_sidebar ) {
			if ( ! is_array( $in_sidebar ) || 'wp_inactive_widgets' === $sidebar || 0 === strpos( (string) $sidebar, 'orphaned_widgets' ) ) {
				continue; // Not a sidebar, or widgets that are not shown.
			}
			foreach ( $in_sidebar as $widget_id ) {
				if ( is_string( $widget_id ) && 0 === strpos( $widget_id, 'nav_menu-' ) ) {
					$n = (int) substr( $widget_id, 9 );
					if ( is_array( $widgets ) && ! empty( $widgets[ $n ]['nav_menu'] ) ) {
						$ids[] = (int) $widgets[ $n ]['nav_menu'];
					}
				}
			}
		}
		return array_values( array_filter( array_map( 'wp_get_nav_menu_object', array_unique( array_filter( $ids ) ) ) ) );
	}

	/** Queue the strings (hash => id) that have no translation yet in the job's languages. */
	private static function enqueue( array $ids, array $langs ) {
		if ( ! $ids ) {
			return;
		}
		$store = tradupress()->store;
		foreach ( $langs as $l ) {
			$todo = array();
			foreach ( $store->lookup( array_keys( $ids ), $l ) as $row ) {
				if ( null === $row['translation'] ) {
					$todo[] = (int) $row['id'];
				}
			}
			if ( $todo ) {
				$store->enqueue( $todo, $l, array(), TraduPress_Queue::PRIORITY_BULK );
			}
		}
	}

	private static function pending_rows( array $langs ) {
		global $wpdb;
		if ( ! $langs ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %s placeholders (one per language), all values passed to prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s AND lang IN (' . $placeholders . ')', array_merge( array( TraduPress_Installer::table( 'queue' ), 'pending' ), $langs ) ) );
	}

	/* ------------------------------------------------------------------ progress */

	/**
	 * Everything the progress panel shows: per language words done and left, the estimated time,
	 * and why the job is waiting (if it is).
	 */
	public static function progress() {
		global $wpdb;
		$j     = self::get();
		$q     = TraduPress_Installer::table( 'queue' );
		$s     = TraduPress_Installer::table( 'strings' );
		$led   = TraduPress_Installer::table( 'ledger' );
		$since = gmdate( 'Y-m-d H:i:s', (int) $j['started'] );
		$langs = array();
		$left  = 0;
		foreach ( (array) $j['langs'] as $l ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$pend = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(CHAR_LENGTH(s.source)),0) c FROM %i q JOIN %i s ON s.id = q.string_id WHERE q.state = 'pending' AND q.lang = %s", $q, $s, $l ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$done = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(chars),0) FROM %i WHERE ok = 1 AND lang = %s AND created >= %s', $led, $l, $since ) );
			$left += (int) $pend['c'];
			$langs[ $l ] = array(
				'name'          => TraduPress_Languages::name( $l ),
				'segments_left' => (int) $pend['n'],
				'words_left'    => (int) ceil( (int) $pend['c'] / self::CHARS_WORD ),
				'words_done'    => (int) ceil( $done / self::CHARS_WORD ),
			);
		}
		$skipped = array();
		foreach ( (array) $j['skipped'] as $l ) {
			$skipped[] = TraduPress_Languages::name( $l );
		}
		foreach ( (array) $j['langs'] as $l ) {
			if ( ! TraduPress_Engine_Cloud::supports( $l ) ) {
				$skipped[] = TraduPress_Languages::name( $l ); // The Cloud stopped covering it meanwhile.
			}
		}
		return array(
			'state'    => $j['state'],
			'phase'    => $j['phase'],
			'langs'    => $langs,
			'skipped'  => array_values( array_unique( $skipped ) ),
			'found'    => (int) $j['found'],
			'started'  => (int) $j['started'],
			'finished' => (int) $j['finished'],
			'eta'      => 'running' === $j['state'] ? self::eta( $left ) : null,
			'waiting'  => self::waiting( $j ),
		);
	}

	/** Seconds left: the Cloud's estimate for the words left, else engine speed plus pacing gaps. */
	private static function eta( $chars_left ) {
		if ( ! $chars_left ) {
			return 0;
		}
		$server = TraduPress_Pacing::server_estimate( (int) ceil( $chars_left / self::CHARS_WORD ) );
		if ( is_array( $server ) && isset( $server['estimated_seconds'] ) && is_numeric( $server['estimated_seconds'] ) ) {
			return max( 0, (int) $server['estimated_seconds'] );
		}
		$engine = TraduPress_Engines::get();
		if ( ! $engine ) {
			return null;
		}
		list( , $per_req ) = $engine->batch_limits();
		$cps      = (float) get_option( 'tradupress_cloud_speed', 0 );
		$cps      = $cps > 0 ? $cps : TraduPress_Engine_Cloud::DEFAULT_CHARS_PER_SECOND;
		$requests = (int) ceil( $chars_left / max( 1, $per_req ) );
		$p        = TraduPress_Pacing::get();
		return (int) ( $chars_left / $cps + max( 0, $requests - 1 ) * (int) $p['gap'] );
	}

	/** Why the job is not translating right now: a code and a sentence for the admin. */
	private static function waiting( array $j ) {
		if ( 'paused' === $j['state'] ) {
			return array( 'code' => 'paused', 'text' => __( 'Paused. Edits you make are still translated right away.', 'tradu' ) );
		}
		if ( 'running' !== $j['state'] ) {
			return null;
		}
		$pause = TraduPress_Engine_Cloud::paused();
		if ( $pause ) {
			$map = array(
				'tradupress_cloud_quota'       => array( 'plan_allowance', __( 'Your plan\'s words for this period are used up. It continues when the allowance renews or after you add words.', 'tradu' ) ),
				'tradupress_cloud_rate'        => array( 'engine_busy', __( 'Tradu Cloud is busy; continuing in a moment.', 'tradu' ) ),
				'tradupress_cloud_auth'        => array( 'not_connected', __( 'This site is not connected to Tradu Cloud. Reconnect it in Settings → Automatic translation.', 'tradu' ) ),
				'tradupress_cloud_unavailable' => array( 'unavailable', __( 'Tradu Cloud is temporarily unavailable; continuing shortly.', 'tradu' ) ),
				'tradupress_cloud_daily'       => array( 'daily_cap', self::daily_text() ),
				'tradupress_cloud_admission'   => array( 'admission_full', __( 'No new whole-site translations can start today; it starts automatically later.', 'tradu' ) ),
			);
			$m = isset( $map[ $pause->get_error_code() ] ) ? $map[ $pause->get_error_code() ] : array( 'cloud', $pause->get_error_message() );
			return array( 'code' => $m[0], 'text' => $m[1] );
		}
		$budget = TraduPress_Budget::can_spend( 1000 );
		if ( is_wp_error( $budget ) ) {
			return 'tradupress_budget_day' === $budget->get_error_code()
				? array( 'code' => 'daily_cap', 'text' => __( 'Your daily limit is reached. It continues tomorrow.', 'tradu' ) )
				: array( 'code' => 'monthly_cap', 'text' => $budget->get_error_message() );
		}
		if ( 'translate' !== $j['phase'] ) {
			return array( 'code' => 'scanning', 'text' => __( 'Finding the content of your site…', 'tradu' ) );
		}
		$wait = TraduPress_Pacing::wait();
		if ( $wait ) {
			/* translators: %d: seconds */
			return array( 'code' => 'pacing', 'text' => sprintf( _n( 'Translating at a steady pace: next part in %d second.', 'Translating at a steady pace: next part in %d seconds.', $wait, 'tradu' ), $wait ) );
		}
		return array( 'code' => 'working', 'text' => __( 'Translating…', 'tradu' ) );
	}

	/** "Today's share is used; continues at 01:00" (the reset time in the site's time zone). */
	private static function daily_text() {
		$p = TraduPress_Pacing::get();
		if ( $p['daily_resets_at'] ) {
			/* translators: %s: time of day, e.g. "01:00" */
			return sprintf( __( 'Today\'s translation share for this site is used. It continues automatically at %s.', 'tradu' ), wp_date( get_option( 'time_format' ), (int) $p['daily_resets_at'] ) );
		}
		return __( 'Today\'s translation share for this site is used. It continues automatically tomorrow.', 'tradu' );
	}
}
