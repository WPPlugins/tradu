<?php
/**
 * Base class for translation engines. The release ships one engine: Tradu Cloud.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

abstract class TraduPress_Engine {

	/** @var TraduPress_Settings */
	protected $settings;

	public function __construct( TraduPress_Settings $settings ) {
		$this->settings = $settings;
	}

	abstract public function id();

	abstract public function label();

	/** Is it configured (key present)? */
	abstract public function ready();

	/**
	 * Translate items.
	 *
	 * @param array  $items list of ['text' => placeholder string, 'prev_source' => ?, 'prev_translation' => ?].
	 * @param string $from  Source language code.
	 * @param string $to    Target language code.
	 * @return string[]|WP_Error translations in the same order.
	 */
	abstract public function translate( array $items, $from, $to );

	/** Can the engine revise an edited sentence from its previous translation (prev_source / prev_translation)? */
	public function supports_revisions() {
		return false;
	}

	/**
	 * Per-item flags from the last translate() call: index => 'review' for items the engine
	 * returned but did not trust (they are saved as Needs review instead of published).
	 */
	public function item_flags() {
		return array();
	}

	/**
	 * @var string 'interactive' (someone is waiting: editor button, bulk action, e-mail, a post just
	 * edited) or 'bulk' (background backlog). Direct calls are interactive; the queue sets bulk.
	 */
	protected $priority = 'interactive';

	public function set_priority( $priority ) {
		$this->priority = 'interactive' === $priority ? 'interactive' : 'bulk';
	}

	public function priority() {
		return $this->priority;
	}

	/** Whether bulk requests wait for the server's pacing (TraduPress_Pacing). */
	public function paced() {
		return false;
	}

	/**
	 * How much to send per request: array( max items, max characters ).
	 */
	public function batch_limits() {
		return array( TraduPress_Queue::BATCH_ITEMS, TraduPress_Queue::BATCH_CHARS );
	}

	/* ---------------------------------------------------------- helpers */

	/** Placeholders <1>..</1>, <2/> -> XML <g id="1">..</g>, <x id="2"/>; text XML-escaped. */
	public static function to_xml( $text ) {
		$parts = preg_split( '/(<\/?\d+\/?>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( $parts as $p ) {
			if ( preg_match( '/^<(\/?)(\d+)(\/?)>$/', $p, $m ) ) {
				if ( '/' === $m[3] ) {
					$out .= '<x id="' . $m[2] . '"/>';
				} elseif ( '/' === $m[1] ) {
					$out .= '</g>';
				} else {
					$out .= '<g id="' . $m[2] . '">';
				}
				continue;
			}
			$out .= htmlspecialchars( $p, ENT_NOQUOTES | ENT_XML1, 'UTF-8' );
		}
		return $out;
	}

	public static function from_xml( $xml ) {
		$stack = array();
		$out   = preg_replace_callback(
			'/<g\s+id\s*=\s*["\'](\d+)["\']\s*>|<\/g\s*>|<x\s+id\s*=\s*["\'](\d+)["\']\s*\/?>(?:<\/x>)?/i',
			static function ( $m ) use ( &$stack ) {
				if ( ! empty( $m[2] ) || ( isset( $m[2] ) && '0' === $m[2] ) ) {
					return '<' . $m[2] . '/>';
				}
				if ( isset( $m[1] ) && '' !== $m[1] ) {
					$stack[] = $m[1];
					return '<' . $m[1] . '>';
				}
				$id = array_pop( $stack );
				return null === $id ? '' : '</' . $id . '>';
			},
			$xml
		);
		// Decode entities in the text but keep our placeholders.
		$parts = preg_split( '/(<\/?\d+\/?>)/', $out, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $p ) {
			if ( ! preg_match( '/^<\/?\d+\/?>$/', $p ) ) {
				$parts[ $i ] = html_entity_decode( $p, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return implode( '', $parts );
	}

}
