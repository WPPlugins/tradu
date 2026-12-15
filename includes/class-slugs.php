<?php
/**
 * Translated slugs (free). Generated from the translated title, editable, with history:
 * when a translated slug changes, the old URL 301-redirects to the new one.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Slugs {

	/** @var array lang => [ original => translated ] */
	private static $maps = array();

	/** @var array lang => [ translated => original ] */
	private static $rev = array();

	/** @var int auto generations this request */
	private static $generated = 0;

	/** Longest path, in segments, whose slugs are translated: no real address of a site is deeper. */
	const MAX_DEPTH = 16;

	/** Longest slug WordPress stores (posts.post_name and terms.slug are 200 characters). */
	const MAX_LENGTH = 200;

	/**
	 * Is a path too long to be an address of the site? Such a path is passed on as it is:
	 * its segments are not looked up, so the work for one request does not grow with the
	 * length of the address somebody typed.
	 *
	 * @param string[] $segments Path segments.
	 * @return bool
	 */
	public static function too_long( array $segments ) {
		if ( count( $segments ) > self::MAX_DEPTH ) {
			return true;
		}
		foreach ( $segments as $seg ) {
			if ( strlen( (string) $seg ) > 3 * self::MAX_LENGTH ) {
				return true; // 3 bytes per character: the percent-encoded form of a UTF-8 slug.
			}
		}
		return false;
	}

	/** @var array negative cache */
	private static $miss = array();

	private static function table() {
		return TraduPress_Installer::table( 'slugs' );
	}

	public static function map( $lang ) {
		if ( isset( self::$maps[ $lang ] ) ) {
			return self::$maps[ $lang ];
		}
		$key = 'tradupress_slugmap_' . $lang;
		$map = get_transient( $key );
		if ( ! is_array( $map ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT original, slug FROM %i WHERE lang = %s AND is_current = 1 ORDER BY id ASC', self::table(), $lang ), ARRAY_A );
			$map  = array();
			foreach ( (array) $rows as $r ) {
				if ( ! isset( $map[ $r['original'] ] ) ) {
					$map[ $r['original'] ] = $r['slug'];
				}
			}
			set_transient( $key, $map, DAY_IN_SECONDS );
		}
		// URL bases (/product/ → /produit/): posts/terms win if they really use that slug.
		foreach ( self::bases( $lang ) as $orig => $tr ) {
			if ( ! isset( $map[ $orig ] ) && ! in_array( $tr, $map, true ) ) {
				$map[ $orig ] = $tr;
			}
		}
		self::$maps[ $lang ] = $map;
		self::$rev[ $lang ]  = array_flip( $map );
		return $map;
	}

	/**
	 * Translated permalink bases for a language: manual overrides (Settings → URLs & SEO)
	 * plus WordPress / WooCommerce's own slug translations from the official language packs.
	 * Computed after plugins load and cached, so routing never needs gettext.
	 *
	 * @return array original base => translated base
	 */
	public static function bases( $lang ) {
		$cached = get_transient( 'tradupress_bases_' . $lang );
		$out    = is_array( $cached ) ? $cached : array();
		foreach ( tradupress()->settings->lines( 'url_bases' ) as $line ) {
			// "fr: product = produit"
			if ( preg_match( '/^([a-z\-]+)\s*:\s*([^=\s]+)\s*=\s*(\S+)$/i', $line, $m ) && strtolower( $m[1] ) === $lang ) {
				$out[ sanitize_title( $m[2] ) ] = sanitize_title( $m[3] );
			}
		}
		return $out;
	}

	/** Base slugs the site uses (original language). */
	public static function site_bases() {
		$b = array(
			'category' => trim( (string) get_option( 'category_base' ), '/' ),
			'tag'      => trim( (string) get_option( 'tag_base' ), '/' ),
		);
		$b = array_filter( $b ) + array(
			'category' => 'category',
			'tag'      => 'tag',
		);
		if ( function_exists( 'wc_get_permalink_structure' ) ) {
			$p = wc_get_permalink_structure();
			foreach ( array( 'product_base', 'category_base', 'tag_base', 'attribute_base' ) as $k ) {
				if ( ! empty( $p[ $k ] ) ) {
					$v = trim( preg_replace( '#%[^%]+%#', '', $p[ $k ] ), '/' );
					if ( '' !== $v && false === strpos( $v, '/' ) ) {
						$b[ 'wc_' . $k ] = $v;
					}
				}
			}
		}
		return $b;
	}

	/** (Re)build the cached base maps from the language packs. Runs on wp_loaded when missing. */
	public static function build_bases( $force = false ) {
		$s = tradupress()->settings;
		if ( ! $s->get( 'slug_translation' ) ) {
			return;
		}
		$site = self::site_bases();
		$defs = array(
			'category'         => array( 'category', 'slug', 'default' ),
			'tag'              => array( 'tag', 'slug', 'default' ),
			'wc_product_base'  => array( 'product', 'slug', 'woocommerce' ),
			'wc_category_base' => array( 'product-category', 'slug', 'woocommerce' ),
			'wc_tag_base'      => array( 'product-tag', 'slug', 'woocommerce' ),
		);
		foreach ( $s->extra_langs() as $lang ) {
			if ( ! $force && is_array( get_transient( 'tradupress_bases_' . $lang ) ) ) {
				continue;
			}
			$map    = array();
			$locale = TraduPress_Languages::locale( $lang );
			if ( function_exists( 'switch_to_locale' ) && switch_to_locale( $locale ) ) {
				foreach ( $site as $key => $orig ) {
					if ( ! isset( $defs[ $key ] ) || $orig !== $defs[ $key ][0] ) {
						continue; // Custom base: only manual overrides apply.
					}
					// Read the translation WordPress / WooCommerce ship for their own base slug
					// (these are their strings, not this plugin's, so no gettext call here).
					$tr = sanitize_title( get_translations_for_domain( $defs[ $key ][2] )->translate( $defs[ $key ][0], $defs[ $key ][1] ) );
					if ( '' !== $tr && $tr !== $orig ) {
						$map[ $orig ] = $tr;
					}
				}
				restore_previous_locale();
			}
			set_transient( 'tradupress_bases_' . $lang, $map, WEEK_IN_SECONDS );
			self::flush( $lang );
		}
	}

	public static function flush( $lang = null ) {
		$langs = $lang ? array( $lang ) : tradupress()->settings->extra_langs();
		foreach ( $langs as $l ) {
			delete_transient( 'tradupress_slugmap_' . $l );
			unset( self::$maps[ $l ], self::$rev[ $l ] );
		}
	}

	/**
	 * Canonical form of a path segment: the lowercase percent-encoded UTF-8 form WordPress
	 * uses for post_name / sanitize_title (Google rule #8). "Über" and "%C3%BCber" match.
	 */
	public static function norm( $seg ) {
		$dec = rawurldecode( (string) $seg );
		return preg_match( '/[^ -~]/', $dec ) ? strtolower( rawurlencode( $dec ) ) : $dec;
	}

	/** original slug -> translated slug (or null). */
	public static function translate_segment( $seg, $lang ) {
		$map = self::map( $lang );
		if ( isset( $map[ $seg ] ) ) {
			return $map[ $seg ];
		}
		return self::auto_generate( $seg, $lang );
	}

	/**
	 * translated slug -> ['original' => ..., 'history' => bool] or null.
	 */
	public static function original_segment( $seg, $lang ) {
		self::map( $lang );
		if ( isset( self::$rev[ $lang ][ $seg ] ) ) {
			return array(
				'original' => self::$rev[ $lang ][ $seg ],
				'history'  => false,
			);
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT original FROM %i WHERE lang = %s AND slug = %s AND is_current = 0 ORDER BY id DESC LIMIT 1', self::table(), $lang, $seg ), ARRAY_A );
		if ( $row ) {
			return array(
				'original' => $row['original'],
				'history'  => true,
			);
		}
		return null;
	}

	/**
	 * Create a translated slug from the translated title, when one exists.
	 */
	private static function neg( $lang ) {
		if ( ! isset( self::$miss[ $lang ] ) ) {
			$n                    = get_transient( 'tradupress_slugneg_' . $lang );
			self::$miss[ $lang ] = is_array( $n ) ? $n : array();
		}
		return self::$miss[ $lang ];
	}

	/** @var array lang => true: languages whose negative cache changed in this request. */
	private static $miss_dirty = array();

	private static function remember_miss( $seg, $lang ) {
		self::neg( $lang );
		if ( count( self::$miss[ $lang ] ) >= 5000 ) {
			return;
		}
		self::$miss[ $lang ][ $seg ] = 1;
		if ( ! self::$miss_dirty ) {
			// Saved once, when the request ends: not once for every slug that was not found.
			add_action( 'shutdown', array( __CLASS__, 'save_misses' ) );
		}
		self::$miss_dirty[ $lang ] = true;
	}

	/** Store the negative lookups of this request (on shutdown). */
	public static function save_misses() {
		foreach ( array_keys( self::$miss_dirty ) as $lang ) {
			if ( isset( self::$miss[ $lang ] ) ) {
				set_transient( 'tradupress_slugneg_' . $lang, self::$miss[ $lang ], HOUR_IN_SECONDS );
			}
		}
		self::$miss_dirty = array();
	}

	/** Forget negative lookups (called when translations change). */
	public static function forget_misses( $lang ) {
		delete_transient( 'tradupress_slugneg_' . $lang );
		unset( self::$miss[ $lang ], self::$miss_dirty[ $lang ] );
	}

	private static function auto_generate( $seg, $lang ) {
		$neg = self::neg( $lang );
		if ( isset( $neg[ $seg ] ) || self::$generated > 30 || strlen( (string) $seg ) > 3 * self::MAX_LENGTH || ! tradupress()->settings->get( 'slug_translation' ) ) {
			return null;
		}
		$obj = self::find_object( $seg );
		if ( ! $obj ) {
			self::remember_miss( $seg, $lang );
			return null;
		}
		$source = self::title_source( $obj );
		if ( '' === $source ) {
			return null;
		}
		$store = tradupress()->store;
		$hash  = TraduPress_Html::hash( $source );
		$found = $store->lookup( array( $hash ), $lang );
		if ( empty( $found[ $hash ]['translation'] ) ) {
			self::remember_miss( $seg, $lang );
			// Make sure the title gets translated so the slug can follow - but never because a bot
			// crawled a link (bots must not create strings or spend machine-translation credits).
			if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! current_user_can( 'edit_posts' ) && TraduPress_Compat::is_bot() ) {
				return null;
			}
			$ids = $store->ensure( array( $hash => $source ) );
			if ( isset( $ids[ $hash ] ) && tradupress()->settings->is_auto_lang( $lang ) ) {
				$store->enqueue( array( $ids[ $hash ] ), $lang );
			}
			return null;
		}
		$slug = sanitize_title( TraduPress_Html::plain( $found[ $hash ]['translation'] ) );
		if ( '' === $slug || $slug === $seg ) {
			self::remember_miss( $seg, $lang );
			return null;
		}
		self::$generated++;
		return self::set( $obj['type'], $obj['id'], $seg, $lang, $slug, 'auto' );
	}

	/** @return array|null ['type'=>'post'|'term','id'=>int] */
	public static function find_object( $slug ) {
		global $wpdb;
		$types = get_post_types( array( 'public' => true ) );
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %s placeholders (one per post type), all values passed to prepare().
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_status = %s AND post_type IN (' . $placeholders . ') LIMIT 1', array_merge( array( $wpdb->posts, $slug, 'publish' ), array_values( $types ) ) ) );
		if ( $id ) {
			return array(
				'type' => 'post',
				'id'   => (int) $id,
			);
		}
		// Only taxonomies with public pages: the name of a menu, or a term of an internal
		// taxonomy, is not the title of a page of the site.
		$taxes = array_values( get_taxonomies( array( 'public' => true ) ) );
		if ( ! $taxes ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s placeholders (one per value), all values passed to prepare(). A one-row lookup by slug across the public taxonomies.
		$tid = $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i t JOIN %i tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxes ), '%s' ) ) . ') LIMIT 1', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, $slug ), $taxes ) ) );
		if ( $tid ) {
			return array(
				'type' => 'term',
				'id'   => (int) $tid,
			);
		}
		return null;
	}

	/** Normalized source string of an object's title (matches what the page shows). */
	public static function title_source( array $obj ) {
		if ( 'post' === $obj['type'] ) {
			$t = get_the_title( $obj['id'] );
		} else {
			$term = get_term( $obj['id'] );
			$t    = $term && ! is_wp_error( $term ) ? $term->name : '';
		}
		return TraduPress_Html::normalize_ws( html_entity_decode( wp_strip_all_tags( (string) $t ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Set the translated slug of an object. Previous slug is kept as history (301).
	 *
	 * @return string The slug actually stored (made unique).
	 */
	public static function set( $type, $id, $original, $lang, $slug, $source = 'manual' ) {
		global $wpdb;
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return '';
		}
		// Unique within the language (against other objects' current slugs and other originals).
		$base = $slug;
		$n    = 2;
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$clash = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE lang = %s AND slug = %s AND is_current = 1 AND NOT (object_type = %s AND object_id = %d) LIMIT 1', self::table(), $lang, $slug, $type, $id ) );
			if ( ! $clash && ! self::find_object_other( $slug, $type, $id ) ) {
				break;
			}
			$slug = $base . '-' . $n++;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$current = $wpdb->get_row( $wpdb->prepare( 'SELECT id, slug FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s AND is_current = 1', self::table(), $type, $id, $lang ), ARRAY_A );
		if ( $current && $current['slug'] === $slug ) {
			return $slug;
		}
		if ( $current ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->update( self::table(), array( 'is_current' => 0 ), array( 'id' => $current['id'] ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'lang'        => $lang,
				'slug'        => $slug,
				'is_current'  => 0,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->insert(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'original'    => $original,
				'lang'        => $lang,
				'slug'        => $slug,
				'is_current'  => 1,
				'source'      => $source,
				'created'     => current_time( 'mysql', true ),
			)
		);
		self::flush( $lang );
		tradupress()->store->bump_gen( $lang );
		return $slug;
	}

	/** A different post/term already uses this slug as its original slug? */
	private static function find_object_other( $slug, $type, $id ) {
		$o = self::find_object( $slug );
		return $o && ! ( $o['type'] === $type && $o['id'] === (int) $id );
	}

	public static function get( $type, $id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s AND is_current = 1', self::table(), $type, $id, $lang ) );
	}

	/** Original slug changed: translated URLs stay the same, just remap. */
	public static function original_changed( $type, $id, $new_original ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->update(
			self::table(),
			array( 'original' => $new_original ),
			array(
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
		self::flush();
	}

	public static function delete_object( $type, $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
		self::flush();
	}
}
