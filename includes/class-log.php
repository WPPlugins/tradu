<?php
/**
 * Small error log shown on the Health screen (last 50 entries) - transparent diagnostics.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Log {

	const OPTION = 'tradupress_log';

	public static function error( $msg ) {
		self::add( 'error', $msg );
	}

	public static function info( $msg ) {
		self::add( 'info', $msg );
	}

	public static function add( $level, $msg ) {
		$log = get_option( self::OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'  => time(),
				'level' => $level,
				'msg'   => substr( (string) $msg, 0, 500 ),
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, 50 ), false );
	}

	public static function all() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function clear() {
		delete_option( self::OPTION );
	}
}
