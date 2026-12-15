<?php
/**
 * Translator accounts (free): a "Translator" role that can only translate,
 * optionally limited to some languages (the per-site user option tradupress_langs).
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Roles {

	const CAP = 'tradupress_translate';

	public static function ensure( $force = false ) {
		if ( ! $force && get_option( 'tradupress_roles_v' ) === '1' ) {
			return;
		}
		if ( ! get_role( 'tradupress_translator' ) ) {
			add_role(
				'tradupress_translator',
				__( 'Translator', 'tradu' ),
				array(
					'read'    => true,
					self::CAP => true,
				)
			);
		}
		foreach ( array( 'administrator', 'editor' ) as $r ) {
			$role = get_role( $r );
			if ( $role && ! $role->has_cap( self::CAP ) ) {
				$role->add_cap( self::CAP );
			}
		}
		update_option( 'tradupress_roles_v', '1' );
	}

	/**
	 * Can the current user translate (into $lang, when one is given)? A language that is not
	 * one of the site's translation languages is refused for everybody, so every caller that
	 * takes the language from a request is covered by this one test.
	 *
	 * @param string|null $lang Language code, or null for "any language".
	 * @return bool
	 */
	public static function can_translate( $lang = null ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( null !== $lang && ! in_array( $lang, tradupress()->settings->extra_langs(), true ) ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( ! current_user_can( self::CAP ) ) {
			return false;
		}
		if ( null === $lang ) {
			return true;
		}
		$allowed = self::user_langs( get_current_user_id() );
		return ! $allowed || in_array( $lang, $allowed, true );
	}

	/**
	 * Languages a user may translate on the current site (none = all of them).
	 *
	 * Stored as a user option of this site, not as plain user meta: on a multisite network
	 * the users are shared by all sites, and a limit set on one site must not apply to, or
	 * be changed from, another one.
	 *
	 * @param int $user_id User.
	 * @return string[]
	 */
	public static function user_langs( $user_id ) {
		$langs = get_user_option( 'tradupress_langs', (int) $user_id );
		return is_array( $langs ) ? array_values( array_map( 'sanitize_key', $langs ) ) : array();
	}

	/**
	 * @param int      $user_id User.
	 * @param string[] $langs   Language codes (none = all languages).
	 */
	public static function set_user_langs( $user_id, array $langs ) {
		update_user_option( (int) $user_id, 'tradupress_langs', array_values( array_unique( array_map( 'sanitize_key', $langs ) ) ) );
	}

	public static function allowed_langs() {
		$all = tradupress()->settings->extra_langs();
		return array_values( array_filter( $all, array( __CLASS__, 'can_translate' ) ) );
	}
}
