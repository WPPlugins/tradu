<?php
/**
 * Glossary: brand names and fixed terms.
 *
 * Entry: term, lang ('' = all languages), translation ('' = never translate), case sensitive.
 * Tradu Cloud receives the glossary with every request. The placeholder helpers below
 * (protect / restore) remain available for engines that cannot follow instructions.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Glossary {

	const OPTION = 'tradupress_glossary';
	const BASE   = 900;

	public static function all() {
		$g = get_option( self::OPTION, array() );
		return is_array( $g ) ? $g : array();
	}

	public static function save_all( array $entries ) {
		$clean = array();
		foreach ( $entries as $e ) {
			$term = isset( $e['term'] ) ? sanitize_text_field( (string) $e['term'] ) : '';
			if ( '' === $term ) {
				continue;
			}
			$clean[] = array(
				'term'        => $term,
				'lang'        => isset( $e['lang'] ) ? sanitize_key( $e['lang'] ) : '',
				'translation' => isset( $e['translation'] ) ? sanitize_text_field( (string) $e['translation'] ) : '',
				'case'        => ! empty( $e['case'] ),
			);
		}
		update_option( self::OPTION, $clean, false );
	}

	public static function for_lang( $lang ) {
		return array_values(
			array_filter(
				self::all(),
				static function ( $e ) use ( $lang ) {
					return '' === $e['lang'] || $e['lang'] === $lang;
				}
			)
		);
	}

	/** Instructions for LLM prompts. */
	public static function prompt( $lang ) {
		$lines = array();
		foreach ( self::for_lang( $lang ) as $e ) {
			$lines[] = '' === $e['translation']
				? sprintf( '- "%s": keep exactly as is, do not translate', $e['term'] )
				: sprintf( '- "%s" → "%s"', $e['term'], $e['translation'] );
		}
		return $lines ? "Glossary (mandatory):\n" . implode( "\n", $lines ) : '';
	}

	/**
	 * Replace glossary terms by void placeholders (outside existing placeholders).
	 *
	 * @return array [ string $text, array $map placeholderNumber => replacement ]
	 */
	public static function protect( $text, $lang, &$counter = null ) {
		$entries = self::for_lang( $lang );
		$map     = array();
		if ( ! $entries ) {
			return array( $text, $map );
		}
		usort(
			$entries,
			static function ( $a, $b ) {
				return mb_strlen( $b['term'] ) - mb_strlen( $a['term'] );
			}
		);
		$n     = self::BASE;
		$parts = preg_split( '/(<\/?\d+\/?>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $p ) {
			if ( preg_match( '/^<\/?\d+\/?>$/', $p ) ) {
				continue;
			}
			foreach ( $entries as $e ) {
				$re = '/(?<![\p{L}\p{N}])' . preg_quote( $e['term'], '/' ) . '(?![\p{L}\p{N}])/u' . ( $e['case'] ? '' : 'i' );
				$p  = preg_replace_callback(
					$re,
					static function ( $m ) use ( &$n, &$map, $e ) {
						$n++;
						$map[ $n ] = '' === $e['translation'] ? $m[0] : $e['translation'];
						return '<' . $n . '/>';
					},
					$p
				);
			}
			$parts[ $i ] = $p;
		}
		return array( implode( '', $parts ), $map );
	}

	public static function restore( $text, array $map ) {
		foreach ( $map as $n => $rep ) {
			$text = str_replace( '<' . $n . '/>', $rep, $text );
		}
		return $text;
	}
}
