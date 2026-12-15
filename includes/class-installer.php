<?php
/**
 * Schema + safe upgrades.
 *
 * Rules learned from other plugins' broken updates:
 *  - Migrations never run on front-end requests (no stuck pages, no 504s for visitors).
 *  - Each step is idempotent and small; a lock prevents two runs at once.
 *  - If a step fails the error is stored and shown to the admin; the site keeps working
 *    in passthrough mode (untranslated) instead of crashing.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Installer {

	const OPT_VERSION = 'tradupress_db_version';
	const OPT_ERROR   = 'tradupress_db_error';

	public static function tables() {
		global $wpdb;
		$p = $wpdb->prefix . 'tradupress_';
		return array(
			'strings'      => $p . 'strings',
			'translations' => $p . 'translations',
			'usage'        => $p . 'usage',
			'pages'        => $p . 'pages',
			'slugs'        => $p . 'slugs',
			'queue'        => $p . 'queue',
			'ledger'       => $p . 'ledger',
		);
	}

	public static function table( $name ) {
		$t = self::tables();
		return $t[ $name ];
	}

	/**
	 * A site of a network is being deleted: its translation tables are dropped with it.
	 *
	 * @param string[] $tables  Tables WordPress is about to drop.
	 * @param int      $site_id The site being deleted.
	 * @return string[]
	 */
	public static function site_tables( $tables, $site_id = 0 ) {
		global $wpdb;
		$tables = (array) $tables;
		if ( (int) $site_id <= 0 ) {
			return $tables; // No site given: its prefix is not known (0 would mean the main site).
		}
		$prefix = $wpdb->get_blog_prefix( (int) $site_id ) . 'tradupress_';
		foreach ( array_keys( self::tables() ) as $name ) {
			$tables[] = $prefix . $name;
		}
		return $tables;
	}

	/**
	 * A site of a network was deleted: the user options the plugin kept for that site go too.
	 *
	 * @param WP_Site $site The deleted site.
	 */
	public static function site_deleted( $site ) {
		global $wpdb;
		if ( ! is_object( $site ) || empty( $site->id ) ) {
			return;
		}
		foreach ( array( 'tradupress_langs', 'tradupress_lang' ) as $name ) {
			delete_metadata( 'user', 0, $wpdb->get_blog_prefix( (int) $site->id ) . $name, '', true );
		}
	}

	public static function activate() {
		$fresh = false === get_option( self::OPT_VERSION );
		self::maybe_upgrade( true );
		if ( $fresh && self::is_ready() ) {
			// A new install has nothing from older versions to clean up.
			add_option( 'tradupress_data_version', self::DATA_VERSION, '', false );
		}
		TraduPress_Roles::ensure( true );
		if ( ! wp_next_scheduled( 'tradupress_cron' ) ) {
			wp_schedule_event( time() + 60, 'tradupress_minute', 'tradupress_cron' );
		}
		if ( ! wp_next_scheduled( 'tradupress_daily' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'tradupress_daily' );
		}
		update_option( 'tradupress_flush_rewrite', 1 );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'tradupress_cron' );
		wp_clear_scheduled_hook( 'tradupress_daily' );
		wp_clear_scheduled_hook( 'tradupress_kick' );
	}

	public static function is_ready() {
		return (int) get_option( self::OPT_VERSION, 0 ) >= TRADUPRESS_DB_VERSION;
	}

	/** Data steps that never block the site (no schema change, idempotent). */
	const DATA_VERSION = 2;

	/**
	 * Run pending data steps (admin / cron / CLI). Unlike schema steps they leave the site translated.
	 * 1: purge e-mail strings stored before customer data was masked (compat-lab TP-4).
	 * 2: remove the page cache folder used before 0.1.4 (the cache now lives in uploads/tradu/).
	 */
	public static function maybe_upgrade_data() {
		$done = (int) get_option( 'tradupress_data_version', 0 );
		if ( ! self::is_ready() || $done >= self::DATA_VERSION ) {
			return;
		}
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		if ( $done < 1 ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE kind = %s', self::table( 'strings' ), 'email' ) ) );
			if ( $ids ) {
				tradupress()->store->delete_strings( $ids );
				TraduPress_Log::info( sprintf( 'Privacy clean-up: removed %d e-mail strings that may have contained customer data.', count( $ids ) ) );
			}
		}
		// Marked as done before the folder clean-up: it is best effort and never repeated on every request.
		update_option( 'tradupress_data_version', self::DATA_VERSION, false );
		if ( $done < 2 ) {
			TraduPress_Translator::remove_legacy_cache();
		}
	}

	public static function notice_not_ready() {
		if ( self::is_ready() || ! current_user_can( 'manage_options' ) ) {
			return; // Ready by now (the update ran earlier in this request), or not for this user.
		}
		// Only on the Dashboard, the Plugins screen and this plugin's own screens.
		$screen = get_current_screen();
		$id     = $screen ? (string) $screen->id : '';
		if ( ! in_array( $id, array( 'dashboard', 'plugins' ), true ) && false === strpos( $id, 'tradupress' ) ) {
			return;
		}
		$err = get_option( self::OPT_ERROR );
		echo '<div class="notice notice-warning"><p><strong>Tradu:</strong> ';
		if ( $err ) {
			echo esc_html__( 'The database update could not finish. Your site is safe and shown untranslated until it does.', 'tradu' );
			echo ' <code>' . esc_html( $err ) . '</code> ';
			echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tradupress_retry_upgrade' ), 'tradupress_retry_upgrade' ) ) . '">' . esc_html__( 'Retry', 'tradu' ) . '</a>';
		} else {
			esc_html_e( 'Finishing the database update in the background. Your site is shown untranslated meanwhile.', 'tradu' );
		}
		echo '</p></div>';
	}

	/**
	 * Run pending schema steps (admin / cron / CLI / activation only).
	 *
	 * @param bool $force Run even when called on the front end (activation).
	 */
	public static function maybe_upgrade( $force = false ) {
		if ( self::is_ready() ) {
			return true;
		}
		if ( ! $force && ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		// Lock (atomic: add_option fails if it exists).
		$lock = get_option( 'tradupress_upgrade_lock' );
		if ( $lock && ( time() - (int) $lock ) < 300 ) {
			return false;
		}
		delete_option( 'tradupress_upgrade_lock' );
		if ( ! add_option( 'tradupress_upgrade_lock', time(), '', 'no' ) ) {
			return false;
		}
		try {
			do_action( 'tradupress_before_migration' ); // Tests can throw here to simulate a failing update.
			self::create_tables();
			update_option( self::OPT_VERSION, TRADUPRESS_DB_VERSION, true );
			delete_option( self::OPT_ERROR );
			$ok = true;
		} catch ( Throwable $e ) {
			update_option( self::OPT_ERROR, $e->getMessage(), false );
			$ok = false;
		}
		delete_option( 'tradupress_upgrade_lock' );
		return $ok;
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = self::tables();

		$sql = array();

		// One row per unique source segment (deduplicated site-wide: a string is translated once).
		$sql[] = "CREATE TABLE {$t['strings']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			hash char(32) NOT NULL,
			source longtext NOT NULL,
			kind varchar(10) NOT NULL DEFAULT 'text',
			words int(10) unsigned NOT NULL DEFAULT 0,
			chars int(10) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL,
			last_seen datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hash (hash),
			KEY last_seen (last_seen)
		) $c;";

		// status: 1 = machine, 2 = fuzzy (carried over from an edited source, needs review), 3 = reviewed/human.
		$sql[] = "CREATE TABLE {$t['translations']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			string_id bigint(20) unsigned NOT NULL,
			lang varchar(12) NOT NULL,
			translation longtext NOT NULL,
			status tinyint(3) unsigned NOT NULL DEFAULT 1,
			engine varchar(30) NOT NULL DEFAULT '',
			updated datetime NOT NULL,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY string_lang (string_id,lang),
			KEY lang_status (lang,status)
		) $c;";

		// Which strings appear on which page: lets translations follow a sentence after it is edited.
		$sql[] = "CREATE TABLE {$t['usage']} (
			page_key char(32) NOT NULL,
			string_id bigint(20) unsigned NOT NULL,
			last_seen datetime NOT NULL,
			PRIMARY KEY  (page_key,string_id),
			KEY string_id (string_id)
		) $c;";

		$sql[] = "CREATE TABLE {$t['pages']} (
			page_key char(32) NOT NULL,
			url varchar(500) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			fingerprint char(32) NOT NULL DEFAULT '',
			updated datetime NOT NULL,
			PRIMARY KEY  (page_key),
			KEY post_id (post_id)
		) $c;";

		// Translated slugs, with history so old URLs 301 to the new one.
		$sql[] = "CREATE TABLE {$t['slugs']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(20) NOT NULL DEFAULT 'post',
			object_id bigint(20) unsigned NOT NULL,
			original varchar(200) NOT NULL,
			lang varchar(12) NOT NULL,
			slug varchar(200) NOT NULL,
			is_current tinyint(1) NOT NULL DEFAULT 1,
			source varchar(10) NOT NULL DEFAULT 'auto',
			created datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY lang_slug (lang,slug(100)),
			KEY lang_original (lang,original(100)),
			KEY object (object_type,object_id,lang)
		) $c;";

		$sql[] = "CREATE TABLE {$t['queue']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			string_id bigint(20) unsigned NOT NULL,
			lang varchar(12) NOT NULL,
			prev_string_id bigint(20) unsigned NOT NULL DEFAULT 0,
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			state varchar(10) NOT NULL DEFAULT 'pending',
			priority tinyint(3) unsigned NOT NULL DEFAULT 0,
			last_error varchar(255) NOT NULL DEFAULT '',
			created datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY string_lang (string_id,lang),
			KEY state (state),
			KEY next_up (state,priority,lang)
		) $c;";

		// Every paid API call, so spending is visible and capped.
		$sql[] = "CREATE TABLE {$t['ledger']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			engine varchar(30) NOT NULL,
			lang varchar(12) NOT NULL,
			chars int(10) unsigned NOT NULL DEFAULT 0,
			items int(10) unsigned NOT NULL DEFAULT 0,
			batch_hash char(32) NOT NULL DEFAULT '',
			ok tinyint(1) NOT NULL DEFAULT 1,
			created datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY created (created),
			KEY batch_hash (batch_hash)
		) $c;";

		foreach ( $sql as $q ) {
			dbDelta( $q ); // Creates/updates the plugin's own tables (activation / admin upgrade only).
		}
		foreach ( $t as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checks that a table of the plugin exists.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) !== $name ) {
				throw new RuntimeException( esc_html( 'Database table missing after setup: ' . $name . ' (' . $wpdb->last_error . ')' ) );
			}
		}
	}
}
