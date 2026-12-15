<?php
/**
 * Server-driven pacing for Tradu Cloud (contract: cloud/PACING.md).
 *
 * After every answer the Cloud says, in "pacing", how long this site must wait before its next
 * bulk request (next_after) and before an interactive one (next_after_interactive, usually 0).
 * The service can therefore slow every site down under load without a plugin update. The
 * plugin keeps no fixed timer of its own, except a 30 s fallback for bulk work when an answer
 * carries no pacing at all (an older server).
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Pacing {

	const OPTION = 'tradupress_pacing';

	/** Wait between bulk requests when an answer has no "pacing" object. */
	const DEFAULT_BULK_GAP = 30;

	/** Interactive requests larger than this count as bulk on the server (it may say otherwise). */
	const DEFAULT_INTERACTIVE_MAX_WORDS = 300;

	/** Never wait longer than this for one request (a misbehaving answer cannot stall a site). */
	const MAX_GAP = 6 * HOUR_IN_SECONDS;

	public static function get() {
		$p = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $p ) ? $p : array(),
			array(
				'lane'                  => '',
				'next_bulk_at'          => 0,
				'next_interactive_at'   => 0,
				'gap'                   => self::DEFAULT_BULK_GAP,
				'interactive_max_words' => self::DEFAULT_INTERACTIVE_MAX_WORDS,
				'daily_used'            => 0,
				'daily_cap'             => 0,
				'daily_resets_at'       => 0,
				'queue_wait_ms'         => 0,
			)
		);
	}

	private static function clamp( $s ) {
		return max( 0, min( self::MAX_GAP, (int) $s ) );
	}

	/**
	 * Remember the pacing from a 200 answer.
	 *
	 * @param array|null $data Decoded answer.
	 * @param bool       $bulk Whether the request was bulk work.
	 */
	public static function note( $data, $bulk ) {
		$p  = self::get();
		$pc = is_array( $data ) && isset( $data['pacing'] ) && is_array( $data['pacing'] ) ? $data['pacing'] : null;
		if ( null === $pc ) {
			if ( $bulk ) {
				$p['next_bulk_at'] = time() + self::DEFAULT_BULK_GAP;
				$p['gap']          = self::DEFAULT_BULK_GAP;
			}
			update_option( self::OPTION, $p, false );
			return;
		}
		$p['lane']                = isset( $pc['lane'] ) ? sanitize_key( (string) $pc['lane'] ) : '';
		$gap                      = isset( $pc['next_after'] ) ? self::clamp( $pc['next_after'] ) : ( $bulk ? self::DEFAULT_BULK_GAP : 0 );
		$p['next_bulk_at']        = time() + $gap;
		$p['gap']                 = $gap;
		$p['next_interactive_at'] = time() + ( isset( $pc['next_after_interactive'] ) ? self::clamp( $pc['next_after_interactive'] ) : 0 );
		if ( isset( $pc['interactive_max_words'] ) && (int) $pc['interactive_max_words'] > 0 ) {
			$p['interactive_max_words'] = (int) $pc['interactive_max_words'];
		}
		self::note_daily( $p, $pc );
		$p['queue_wait_ms'] = isset( $pc['queue_wait_ms'] ) ? (int) $pc['queue_wait_ms'] : 0;
		update_option( self::OPTION, $p, false );
	}

	/** Daily share figures (from an answer's pacing, a 429 daily_cap, or /status). */
	public static function note_daily_from( array $src ) {
		$p = self::get();
		self::note_daily( $p, $src );
		update_option( self::OPTION, $p, false );
	}

	private static function note_daily( array &$p, array $src ) {
		if ( isset( $src['daily_words_used'] ) ) {
			$p['daily_used'] = (int) $src['daily_words_used'];
		}
		if ( isset( $src['daily_words_cap'] ) ) {
			$p['daily_cap'] = (int) $src['daily_words_cap'];
		}
		if ( ! empty( $src['daily_resets_at'] ) ) {
			$t                    = strtotime( (string) $src['daily_resets_at'] );
			$p['daily_resets_at'] = $t ? $t : 0;
		}
	}

	/** Seconds until the next request of this kind may go (0 = now). */
	public static function wait( $interactive = false ) {
		$p = self::get();
		return max( 0, (int) ( $interactive ? $p['next_interactive_at'] : $p['next_bulk_at'] ) - time() );
	}

	/** Interactive requests are only fast up to this many words; bigger ones are bulk. */
	public static function interactive_max_words() {
		$p = self::get();
		return max( 1, (int) $p['interactive_max_words'] );
	}

	/** Push the next request back (a 429 paced / engine_busy / daily_cap told us how long). */
	public static function hold( $seconds, $interactive = false ) {
		$p = self::get();
		$k = $interactive ? 'next_interactive_at' : 'next_bulk_at';
		$p[ $k ] = max( (int) $p[ $k ], time() + self::clamp( $seconds ) );
		update_option( self::OPTION, $p, false );
	}

	/**
	 * The Cloud's estimate for N words still to translate (GET /status?pending_words=N),
	 * cached for a minute so the progress panel's polling does not call the service each time.
	 *
	 * @return array|null { estimated_seconds, estimated_finish_at, your_words_per_hour, ... }
	 */
	public static function server_estimate( $pending_words ) {
		$pending_words = max( 0, (int) $pending_words );
		$key           = 'tradupress_cloud_eta';
		$c             = get_transient( $key );
		if ( is_array( $c ) && isset( $c['pending_words'] ) && abs( (int) $c['pending_words'] - $pending_words ) <= max( 50, $pending_words / 20 ) ) {
			return $c;
		}
		$engine = TraduPress_Engines::get();
		if ( ! $engine instanceof TraduPress_Engine_Cloud || ! $engine->ready() ) {
			return null;
		}
		$st = $engine->status( true, $pending_words );
		if ( is_wp_error( $st ) || empty( $st['pacing'] ) || ! is_array( $st['pacing'] ) ) {
			return null;
		}
		self::note_daily_from( $st['pacing'] );
		$out = $st['pacing'] + array( 'pending_words' => $pending_words );
		set_transient( $key, $out, MINUTE_IN_SECONDS );
		return $out;
	}

	public static function reset() {
		delete_option( self::OPTION );
		delete_transient( 'tradupress_cloud_eta' );
	}
}
