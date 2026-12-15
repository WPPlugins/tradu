<?php
/**
 * Whole-response output filtering.
 *
 * HTML pages go through WordPress's own template enhancement output buffer
 * (WordPress 6.9+). Older WordPress versions, and non-HTML responses such as XML
 * sitemaps, use a buffer of our own that is always closed explicitly on shutdown.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

/**
 * Output buffer helper.
 */
class TraduPress_Buffer {

	/** @var int[] Buffer levels this class opened, innermost last. */
	private static $levels = array();

	/**
	 * Filter the final HTML of the page.
	 *
	 * @param callable $callback Receives the HTML, returns the filtered HTML.
	 */
	public static function html( callable $callback ) {
		if ( function_exists( 'wp_start_template_enhancement_output_buffer' ) ) {
			add_filter(
				'wp_template_enhancement_output_buffer',
				static function ( $html ) use ( $callback ) {
					return (string) call_user_func( $callback, (string) $html );
				}
			);
			return;
		}
		self::open( $callback );
	}

	/**
	 * Open a buffer that is closed by self::close() on shutdown.
	 *
	 * @param callable $callback Output callback.
	 */
	public static function open( callable $callback ) {
		if ( ! ob_start( $callback ) ) {
			return;
		}
		self::$levels[] = ob_get_level();
		if ( 1 === count( self::$levels ) ) {
			// Before WordPress's own wp_ob_end_flush_all() (priority 1).
			add_action( 'shutdown', array( __CLASS__, 'close' ), 0 );
		}
	}

	/** Close every buffer opened by self::open(), innermost first. */
	public static function close() {
		while ( self::$levels ) {
			$level = array_pop( self::$levels );
			while ( ob_get_level() >= $level && ob_get_level() > 0 ) {
				if ( ! ob_end_flush() ) {
					return;
				}
			}
		}
	}
}
