<?php
/**
 * Spending control for machine translation.
 *
 *  - Hard monthly and daily character caps (checked BEFORE every call).
 *  - Every call is written to a ledger: what was sent, how many characters, which engine.
 *  - The same batch is never sent twice (duplicate-call protection).
 *  - Characters are counted exactly as sent (text + placeholders), so the number on
 *    the screen matches the engine's bill, not an estimate.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Budget {

	private static function table() {
		return TraduPress_Installer::table( 'ledger' );
	}

	public static function used_since( $mysql_gmt ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(chars),0) FROM %i WHERE created >= %s AND ok = 1', self::table(), $mysql_gmt ) );
	}

	public static function month_used() {
		return self::used_since( gmdate( 'Y-m-01 00:00:00' ) );
	}

	public static function day_used() {
		return self::used_since( gmdate( 'Y-m-d 00:00:00' ) );
	}

	/**
	 * @return true|WP_Error
	 */
	public static function can_spend( $chars ) {
		$s     = tradupress()->settings;
		$month = (int) $s->get( 'monthly_char_limit' );
		$day   = (int) $s->get( 'daily_char_limit' );
		if ( $month > 0 && self::month_used() + $chars > $month ) {
			return new WP_Error( 'tradupress_budget_month', sprintf( /* translators: %s: limit */ __( 'Monthly limit of %s characters reached. Raise it in Settings → Automatic translation.', 'tradu' ), number_format_i18n( $month ) ) );
		}
		if ( $day > 0 && self::day_used() + $chars > $day ) {
			return new WP_Error( 'tradupress_budget_day', sprintf( /* translators: %s: limit */ __( 'Daily limit of %s characters reached.', 'tradu' ), number_format_i18n( $day ) ) );
		}
		return true;
	}

	public static function is_duplicate( $batch_hash ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE batch_hash = %s AND ok = 1 AND created >= %s LIMIT 1', self::table(), $batch_hash, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	}

	public static function record( $engine, $lang, $chars, $items, $batch_hash, $ok ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->insert(
			self::table(),
			array(
				'engine'     => $engine,
				'lang'       => $lang,
				'chars'      => $chars,
				'items'      => $items,
				'batch_hash' => $batch_hash,
				'ok'         => $ok ? 1 : 0,
				'created'    => current_time( 'mysql', true ),
			)
		);
	}

	/** Per-month totals for the last N months. */
	public static function history( $months = 6 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(created,'%%Y-%%m') AS month, engine, SUM(chars) AS chars, SUM(items) AS items, COUNT(*) AS calls FROM %i WHERE ok = 1 AND created >= %s GROUP BY month, engine ORDER BY month DESC", self::table(), gmdate( 'Y-m-01', strtotime( '-' . (int) $months . ' months' ) ) ), ARRAY_A );
	}
}
