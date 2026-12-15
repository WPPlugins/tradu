<?php
/**
 * No lock-in: export / import XLIFF 1.2, PO and CSV, plus importers from
 * TranslatePress, WPML and Polylang.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Io {

	/* ================================================================ export */

	/**
	 * @param string $lang
	 * @param string $format xliff|po|csv
	 * @param string $status all|untranslated|machine|fuzzy|reviewed
	 * @return string file contents
	 */
	public static function export( $lang, $format, $status = 'all' ) {
		$store = tradupress()->store;
		$rows  = array();
		$page  = 1;
		do {
			list( $chunk, $total ) = $store->query(
				array(
					'lang'     => $lang,
					'status'   => $status,
					'page'     => $page,
					'per_page' => 2000,
				)
			);
			$rows = array_merge( $rows, $chunk );
			$page++;
		} while ( count( $rows ) < $total && $chunk );
		$rows = array_reverse( $rows );
		if ( 'all' === $status && 'po' !== $format ) {
			$rows = array_merge( $rows, self::slug_rows( $lang ) );
		}

		switch ( $format ) {
			case 'po':
				return self::to_po( $rows, $lang );
			case 'csv':
				return self::to_csv( $rows, $lang );
		}
		return self::to_xliff( $rows, $lang );
	}

	/** Translated slugs as export rows (kind "slug", id "slug:<type>:<object id>"). */
	public static function slug_rows( $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, original, slug FROM %i WHERE lang = %s AND is_current = 1', TraduPress_Installer::table( 'slugs' ), $lang ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'id'          => 0,
				'hash'        => 'slug:' . $r['object_type'] . ':' . $r['object_id'],
				'source'      => $r['original'],
				'translation' => $r['slug'],
				'status'      => TraduPress_Store::REVIEWED,
				'kind'        => 'slug',
			);
		}
		return $out;
	}

	private static function xliff_state( $status ) {
		switch ( (int) $status ) {
			case TraduPress_Store::REVIEWED:
				return 'final';
			case TraduPress_Store::FUZZY:
				return 'needs-review-translation';
			case TraduPress_Store::MACHINE:
				return 'translated';
		}
		return 'new';
	}

	public static function to_xliff( array $rows, $lang ) {
		$def = tradupress()->settings->default_lang();
		$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">' . "\n"
			. '  <file original="' . esc_attr( home_url( '/' ) ) . '" source-language="' . esc_attr( TraduPress_Languages::tag( $def ) ) . '" target-language="' . esc_attr( TraduPress_Languages::tag( $lang ) ) . '" datatype="html" tool-id="tradupress">' . "\n"
			. '    <header><tool tool-id="tradupress" tool-name="Tradu" tool-version="' . TRADUPRESS_VERSION . '"/></header>' . "\n"
			. "    <body>\n";
		foreach ( $rows as $r ) {
			$out .= '      <trans-unit id="' . esc_attr( $r['hash'] ) . '" resname="' . (int) $r['id'] . '" extype="' . esc_attr( $r['kind'] ) . '">' . "\n";
			$out .= '        <source>' . TraduPress_Engine::to_xml( $r['source'] ) . "</source>\n";
			if ( null !== $r['translation'] && '' !== $r['translation'] ) {
				$out .= '        <target state="' . self::xliff_state( $r['status'] ) . '">' . TraduPress_Engine::to_xml( $r['translation'] ) . "</target>\n";
			}
			$out .= "      </trans-unit>\n";
		}
		return $out . "    </body>\n  </file>\n</xliff>\n";
	}

	private static function po_str( $s ) {
		return '"' . str_replace( array( '\\', '"', "\n", "\r", "\t" ), array( '\\\\', '\\"', '\\n', '\\r', '\\t' ), (string) $s ) . '"';
	}

	public static function to_po( array $rows, $lang ) {
		$out  = "# Tradu export\nmsgid \"\"\nmsgstr \"\"\n";
		$out .= '"Content-Type: text/plain; charset=UTF-8\n"' . "\n";
		$out .= '"Language: ' . TraduPress_Languages::locale( $lang ) . '\n"' . "\n";
		$out .= '"X-Generator: Tradu ' . TRADUPRESS_VERSION . '\n"' . "\n\n";
		foreach ( $rows as $r ) {
			$out .= '#. kind: ' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $r['kind'] ) . "\n";
			if ( TraduPress_Store::FUZZY === (int) $r['status'] ) {
				$out .= "#, fuzzy\n";
			}
			$out .= 'msgctxt ' . self::po_str( $r['hash'] ) . "\n";
			$out .= 'msgid ' . self::po_str( $r['source'] ) . "\n";
			$out .= 'msgstr ' . self::po_str( (string) $r['translation'] ) . "\n\n";
		}
		return $out;
	}

	/**
	 * Characters that make a spreadsheet run a cell as a formula when the cell starts with them
	 * (also after spaces): = + - @, and a leading tab or carriage return.
	 */
	const CSV_FORMULA = '[ \t\r\n]*[=+\-@]|[\t\r]';

	/**
	 * One cell of the CSV export. Text that a spreadsheet would run as a formula gets a leading
	 * apostrophe, which makes spreadsheets show it as plain text. Text that already starts with
	 * apostrophes followed by such a character gets one more, so that csv_cell_in() can undo
	 * the change exactly and an export / import round trip never alters a string.
	 *
	 * @param string $value Cell content.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^\'*(?:' . self::CSV_FORMULA . ')/', $value ) ? "'" . $value : $value;
	}

	/** Reverse of csv_cell() for an imported cell. */
	public static function csv_cell_in( $value ) {
		$value = (string) $value;
		return preg_match( '/^\'+(?:' . self::CSV_FORMULA . ')/', $value ) ? substr( $value, 1 ) : $value;
	}

	/**
	 * Write one row of the CSV export. Quotes are doubled and nothing else is an escape
	 * character (RFC 4180), so the content of a cell can never close it and start another one.
	 */
	private static function csv_put( $fh, array $row ) {
		fputcsv( $fh, array_map( array( __CLASS__, 'csv_cell' ), $row ), ',', '"', '' );
	}

	public static function to_csv( array $rows, $lang ) {
		$fh = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory buffer, not a file.
		fwrite( $fh, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- BOM so Excel opens UTF-8.
		self::csv_put( $fh, array( 'id', 'source', $lang, 'status', 'kind' ) );
		foreach ( $rows as $r ) {
			self::csv_put( $fh, array( $r['hash'], $r['source'], (string) $r['translation'], TraduPress_Store::status_label( $r['status'] ), $r['kind'] ) );
		}
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the in-memory buffer above.
		return $csv;
	}

	/* ================================================================ import */

	/**
	 * Import a file. Format detected from content.
	 *
	 * @param string $contents
	 * @param string $lang      Target language ('' = from file).
	 * @param int    $status    Status to give imported translations (fuzzy entries stay fuzzy).
	 * @return array|WP_Error ['imported'=>n,'skipped'=>n,'lang'=>lang]
	 */
	public static function import( $contents, $lang = '', $status = TraduPress_Store::REVIEWED ) {
		$contents = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $contents );
		if ( false !== strpos( substr( $contents, 0, 500 ), '<xliff' ) ) {
			$entries = self::parse_xliff( $contents, $flang );
		} elseif ( preg_match( '/^\s*(#|msgid|msgctxt)/m', substr( $contents, 0, 2000 ) ) && false !== strpos( $contents, 'msgstr' ) ) {
			$entries = self::parse_po( $contents, $flang );
		} else {
			$entries = self::parse_csv( $contents, $flang );
		}
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}
		$lang = $lang ? $lang : $flang;
		if ( ! $lang || ! TraduPress_Languages::get( $lang ) ) {
			return new WP_Error( 'tradupress_import_lang', __( 'Could not tell the target language. Pick it in the form.', 'tradu' ) );
		}
		return self::store_entries( $entries, $lang, $status );
	}

	/**
	 * @param array $entries list of [source, translation, fuzzy(bool), hash?]
	 */
	public static function store_entries( array $entries, $lang, $status ) {
		$store   = tradupress()->store;
		$sources = array();
		$slugs   = 0;
		foreach ( $entries as $k => $e ) {
			if ( isset( $e[3] ) && preg_match( '/^slug:(post|term):(\d+)$/', (string) $e[3], $m ) ) {
				// The original slug is read from the post or term itself, never taken from the
				// file; a row for an object that does not exist on this site is skipped.
				$object   = 'post' === $m[1] ? get_post( (int) $m[2] ) : get_term( (int) $m[2] );
				$original = '';
				if ( $object instanceof WP_Post ) {
					$original = (string) $object->post_name;
				} elseif ( $object instanceof WP_Term ) {
					$original = (string) $object->slug;
				}
				if ( '' !== $original && '' !== trim( (string) $e[1] ) && TraduPress_Slugs::set( $m[1], (int) $m[2], $original, $lang, $e[1], 'import' ) ) {
					$slugs++;
				}
				unset( $entries[ $k ] );
			}
		}
		foreach ( $entries as $e ) {
			$src = TraduPress_Html::normalize_ws( $e[0] );
			if ( '' !== $src && '' !== trim( (string) $e[1] ) ) {
				$sources[ TraduPress_Html::hash( $src ) ] = $src;
			}
		}
		$ids      = $store->ensure( $sources );
		$imported = 0;
		$skipped  = 0;
		foreach ( $entries as $e ) {
			$src = TraduPress_Html::normalize_ws( $e[0] );
			$h   = TraduPress_Html::hash( $src );
			if ( ! isset( $ids[ $h ] ) || '' === trim( (string) $e[1] ) ) {
				$skipped++;
				continue;
			}
			$st = ! empty( $e[2] ) ? TraduPress_Store::FUZZY : $status;
			$store->save( $ids[ $h ], $lang, $e[1], $st, 'import', get_current_user_id() );
			$imported++;
		}
		return array(
			'imported' => $imported + $slugs,
			'skipped'  => $skipped,
			'lang'     => $lang,
		);
	}

	private static function lang_from_tag( $tag ) {
		$tag = strtolower( str_replace( '_', '-', (string) $tag ) );
		foreach ( TraduPress_Languages::all() as $code => $l ) {
			if ( strtolower( $l[3] ) === $tag || $code === $tag || strtolower( str_replace( '_', '-', $l[2] ) ) === $tag ) {
				return $code;
			}
		}
		$base = strtok( $tag, '-' );
		return TraduPress_Languages::get( $base ) ? $base : '';
	}

	public static function parse_xliff( $xml, &$lang ) {
		$lang = '';
		if ( preg_match( '/target-language="([^"]+)"/', $xml, $m ) ) {
			$lang = self::lang_from_tag( $m[1] );
		}
		$out = array();
		if ( ! preg_match_all( '#<trans-unit\b([^>]*)>(.*?)</trans-unit>#s', $xml, $units ) ) {
			return new WP_Error( 'tradupress_xliff', __( 'No translation units found in the XLIFF file.', 'tradu' ) );
		}
		foreach ( $units[2] as $ui => $u ) {
			$uid = preg_match( '/(?:^|\s)id="([^"]*)"/', $units[1][ $ui ], $im ) ? $im[1] : '';
			if ( ! preg_match( '#<source[^>]*>(.*?)</source>#s', $u, $s ) ) {
				continue;
			}
			$t     = preg_match( '#<target([^>]*)>(.*?)</target>#s', $u, $tm ) ? $tm[2] : '';
			$fuzzy = isset( $tm[1] ) && false !== strpos( $tm[1], 'needs-review' );
			$out[] = array( TraduPress_Engine::from_xml( self::cdata( $s[1] ) ), TraduPress_Engine::from_xml( self::cdata( $t ) ), $fuzzy, $uid );
		}
		return $out;
	}

	private static function cdata( $s ) {
		return preg_replace( '/<!\[CDATA\[(.*?)\]\]>/s', '$1', $s );
	}

	private static function po_unquote( $lines ) {
		$s = '';
		foreach ( $lines as $l ) {
			$l = trim( $l );
			if ( preg_match( '/^"(.*)"$/s', $l, $m ) ) {
				$s .= stripcslashes( $m[1] );
			}
		}
		return $s;
	}

	public static function parse_po( $po, &$lang ) {
		$lang = '';
		if ( preg_match( '/"Language:\s*([^\\\\"]+)/', $po, $m ) ) {
			$lang = self::lang_from_tag( trim( $m[1] ) );
		}
		$out    = array();
		$blocks = preg_split( '/\R\s*\R/', $po );
		foreach ( $blocks as $b ) {
			$fuzzy = (bool) preg_match( '/^#,.*fuzzy/m', $b );
			$cur   = '';
			$parts = array(
				'msgid'  => array(),
				'msgstr' => array(),
			);
			foreach ( preg_split( '/\R/', $b ) as $line ) {
				if ( preg_match( '/^(msgctxt|msgid|msgstr)\s+(".*")\s*$/', $line, $m ) ) {
					$cur = $m[1];
					if ( isset( $parts[ $cur ] ) ) {
						$parts[ $cur ][] = $m[2];
					}
				} elseif ( preg_match( '/^\s*".*"\s*$/', $line ) && isset( $parts[ $cur ] ) ) {
					$parts[ $cur ][] = $line;
				}
			}
			$id = self::po_unquote( $parts['msgid'] );
			if ( '' === $id ) {
				continue;
			}
			$out[] = array( $id, self::po_unquote( $parts['msgstr'] ), $fuzzy );
		}
		return $out;
	}

	public static function parse_csv( $csv, &$lang ) {
		$lang = '';
		$fh   = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory buffer, not a file.
		fwrite( $fh, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the in-memory buffer above.
		rewind( $fh );
		$head = fgetcsv( $fh, 0, ',', '"', '' );
		if ( ! $head || count( $head ) < 2 ) {
			return new WP_Error( 'tradupress_csv', __( 'CSV needs a header row: id, source, <language code>, …', 'tradu' ) );
		}
		$head = array_map( 'strtolower', array_map( 'trim', array_map( array( __CLASS__, 'csv_cell_in' ), $head ) ) );
		$si   = array_search( 'source', $head, true );
		$si   = false === $si ? 0 : $si;
		$ti   = false;
		foreach ( $head as $i => $h ) {
			if ( ! in_array( $h, array( 'id', 'source', 'status', 'kind' ), true ) && TraduPress_Languages::get( $h ) ) {
				$ti   = $i;
				$lang = $h;
				break;
			}
		}
		if ( false === $ti ) {
			$ti = array_search( 'translation', $head, true );
			$ti = false === $ti ? 1 + $si : $ti;
		}
		$sti = array_search( 'status', $head, true );
		$idi = array_search( 'id', $head, true );
		$out = array();
		while ( ( $row = fgetcsv( $fh, 0, ',', '"', '' ) ) !== false ) {
			if ( ! isset( $row[ $si ] ) ) {
				continue;
			}
			// Undo the apostrophe that the export (or a spreadsheet user) put before formula-like text.
			$row = array_map( array( __CLASS__, 'csv_cell_in' ), $row );
			$fuzzy = false !== $sti && isset( $row[ $sti ] ) && 0 === stripos( $row[ $sti ], 'needs' );
			$out[] = array( $row[ $si ], isset( $row[ $ti ] ) ? $row[ $ti ] : '', $fuzzy, false !== $idi && isset( $row[ $idi ] ) ? $row[ $idi ] : '' );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the in-memory buffer above.
		return $out;
	}

	/* ================================================================ migrations */

	public static function available_migrations() {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for another translation plugin's tables, for the migration.
		if ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'trp_' ) . '%' ) ) ) {
			$out['translatepress'] = 'TranslatePress';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for another translation plugin's tables, for the migration.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'icl_translations' ) ) ) {
			$out['wpml'] = 'WPML';
		}
		if ( taxonomy_exists( 'post_translations' ) || get_option( 'polylang' ) ) {
			$out['polylang'] = 'Polylang';
		}
		return $out;
	}

	/**
	 * Import from TranslatePress dictionary + gettext tables.
	 */
	public static function migrate_translatepress() {
		global $wpdb;
		$report = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for another translation plugin's tables, for the migration.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'trp_' ) . '%' ) );
		foreach ( (array) $tables as $t ) {
			if ( preg_match( '/trp_dictionary_[a-z]{2,3}(?:_[a-z0-9]+)?_([a-z]{2,3}(?:_[a-z0-9]+)?)$/i', $t, $m ) ) {
				$locale = $m[1];
			} elseif ( preg_match( '/trp_gettext_([a-z]{2,3}(?:_[a-z0-9]+)?)$/i', $t, $m ) ) {
				$locale = $m[1];
			} else {
				continue;
			}
			$parts = explode( '_', $locale );
			$lang  = self::lang_from_tag( $parts[0] . ( isset( $parts[1] ) ? '_' . strtoupper( $parts[1] ) : '' ) );
			if ( ! $lang || $lang === tradupress()->settings->default_lang() ) {
				continue;
			}
			$offset = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
				$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT original, translated, status FROM %i WHERE translated <> '' AND status > 0 LIMIT %d OFFSET %d", $t, 1000, $offset ), ARRAY_A );
				$offset += 1000;
				$mach    = array();
				$human   = array();
				foreach ( (array) $rows as $r ) {
					$pair = self::pair_html( $r['original'], $r['translated'] );
					if ( ! $pair ) {
						continue;
					}
					if ( 2 === (int) $r['status'] ) {
						$human[] = $pair;
					} else {
						$mach[] = $pair;
					}
				}
				$a = self::store_entries( $human, $lang, TraduPress_Store::REVIEWED );
				$b = self::store_entries( $mach, $lang, TraduPress_Store::MACHINE );
				if ( ! isset( $report[ $lang ] ) ) {
					$report[ $lang ] = 0;
				}
				$report[ $lang ] += $a['imported'] + $b['imported'];
			} while ( count( (array) $rows ) === 1000 );
		}
		return $report;
	}

	/** Convert an original/translation HTML pair into one placeholder entry. */
	private static function pair_html( $orig, $tr ) {
		$o = new TraduPress_Html( '<p>' . $orig . '</p>' );
		$t = new TraduPress_Html( '<p>' . $tr . '</p>' );
		$ou = array_values( array_filter( $o->units, static function ( $u ) {
			return 'text' === $u['kind'];
		} ) );
		$tu = array_values( array_filter( $t->units, static function ( $u ) {
			return 'text' === $u['kind'];
		} ) );
		if ( 1 !== count( $ou ) || 1 !== count( $tu ) ) {
			return null;
		}
		return array( $ou[0]['source'], $tu[0]['source'], false );
	}

	/** Pair sentences of two posts (original, translation) by position. */
	public static function pair_posts( WP_Post $orig, WP_Post $tr ) {
		$a = array_values( TraduPress_Content_Watcher::sources( $orig ) );
		$b = array_values( TraduPress_Content_Watcher::sources( $tr ) );
		$out = array();
		if ( count( $a ) === count( $b ) ) {
			foreach ( $a as $i => $src ) {
				$out[] = array( $src, $b[ $i ], false );
			}
		} else {
			// Different structure: only the title is safe.
			$ta = TraduPress_Slugs::title_source( array( 'type' => 'post', 'id' => $orig->ID ) );
			$tb = TraduPress_Slugs::title_source( array( 'type' => 'post', 'id' => $tr->ID ) );
			if ( $ta && $tb ) {
				$out[] = array( $ta, $tb, true );
			}
		}
		return $out;
	}

	private static function import_post_pairs( array $groups ) {
		$report = array();
		foreach ( $groups as $g ) {
			$orig = get_post( $g['orig'] );
			if ( ! $orig ) {
				continue;
			}
			foreach ( $g['tr'] as $lang => $pid ) {
				$tr = get_post( $pid );
				if ( ! $tr || ! TraduPress_Languages::get( $lang ) ) {
					continue;
				}
				$res = self::store_entries( self::pair_posts( $orig, $tr ), $lang, TraduPress_Store::REVIEWED );
				if ( $tr->post_name && $tr->post_name !== $orig->post_name ) {
					TraduPress_Slugs::set( 'post', $orig->ID, $orig->post_name, $lang, $tr->post_name, 'import' );
				}
				$report[ $lang ] = ( isset( $report[ $lang ] ) ? $report[ $lang ] : 0 ) + $res['imported'];
			}
		}
		return $report;
	}

	public static function migrate_wpml() {
		global $wpdb;
		$t = $wpdb->prefix . 'icl_translations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT element_id, trid, language_code, source_language_code FROM %i WHERE element_type LIKE %s', $t, $wpdb->esc_like( 'post_' ) . '%' ), ARRAY_A );
		$groups = array();
		foreach ( (array) $rows as $r ) {
			$g = &$groups[ $r['trid'] ];
			if ( null === $r['source_language_code'] || '' === $r['source_language_code'] ) {
				$g['orig'] = (int) $r['element_id'];
			} else {
				$code                  = str_replace( array( 'zh-hans', 'zh-hant' ), array( 'zh', 'zh-tw' ), strtolower( $r['language_code'] ) );
				$g['tr'][ $code ] = (int) $r['element_id'];
			}
			unset( $g );
		}
		$groups = array_filter(
			$groups,
			static function ( $g ) {
				return ! empty( $g['orig'] ) && ! empty( $g['tr'] );
			}
		);
		return self::import_post_pairs( $groups );
	}

	public static function migrate_polylang() {
		$default = '';
		$opt     = get_option( 'polylang' );
		if ( is_array( $opt ) && ! empty( $opt['default_lang'] ) ) {
			$default = $opt['default_lang'];
		}
		$terms  = get_terms(
			array(
				'taxonomy'   => 'post_translations',
				'hide_empty' => false,
			)
		);
		$groups = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$map = self::polylang_map( $term->description );
			if ( ! $map || ! $default || empty( $map[ $default ] ) ) {
				continue;
			}
			$g = array(
				'orig' => (int) $map[ $default ],
				'tr'   => array(),
			);
			foreach ( $map as $l => $pid ) {
				if ( $l !== $default && is_numeric( $pid ) ) {
					$g['tr'][ str_replace( '_', '-', strtolower( $l ) ) ] = (int) $pid;
				}
			}
			$groups[] = $g;
		}
		return self::import_post_pairs( $groups );
	}

	/**
	 * The posts of one Polylang translation group.
	 *
	 * Polylang keeps them as a serialized array, "language => post ID", in a term description.
	 * It is read here as text, pair by pair: nothing is unserialized, so whatever the description
	 * holds can only ever become language codes and numbers.
	 *
	 * @param string $description Term description.
	 * @return array<string,int>
	 */
	public static function polylang_map( $description ) {
		if ( ! preg_match( '/^a:\d+:\{(.*)\}$/s', trim( (string) $description ), $m ) ) {
			return array();
		}
		// A nested array (Polylang Pro keeps synchronisation data in one) is not a "language => ID" pair.
		$body = $m[1];
		do {
			$body = (string) preg_replace( '/a:\d+:\{[^{}]*\}/', 'N;', $body, -1, $nested );
		} while ( $nested );
		$map = array();
		if ( preg_match_all( '/s:\d+:"([A-Za-z0-9_-]+)";(?:i:(\d+)|s:\d+:"(\d+)");/', $body, $pairs, PREG_SET_ORDER ) ) {
			foreach ( $pairs as $pair ) {
				$map[ $pair[1] ] = (int) ( '' !== $pair[2] ? $pair[2] : $pair[3] );
			}
		}
		return $map;
	}
}
