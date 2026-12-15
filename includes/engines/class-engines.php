<?php
/**
 * Engine registry. Automatic translation is provided by Tradu Cloud only.
 *
 * The list is fixed on purpose (no filter): Tradu is one free plugin, and machine
 * translation runs through the Cloud service, where usage and plans are handled.
 * Manual translation, the visual editor and every other feature work without any engine.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Engines {

	public static function classes() {
		$list = array( 'cloud' => 'TraduPress_Engine_Cloud' );
		// Offline test engine, for development only: define( 'TRADUPRESS_DEV_ENGINES', true ) in wp-config.php.
		// It is not part of the release zip.
		if ( defined( 'TRADUPRESS_DEV_ENGINES' ) && TRADUPRESS_DEV_ENGINES && class_exists( 'TraduPress_Engine_Pseudo' ) ) {
			$list['pseudo'] = 'TraduPress_Engine_Pseudo';
		}
		return $list;
	}

	/** @return TraduPress_Engine|null */
	public static function get( $id = null ) {
		$s   = tradupress()->settings;
		$id  = $id ? $id : $s->get( 'engine' );
		$map = self::classes();
		if ( ! isset( $map[ $id ] ) || ! class_exists( $map[ $id ] ) ) {
			return null;
		}
		return new $map[ $id ]( $s );
	}

	public static function labels() {
		$out = array();
		foreach ( self::classes() as $id => $class ) {
			if ( class_exists( $class ) ) {
				$e          = new $class( tradupress()->settings );
				$out[ $id ] = $e->label();
			}
		}
		return $out;
	}
}
