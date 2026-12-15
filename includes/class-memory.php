<?php
/**
 * Translation memory: when a sentence is edited, its translation follows it.
 *
 * The old translation is copied to the new sentence with status "Needs review"
 * (so the page never falls back to the original language), and - if enabled -
 * only that changed sentence is sent to the engine, together with the previous
 * translation, so the engine updates it instead of starting over.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Memory {

	/**
	 * Carry translations from removed sources to added sources, for every language.
	 *
	 * @param array $removed id => source (strings that disappeared).
	 * @param array $added    id => source (strings that appeared).
	 * @param int   $priority Queue priority for re-translating the edited sentences.
	 * @return int number of translations carried over
	 */
	public static function carry_over( array $removed, array $added, $priority = TraduPress_Queue::PRIORITY_BULK ) {
		$plugin = tradupress();
		$store  = $plugin->store;
		$thr    = (int) $plugin->settings->get( 'fuzzy_threshold', 75 );
		$count  = 0;
		if ( ! $removed || ! $added ) {
			return 0;
		}
		$pairs = TraduPress_Fuzzy::pair( $removed, $added, $thr );
		if ( ! $pairs ) {
			return 0;
		}
		$added_hashes = array();
		foreach ( $added as $id => $src ) {
			$added_hashes[ TraduPress_Html::hash( $src ) ] = $id;
		}
		foreach ( $plugin->settings->extra_langs() as $lang ) {
			$existing = $store->lookup( array_keys( $added_hashes ), $lang );
			$has      = array();
			foreach ( $existing as $row ) {
				if ( null !== $row['translation'] ) {
					$has[ $row['id'] ] = true;
				}
			}
			$queue = array();
			$prev  = array();
			foreach ( $pairs as $p ) {
				list( $new_id, $old_id ) = $p;
				if ( isset( $has[ $new_id ] ) ) {
					continue;
				}
				$old = $store->get_translation( $old_id, $lang );
				if ( ! $old ) {
					continue;
				}
				$store->save( $new_id, $lang, self::adapt( $old['translation'], $removed[ $old_id ], $added[ $new_id ] ), TraduPress_Store::FUZZY, 'memory' );
				$count++;
				if ( $plugin->settings->get( 'refresh_fuzzy' ) && $plugin->settings->is_auto_lang( $lang ) ) {
					$queue[]         = $new_id;
					$prev[ $new_id ] = $old_id;
				}
			}
			if ( $queue ) {
				$store->enqueue( $queue, $lang, $prev, $priority );
				if ( TraduPress_Queue::PRIORITY_INTERACTIVE === $priority ) {
					TraduPress_Queue::kick();
				}
			}
		}
		return $count;
	}

	/**
	 * Keep placeholders valid when the number of inline tags changed.
	 */
	public static function adapt( $translation, $old_source, $new_source ) {
		$new_ph = TraduPress_Html::placeholders( $new_source );
		$out    = TraduPress_Store::sanitize_placeholders( $translation, $new_source );
		// Void placeholders (images, icons) that exist in the new source but not in the carried text: append.
		foreach ( $new_ph as $ph ) {
			if ( '/>' === substr( $ph, -2 ) && false === strpos( $out, $ph ) ) {
				$out .= ' ' . $ph;
			}
		}
		return $out;
	}
}
