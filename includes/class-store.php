<?php
/**
 * Database access. Batched queries: one lookup per page render.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Store {

	const MACHINE  = 1;
	const FUZZY    = 2;
	const REVIEWED = 3;

	private function t( $name ) {
		return TraduPress_Installer::table( $name );
	}

	public static function status_label( $status ) {
		switch ( (int) $status ) {
			case self::MACHINE:
				return __( 'Machine', 'tradu' );
			case self::FUZZY:
				return __( 'Needs review', 'tradu' );
			case self::REVIEWED:
				return __( 'Reviewed', 'tradu' );
		}
		return __( 'Untranslated', 'tradu' );
	}

	private static function in_list( array $values, $format = '%s' ) {
		return implode( ',', array_fill( 0, count( $values ), $format ) );
	}

	/**
	 * @param string[] $hashes
	 * @param string   $lang
	 * @return array hash => ['id'=>int,'translation'=>string|null,'status'=>int]
	 */
	public function lookup( array $hashes, $lang ) {
		global $wpdb;
		$out    = array();
		$hashes = array_values( array_unique( $hashes ) );
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, s.id, t.translation, t.status FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE s.hash IN (' . self::in_list( $chunk ) . ')', array_merge( array( $this->t( 'strings' ), $this->t( 'translations' ), $lang ), $chunk ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$out[ $r['hash'] ] = array(
					'id'          => (int) $r['id'],
					'translation' => $r['translation'],
					'status'      => (int) $r['status'],
				);
			}
		}
		return $out;
	}

	/**
	 * Like lookup(), but only for strings that appear on a page anyone may view: a
	 * published post without a password, or a non-singular URL (home, archives).
	 * Used by the public dynamic-text endpoint, so guessing a sentence never reveals
	 * text from private, draft or password-protected content, or from imports.
	 *
	 * Old usage rows are kept as translation memory (see orphans()), so they are not proof
	 * that a string is still public: a string counts only if it was on the page the last
	 * time the page was read (usage.last_seen >= pages.updated, both written with the same
	 * timestamp by record_page()). Text removed from a page stops being returned at once.
	 * Text that a post no longer shows to everybody (the post was edited, unpublished, closed
	 * with a password, trashed or deleted) is unlinked from every page, also from the lists
	 * that repeated it: see unlink_everywhere().
	 * Dynamic text is the exception to the "last read" rule: page reads never see it, so it
	 * stays linked to its page (and public only while that page is) until housekeeping drops it.
	 *
	 * @param string[] $hashes
	 * @param string   $lang
	 * @return array hash => ['id'=>int,'translation'=>string|null,'status'=>int]
	 */
	public function lookup_public( array $hashes, $lang ) {
		global $wpdb;
		$out    = array();
		$hashes = array_values( array_unique( $hashes ) );
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s placeholders (one per value), all values passed to prepare().
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, s.id, t.translation, t.status FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE s.hash IN (' . self::in_list( $chunk ) . ') AND EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key LEFT JOIN %i wp ON wp.ID = p.post_id WHERE u.string_id = s.id AND ( u.last_seen >= p.updated OR s.kind = %s ) AND ( p.post_id = 0 OR ( wp.post_status = %s AND wp.post_password = %s ) ))', array_merge( array( $this->t( 'strings' ), $this->t( 'translations' ), $lang ), $chunk, array( $this->t( 'usage' ), $this->t( 'pages' ), $wpdb->posts, 'dynamic', 'publish', '' ) ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$out[ $r['hash'] ] = array(
					'id'          => (int) $r['id'],
					'translation' => $r['translation'],
					'status'      => (int) $r['status'],
				);
			}
		}
		return $out;
	}

	/**
	 * Record that strings appear on a page, without touching the page's fingerprint.
	 *
	 * @param string $page_key Page key.
	 * @param string $url      Page URL.
	 * @param int    $post_id  Post ID, 0 when not a single post.
	 * @param int[]  $string_ids String IDs.
	 */
	public function link_strings( $page_key, $url, $post_id, array $string_ids ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (page_key,url,post_id,fingerprint,updated) VALUES (%s,%s,%d,%s,%s)', $this->t( 'pages' ), $page_key, substr( $url, 0, 500 ), $post_id, '', $now ) );
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%s,%d,%s)';
				array_push( $args, $page_key, $id, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (page_key,string_id,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', array_merge( array( $this->t( 'usage' ) ), $args ) ) );
		}
	}

	/**
	 * Forget that strings appear on a page. The strings and their translations stay.
	 *
	 * @param string $page_key   Page key.
	 * @param int[]  $string_ids String IDs.
	 */
	public function unlink_strings( $page_key, array $string_ids ) {
		global $wpdb;
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE page_key = %s AND string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $this->t( 'usage' ), $page_key ), $chunk ) ) );
		}
	}

	/**
	 * Forget that strings appear anywhere on the site: the text of a post that is no longer
	 * public (or that was edited out of it) must stop counting as public on its own page and
	 * on every page that repeated it (the front page, archives, "recent posts" lists).
	 * The strings and their translations stay.
	 *
	 * A page that loses a string is read again at its next visit (its fingerprint is cleared),
	 * so text that is still shown there for another reason is linked again.
	 *
	 * @param int[] $string_ids Strings to unlink from every page.
	 * @param int[] $title_ids  Strings that tell which pages listed the post (its title): on
	 *                          those pages nothing counts as public until the page was read
	 *                          again, because they may show the post's text in another
	 *                          wording (a shortened excerpt).
	 */
	public function unlink_everywhere( array $string_ids, array $title_ids = array() ) {
		global $wpdb;
		$usage = $this->t( 'usage' );
		$pages = $this->t( 'pages' );
		// One second ahead of every row written so far: usage.last_seen >= pages.updated fails
		// for all of them until record_page() reads the page again.
		$stale = gmdate( 'Y-m-d H:i:s', time() + 1 );
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $title_ids ) ) ) ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'UPDATE %i p JOIN %i u ON u.page_key = p.page_key SET p.updated = %s, p.fingerprint = %s WHERE u.string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $pages, $usage, $stale, '' ), $chunk ) ) );
		}
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $string_ids ) ) ) ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'UPDATE %i p JOIN %i u ON u.page_key = p.page_key SET p.fingerprint = %s WHERE u.string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $pages, $usage, '' ), $chunk ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $usage ), $chunk ) ) );
		}
	}

	/**
	 * Ids of the strings that already exist. Nothing is created.
	 *
	 * @param string[] $hashes Hashes.
	 * @return array hash => id
	 */
	public function ids( array $hashes ) {
		global $wpdb;
		$ids = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $hashes ) ) ), 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT hash, id FROM %i WHERE hash IN (' . self::in_list( $chunk ) . ')', array_merge( array( $this->t( 'strings' ) ), $chunk ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$ids[ $r['hash'] ] = (int) $r['id'];
			}
		}
		return $ids;
	}

	/**
	 * Make sure strings exist. Returns hash => id for all given.
	 *
	 * @param array $sources hash => source.
	 */
	public function ensure( array $sources, $kind = 'text' ) {
		global $wpdb;
		if ( ! $sources ) {
			return array();
		}
		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $sources, 200, true ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $hash => $src ) {
				$vals[] = '(%s,%s,%s,%d,%d,%s,%s)';
				array_push( $args, $hash, $src, $kind, TraduPress_Html::words( $src ), mb_strlen( TraduPress_Html::plain( $src ), 'UTF-8' ), $now, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (hash,source,kind,words,chars,created,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', array_merge( array( $this->t( 'strings' ) ), $args ) ) );
		}
		return $this->ids( array_keys( $sources ) );
	}

	public function get_string( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->t( 'strings' ), $id ), ARRAY_A );
	}

	public function get_strings( array $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . self::in_list( $ids, '%d' ) . ')', array_merge( array( $this->t( 'strings' ) ), $ids ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = $r;
		}
		return $out;
	}

	public function get_translation( $string_id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE string_id = %d AND lang = %s', $this->t( 'translations' ), $string_id, $lang ), ARRAY_A );
	}

	/**
	 * Save a translation. Validates placeholders so a typo cannot break the page.
	 *
	 * @return true|WP_Error
	 */
	public function save( $string_id, $lang, $translation, $status, $engine = '', $user = 0 ) {
		global $wpdb;
		$string = $this->get_string( $string_id );
		if ( ! $string ) {
			return new WP_Error( 'tradupress_no_string', __( 'Unknown string.', 'tradu' ) );
		}
		$given       = TraduPress_Html::normalize_ws( $translation );
		$translation = self::clean_text( $translation );
		if ( '' === $translation ) {
			if ( '' !== $given ) {
				return new WP_Error( 'tradupress_bad_text', __( 'The translation is not valid text.', 'tradu' ), array( 'status' => 400 ) );
			}
			return $this->delete_translation( array( $string_id ), $lang );
		}
		$translation = self::sanitize_placeholders( $translation, $string['source'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (string_id,lang,translation,status,engine,updated,updated_by) VALUES (%d,%s,%s,%d,%s,%s,%d)
				ON DUPLICATE KEY UPDATE translation = VALUES(translation), status = VALUES(status), engine = VALUES(engine), updated = VALUES(updated), updated_by = VALUES(updated_by)',
				$this->t( 'translations' ),
				$string_id,
				$lang,
				$translation,
				$status,
				$engine,
				current_time( 'mysql', true ),
				$user
			)
		);
		if ( self::REVIEWED === (int) $status || self::MACHINE === (int) $status ) {
			$this->dequeue( $string_id, $lang );
		}
		$this->bump_gen( $lang );
		do_action( 'tradupress_translation_saved', $string_id, $lang, $translation, $status );
		return true;
	}

	/**
	 * Sanitize a translation. A translation is plain text with numbered placeholders
	 * (<1>…</1>): valid UTF-8, no control characters, whitespace collapsed. It is never
	 * printed as markup: the renderer escapes every character of it
	 * (TraduPress_Html::render_text() and set_attr()), so characters such as < and & are
	 * kept as the text they are.
	 *
	 * @param string $text Text from the editor, a file, the command line or an engine.
	 * @return string Clean text; '' when it is not valid UTF-8.
	 */
	public static function clean_text( $text ) {
		$text = wp_check_invalid_utf8( (string) $text );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		return TraduPress_Html::normalize_ws( $text );
	}

	/**
	 * Keep only placeholders that exist in the source; drop unknown ones.
	 */
	public static function sanitize_placeholders( $translation, $source ) {
		$allowed = array_flip( TraduPress_Html::placeholders( $source ) );
		return preg_replace_callback(
			'/<\/?\d+\/?>/',
			static function ( $m ) use ( $allowed ) {
				return isset( $allowed[ $m[0] ] ) ? $m[0] : '';
			},
			$translation
		);
	}

	public function delete_translation( array $ids, $lang ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE lang = %s AND string_id IN (' . self::in_list( $ids, '%d' ) . ')', array_merge( array( $this->t( 'translations' ), $lang ), $ids ) ) );
			$this->bump_gen( $lang );
		}
		return true;
	}

	public function delete_strings( array $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return;
		}
		$in = self::in_list( $ids, '%d' );
		foreach ( array( 'translations', 'usage', 'queue' ) as $t ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE string_id IN (' . $in . ')', array_merge( array( $this->t( $t ) ), $ids ) ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . $in . ')', array_merge( array( $this->t( 'strings' ) ), $ids ) ) );
		$this->bump_gen_all();
	}

	public function set_status( array $ids, $lang, $status ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %d WHERE lang = %s AND string_id IN (' . self::in_list( $ids, '%d' ) . ')', array_merge( array( $this->t( 'translations' ), $status, $lang ), $ids ) ) );
		$this->bump_gen( $lang );
	}

	/* ------------------------------------------------------------ pages / usage */

	public function page_fingerprint( $page_key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT fingerprint FROM %i WHERE page_key = %s', $this->t( 'pages' ), $page_key ) );
	}

	/**
	 * Record the strings of a page. A full read of the page has a fingerprint; a partial
	 * record (main content only, from a content scan) has an empty one: it refreshes its own
	 * strings and forces the next full read, but does not move the page's "last read" time,
	 * so the rest of the page (theme, widgets) is not treated as gone (see lookup_public()).
	 */
	public function record_page( $page_key, $url, $post_id, $fingerprint, array $string_ids ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (page_key,url,post_id,fingerprint,updated) VALUES (%s,%s,%d,%s,%s)
				ON DUPLICATE KEY UPDATE url = VALUES(url), post_id = VALUES(post_id), updated = IF(VALUES(fingerprint) = \'\', updated, VALUES(updated)), fingerprint = VALUES(fingerprint)',
				$this->t( 'pages' ),
				$page_key,
				substr( $url, 0, 500 ),
				$post_id,
				$fingerprint,
				$now
			)
		);
		foreach ( array_chunk( array_unique( $string_ids ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%s,%d,%s)';
				array_push( $args, $page_key, $id, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (page_key,string_id,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', array_merge( array( $this->t( 'usage' ) ), $args ) ) );
		}
	}

	/**
	 * Strings that used to be on this page (but are not now) and have a translation in $lang.
	 *
	 * @return array id => ['source','translation','status']
	 */
	public function orphans( $page_key, $lang, array $current_ids ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.source, t.translation, t.status FROM %i u
				JOIN %i s ON s.id = u.string_id
				JOIN %i t ON t.string_id = s.id AND t.lang = %s
				WHERE u.page_key = %s ORDER BY u.last_seen DESC LIMIT 400',
				$this->t( 'usage' ),
				$this->t( 'strings' ),
				$this->t( 'translations' ),
				$lang,
				$page_key
			),
			ARRAY_A
		);
		$cur = array_flip( $current_ids );
		$out = array();
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $cur[ (int) $r['id'] ] ) ) {
				$out[ (int) $r['id'] ] = $r;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ queue */

	/**
	 * @param int $priority TraduPress_Queue::PRIORITY_* (interactive edits go before the whole-site backlog).
	 */
	public function enqueue( array $string_ids, $lang, $prev = array(), $priority = 0 ) {
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$priority = max( 0, min( 9, (int) $priority ) );
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%d,%s,%d,%s,%d,%s)';
				array_push( $args, $id, $lang, isset( $prev[ $id ] ) ? (int) $prev[ $id ] : 0, 'pending', $priority, $now );
			}
			// Unique (string, lang): a string is never queued (or paid for) twice. Queueing it
			// again only revives a row that had failed (attempts reset, state back to pending) and
			// never lowers its priority.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (string_id,lang,prev_string_id,state,priority,created) VALUES ' . implode( ',', $vals ) . " ON DUPLICATE KEY UPDATE priority = GREATEST(priority, VALUES(priority)), attempts = IF(state = 'failed', 0, attempts), last_error = IF(state = 'failed', '', last_error), prev_string_id = IF(VALUES(prev_string_id) > 0, VALUES(prev_string_id), prev_string_id), state = IF(state = 'failed', 'pending', state)", array_merge( array( $this->t( 'queue' ) ), $args ) ) );
		}
	}

	public function dequeue( $string_id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete( $this->t( 'queue' ), array( 'string_id' => (int) $string_id, 'lang' => $lang ) );
	}

	public function queue_count( $state = 'pending' ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s', $this->t( 'queue' ), $state ) );
	}

	/* ------------------------------------------------------------ cache generations */

	public function gen( $lang ) {
		$g = get_option( 'tradupress_gen', array() );
		return isset( $g[ $lang ] ) ? (int) $g[ $lang ] : 1;
	}

	public function bump_gen( $lang ) {
		$g          = get_option( 'tradupress_gen', array() );
		$g          = is_array( $g ) ? $g : array();
		$g[ $lang ] = ( isset( $g[ $lang ] ) ? (int) $g[ $lang ] : 1 ) + 1;
		update_option( 'tradupress_gen', $g, true );
		TraduPress_Slugs::forget_misses( $lang );
		do_action( 'tradupress_cache_invalidated', $lang );
	}

	public function bump_gen_all() {
		foreach ( tradupress()->settings->extra_langs() as $l ) {
			$this->bump_gen( $l );
		}
	}

	/* ------------------------------------------------------------ admin listing */

	/**
	 * @param array $q lang, status ('all','untranslated','machine','fuzzy','reviewed'), search, page, per_page, orderby, ids
	 * @return array [rows, total]
	 */
	public function query( array $q ) {
		global $wpdb;
		$q      = wp_parse_args(
			$q,
			array(
				'lang'     => '',
				'status'   => 'all',
				'search'   => '',
				'page'     => 1,
				'per_page' => 50,
				'kind'     => '',
				'page_key' => '',
			)
		);
		$where  = array( '1=1' );
		$args   = array( $this->t( 'translations' ), $q['lang'] );
		$join   = 'LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s';
		switch ( $q['status'] ) {
			case 'untranslated':
				$where[] = 't.id IS NULL';
				break;
			case 'machine':
				$where[] = 't.status = %d';
				$args[]  = self::MACHINE;
				break;
			case 'fuzzy':
				$where[] = 't.status = %d';
				$args[]  = self::FUZZY;
				break;
			case 'reviewed':
				$where[] = 't.status = %d';
				$args[]  = self::REVIEWED;
				break;
		}
		if ( '' !== $q['search'] ) {
			$like    = '%' . $wpdb->esc_like( $q['search'] ) . '%';
			$where[] = '(s.source LIKE %s OR t.translation LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
		}
		if ( $q['kind'] ) {
			$where[] = 's.kind = %s';
			$args[]  = $q['kind'];
		}
		if ( $q['page_key'] ) {
			$join   .= ' JOIN %i u ON u.string_id = s.id AND u.page_key = %s';
			$args    = array_merge( array( $this->t( 'translations' ), $q['lang'], $this->t( 'usage' ), $q['page_key'] ), array_slice( $args, 2 ) );
		}
		$w      = implode( ' AND ', $where );
		$per    = max( 1, (int) $q['per_page'] );
		$offset = ( max( 1, (int) $q['page'] ) - 1 ) * $per;
		// $join and $w only contain fixed SQL fragments and placeholders built above.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s ' . $join . ' WHERE ' . $w, array_merge( array( $this->t( 'strings' ) ), $args ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.hash, s.source, s.kind, s.words, s.last_seen, t.translation, t.status, t.engine, t.updated FROM %i s ' . $join . ' WHERE ' . $w . ' ORDER BY s.id DESC LIMIT %d OFFSET %d', array_merge( array( $this->t( 'strings' ) ), $args, array( $per, $offset ) ) ), ARRAY_A );
		return array( (array) $rows, $total );
	}

	/** Counts per language: total strings, words, and per status. */
	/**
	 * Progress per language. Only strings that are on a page of the site today count: text from
	 * deleted posts stays in the database as translation memory, but it is not "to translate".
	 */
	public function stats() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$tot = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, COALESCE(SUM(s.words),0) AS w FROM %i s WHERE EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE u.string_id = s.id)', $this->t( 'strings' ), $this->t( 'usage' ), $this->t( 'pages' ) ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT t.lang, t.status, COUNT(*) AS n FROM %i t JOIN %i s ON s.id = t.string_id WHERE EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE u.string_id = s.id) GROUP BY t.lang, t.status', $this->t( 'translations' ), $this->t( 'strings' ), $this->t( 'usage' ), $this->t( 'pages' ) ), ARRAY_A );
		$out  = array(
			'strings' => (int) $tot['n'],
			'words'   => (int) $tot['w'],
			'langs'   => array(),
		);
		foreach ( (array) $rows as $r ) {
			$out['langs'][ $r['lang'] ][ (int) $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Untranslated strings for a language that are on a page of the site today (theme text,
	 * widgets, footers: everything a visitor sees besides the posts themselves).
	 */
	public function untranslated_live_ids( $lang, $limit = 500, $after_id = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT s.id FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE t.id IS NULL AND s.id > %d AND EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE u.string_id = s.id) ORDER BY s.id ASC LIMIT %d', $this->t( 'strings' ), $this->t( 'translations' ), $lang, $after_id, $this->t( 'usage' ), $this->t( 'pages' ), $limit ) ) );
	}

	/** A post was deleted: forget its pages (which strings were on them). The strings stay as memory. */
	public function forget_post( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE u FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE p.post_id = %d', $this->t( 'usage' ), $this->t( 'pages' ), $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', $this->t( 'pages' ), $post_id ) );
	}

	/** Untranslated string ids for a language. */
	public function untranslated_ids( $lang, $limit = 1000, $after_id = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT s.id FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE t.id IS NULL AND s.id > %d ORDER BY s.id ASC LIMIT %d', $this->t( 'strings' ), $this->t( 'translations' ), $lang, $after_id, $limit ) ) );
	}

	/** Housekeeping: keep the database small. */
	public function gc( $days = 180 ) {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// Strings nobody has seen for $days and that were never translated: drop.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT s.id FROM %i s LEFT JOIN %i t ON t.string_id = s.id WHERE t.id IS NULL AND s.last_seen < %s LIMIT 5000', $this->t( 'strings' ), $this->t( 'translations' ), $cut ) );
		$this->delete_strings( (array) $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $this->t( 'usage' ), $cut ) );
		// Usage rows of pages that no longer exist.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE u FROM %i u LEFT JOIN %i p ON p.page_key = u.page_key WHERE p.page_key IS NULL', $this->t( 'usage' ), $this->t( 'pages' ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s', $this->t( 'ledger' ), gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ) );
		return count( (array) $ids );
	}
}
