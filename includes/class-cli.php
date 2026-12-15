<?php
/**
 * WP-CLI: wp tradupress <command>
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage Tradu translations from the command line.
 */
class TraduPress_Cli {

	/**
	 * Show languages, string counts, queue and spending.
	 *
	 * ## EXAMPLES
	 *     wp tradupress status
	 */
	public function status( $args, $assoc ) {
		$s     = tradupress()->settings;
		$stats = tradupress()->store->stats();
		WP_CLI::log( 'Default language: ' . $s->default_lang() );
		WP_CLI::log( 'Strings: ' . $stats['strings'] . ' (' . $stats['words'] . ' words)' );
		$rows = array();
		foreach ( $s->extra_langs() as $l ) {
			$st     = isset( $stats['langs'][ $l ] ) ? $stats['langs'][ $l ] : array();
			$done   = array_sum( $st );
			$rows[] = array(
				'lang'         => $l,
				'translated'   => $done,
				'reviewed'     => isset( $st[3] ) ? $st[3] : 0,
				'machine'      => isset( $st[1] ) ? $st[1] : 0,
				'needs_review' => isset( $st[2] ) ? $st[2] : 0,
				'percent'      => $stats['strings'] ? round( 100 * $done / $stats['strings'] ) . '%' : '-',
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'lang', 'translated', 'reviewed', 'machine', 'needs_review', 'percent' ) );
		WP_CLI::log( 'Queue: ' . tradupress()->store->queue_count() . ' pending, ' . tradupress()->store->queue_count( 'failed' ) . ' failed' );
		WP_CLI::log( 'Machine translation this month: ' . TraduPress_Budget::month_used() . ' / ' . ( (int) $s->get( 'monthly_char_limit' ) ?: 'unlimited' ) . ' characters' );
	}

	/**
	 * Find all strings in published content (no page visits needed).
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Default: all public.
	 *
	 *
	 * ## EXAMPLES
	 *     wp tradupress scan
	 */
	public function scan( $args, $assoc ) {
		$types  = isset( $assoc['post_type'] ) ? explode( ',', $assoc['post_type'] ) : null;
		$offset = 0;
		$total  = 0;
		do {
			list( $posts, $n ) = TraduPress_Content_Watcher::scan( $types, 100, $offset );
			$offset           += $posts;
			$total            += $n;
			WP_CLI::log( "Scanned $offset posts…" );
		} while ( 100 === $posts );
		WP_CLI::success( "$total strings found in $offset posts. Queue: " . tradupress()->store->queue_count() );
	}

	/**
	 * Machine-translate the queue (or everything missing).
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<lang>]
	 * : Only this language.
	 *
	 * [--all]
	 * : Queue every untranslated string first.
	 *
	 * [--dry-run]
	 * : Only show how many characters would be sent.
	 *
	 *
	 * ## EXAMPLES
	 *     wp tradupress translate --lang=fr --all
	 */
	public function translate( $args, $assoc ) {
		$s     = tradupress()->settings;
		$langs = isset( $assoc['lang'] ) ? array( $assoc['lang'] ) : $s->extra_langs();
		if ( ! empty( $assoc['all'] ) ) {
			foreach ( $langs as $l ) {
				$n = tradupress()->queue->enqueue_all( $l );
				WP_CLI::log( "Queued $n strings for $l" );
			}
		}
		if ( ! empty( $assoc['dry-run'] ) ) {
			global $wpdb;
			$q = TraduPress_Installer::table( 'queue' );
			$t = TraduPress_Installer::table( 'strings' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$chars = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CHAR_LENGTH(s.source)),0) FROM %i q JOIN %i s ON s.id = q.string_id WHERE q.state = 'pending'", $q, $t ) );
			WP_CLI::success( "Would send about $chars characters." );
			return;
		}
		$total = 0;
		foreach ( $langs as $l ) {
			do {
				$r      = tradupress()->queue->process( 60, $l );
				$total += $r['translated'];
				WP_CLI::log( "$l: +{$r['translated']} ({$r['chars']} chars)" . ( $r['stopped'] ? ' — ' . $r['stopped'] : '' ) );
			} while ( $r['translated'] > 0 && ! $r['stopped'] );
			if ( $r['stopped'] && 'locked' !== $r['stopped'] ) {
				WP_CLI::warning( $r['stopped'] );
			}
		}
		WP_CLI::success( "$total strings translated." );
	}

	/**
	 * List strings.
	 *
	 * ## OPTIONS
	 *
	 * --lang=<lang>
	 * : Lang.
	 *
	 * [--status=<status>]
	 * : all|untranslated|machine|fuzzy|reviewed
	 *
	 * [--search=<text>]
	 * : Search.
	 *
	 * [--format=<format>]
	 * : table|csv|json. Default table.
	 *
	 * @subcommand strings
	 */
	public function strings( $args, $assoc ) {
		list( $rows ) = tradupress()->store->query(
			array(
				'lang'     => $assoc['lang'],
				'status'   => isset( $assoc['status'] ) ? $assoc['status'] : 'all',
				'search'   => isset( $assoc['search'] ) ? $assoc['search'] : '',
				'per_page' => 500,
			)
		);
		foreach ( $rows as &$r ) {
			$r['status'] = TraduPress_Store::status_label( null === $r['translation'] ? 0 : $r['status'] );
		}
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'id', 'source', 'translation', 'status' ) );
	}

	/**
	 * Export translations.
	 *
	 * ## OPTIONS
	 *
	 * --lang=<lang>
	 * : Lang.
	 *
	 * [--format=<format>]
	 * : xliff|po|csv. Default xliff.
	 *
	 * [--status=<status>]
	 * : Status.
	 *
	 * [--file=<file>]
	 * : Output file (default stdout).
	 */
	public function export( $args, $assoc ) {
		$out = TraduPress_Io::export( $assoc['lang'], isset( $assoc['format'] ) ? $assoc['format'] : 'xliff', isset( $assoc['status'] ) ? $assoc['status'] : 'all' );
		if ( ! empty( $assoc['file'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI only: the file the person running the command named on their own command line.
			if ( false === file_put_contents( $assoc['file'], $out ) ) {
				WP_CLI::error( 'Cannot write ' . $assoc['file'] );
			}
			WP_CLI::success( 'Written ' . $assoc['file'] );
		} else {
			WP_CLI::line( $out );
		}
	}

	/**
	 * Import an XLIFF / PO / CSV file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : File.
	 *
	 * [--lang=<lang>]
	 * : Lang.
	 *
	 * [--machine]
	 * : Import as machine translations instead of reviewed.
	 */
	public function import( $args, $assoc ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI only: a local file the person running the command named.
		$contents = is_file( $args[0] ) ? file_get_contents( $args[0] ) : false;
		if ( false === $contents ) {
			WP_CLI::error( 'Cannot read ' . $args[0] );
		}
		$res = TraduPress_Io::import( $contents, isset( $assoc['lang'] ) ? $assoc['lang'] : '', ! empty( $assoc['machine'] ) ? TraduPress_Store::MACHINE : TraduPress_Store::REVIEWED );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( "Imported {$res['imported']} into {$res['lang']} ({$res['skipped']} skipped)." );
	}

	/**
	 * Import translations from another plugin.
	 *
	 * ## OPTIONS
	 *
	 * <plugin>
	 * : translatepress|wpml|polylang
	 */
	public function migrate( $args, $assoc ) {
		$m = 'migrate_' . $args[0];
		if ( ! method_exists( 'TraduPress_Io', $m ) ) {
			WP_CLI::error( 'Unknown source. Use translatepress, wpml or polylang.' );
		}
		$r = call_user_func( array( 'TraduPress_Io', $m ) );
		foreach ( $r as $l => $n ) {
			WP_CLI::log( "$l: $n" );
		}
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Set a translation.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : String id.
	 *
	 * <lang>
	 * : Lang.
	 *
	 * <translation>
	 * : Translation.
	 */
	public function set( $args ) {
		$res = tradupress()->store->save( (int) $args[0], $args[1], $args[2], TraduPress_Store::REVIEWED, 'cli' );
		is_wp_error( $res ) ? WP_CLI::error( $res->get_error_message() ) : WP_CLI::success( 'Saved.' );
	}

	/**
	 * Cache tools.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : flush
	 */
	public function cache( $args ) {
		TraduPress_Translator::flush_cache();
		TraduPress_Slugs::flush();
		tradupress()->store->bump_gen_all();
		WP_CLI::success( 'Translated page cache flushed.' );
	}

	/**
	 * Remove strings unused for N days (default 180) and old logs.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Days.
	 */
	public function gc( $args, $assoc ) {
		$n = tradupress()->store->gc( isset( $assoc['days'] ) ? (int) $assoc['days'] : 180 );
		WP_CLI::success( "$n unused strings removed." );
	}

	/**
	 * Translate the whole site in the background (same job as the admin's "Translate whole site").
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : start | status | pause | resume | stop | tick
	 *
	 * [--langs=<langs>]
	 * : Comma-separated language codes for "start" (default: all languages).
	 *
	 * ## EXAMPLES
	 *     wp tradupress site-job start --langs=fr,de
	 *     wp tradupress site-job status
	 *
	 * @subcommand site-job
	 */
	public function site_job( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';
		switch ( $action ) {
			case 'start':
				$langs = isset( $assoc['langs'] ) ? array_filter( array_map( 'trim', explode( ',', $assoc['langs'] ) ) ) : tradupress()->settings->extra_langs();
				$r     = TraduPress_Site_Job::start( $langs );
				if ( is_wp_error( $r ) ) {
					WP_CLI::error( $r->get_error_message() );
				}
				break;
			case 'pause':
				TraduPress_Site_Job::pause();
				break;
			case 'resume':
				TraduPress_Site_Job::resume();
				break;
			case 'stop':
				TraduPress_Site_Job::stop();
				break;
			case 'tick':
				TraduPress_Site_Job::tick(); // Run one slice here (no loopback needed).
				break;
			case 'status':
				break;
			default:
				WP_CLI::error( 'Unknown action. Use start, status, pause, resume, stop or tick.' );
		}
		WP_CLI::line( wp_json_encode( TraduPress_Site_Job::progress(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}
}
