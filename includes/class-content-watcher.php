<?php
/**
 * Watches post edits so translations survive them.
 *
 * When a post is saved we compare the old and new content sentence by sentence.
 * Unchanged sentences keep their translation (same hash). Edited sentences inherit
 * the old translation as "Needs review" and, if auto-translation is on, ONLY those
 * sentences are re-translated (with the old translation as context).
 *
 * Only text that everybody may read is collected: the title, excerpt and content of
 * published posts, rendered the way a visitor who is not logged in gets them. The content
 * of a password-protected post is left out, the text of a draft is never stored, and when a
 * post stops being public its text stops counting as public everywhere on the site.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Content_Watcher {

	public static function hooks() {
		add_action( 'post_updated', array( __CLASS__, 'on_update' ), 20, 3 );
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_insert' ), 20, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete' ) );
		add_action( 'delete_term', array( __CLASS__, 'on_delete_term' ), 10, 1 );
	}

	/**
	 * Is another site of the network being worked on from this one (switch_to_blog())? The
	 * languages and settings loaded for this request are not that site's, so nothing is
	 * recorded for it from here; it records its own content when it is saved or visited there.
	 */
	private static function switched() {
		return is_multisite() && ms_is_switched();
	}

	private static function relevant( $post ) {
		if ( ! $post || self::switched() || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		return $type && $type->public && tradupress()->settings->extra_langs();
	}

	/**
	 * Source strings of a post (title, excerpt, rendered content), the way a visitor who is not
	 * logged in gets them.
	 *
	 * Posts are saved, and scans are started, by a logged-in editor: what a shortcode, a block or
	 * a title filter shows only to that person (or to members) must not be collected. The text is
	 * therefore put together without a current user, who is put back in every case, also when
	 * something that renders the post throws.
	 *
	 * @return array hash => source
	 */
	public static function sources( WP_Post $post ) {
		$user = get_current_user_id();
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $user ) {
			wp_set_current_user( 0 );
		}
		try {
			return self::visitor_sources( $post );
		} finally {
			if ( $user ) {
				wp_set_current_user( $user );
				// WordPress decides again, for the user it is given, whether saved content is
				// filtered: if something else had switched that off (or on) for this request, it
				// is put back the way it was.
				if ( ( false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) !== $kses ) {
					if ( $kses ) {
						kses_init_filters();
					} else {
						kses_remove_filters();
					}
				}
			}
		}
	}

	/**
	 * The source strings of a post, for the current user (see sources(), which calls this
	 * without one).
	 *
	 * A password-protected post shows its excerpt and content only to people who have the
	 * password: that text is not collected (the title is shown to everybody). A site that wants
	 * such posts translated automatically can allow it with the tradupress_collect_protected filter.
	 *
	 * @return array hash => source
	 */
	private static function visitor_sources( WP_Post $post ) {
		$html = '<h1>' . esc_html( $post->post_title ) . '</h1>';
		/**
		 * Filters whether the excerpt and content of a password-protected post are collected.
		 *
		 * @param bool    $collect Default false.
		 * @param WP_Post $post    The post.
		 */
		if ( '' === (string) $post->post_password || apply_filters( 'tradupress_collect_protected', false, $post ) ) {
			if ( '' !== $post->post_excerpt ) {
				$html .= '<div>' . wpautop( esc_html( $post->post_excerpt ) ) . '</div>';
			}
			$html .= '<div>' . self::render_content( $post ) . '</div>';
		}
		$title = TraduPress_Slugs::title_source(
			array(
				'type' => 'post',
				'id'   => $post->ID,
			)
		);
		$out   = TraduPress_Html::extract( $html, tradupress()->settings->lines( 'excluded_selectors' ) );
		if ( '' !== $title ) {
			$out[ TraduPress_Html::hash( $title ) ] = $title;
		}
		return $out;
	}

	/**
	 * The rendered content of a post. The post is made current only while its content is
	 * rendered; the one that was current before is put back in every case.
	 */
	private static function render_content( WP_Post $post ) {
		$backup = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$html   = '';
		ob_start();
		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the post is made current only to render its content, and put back below.
			$GLOBALS['post'] = $post;
			setup_postdata( $post );
			$html = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		} catch ( Throwable $e ) {
			$html = wpautop( $post->post_content );
		} finally {
			ob_end_clean();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back the post that was current before.
			$GLOBALS['post'] = $backup;
			if ( $backup ) {
				setup_postdata( $backup );
			}
		}
		return (string) $html;
	}

	/**
	 * A post is no longer public (unpublished, trashed, deleted, or closed with a password):
	 * its text stops counting as public everywhere, not only on its own page. The pages that
	 * listed it (they show its title) are read again before anything on them counts as public.
	 *
	 * @param WP_Post $post The post, with the wording it had while it was public.
	 */
	private static function hide( WP_Post $post ) {
		try {
			$store               = tradupress()->store;
			$open                = clone $post;
			$open->post_password = '';
			$ids                 = array_values( $store->ids( array_keys( self::sources( $open ) ) ) );
			$main                = get_post_meta( $post->ID, '_tradupress_main_ids', true );
			$title               = TraduPress_Html::extract( '<h1>' . esc_html( $post->post_title ) . '</h1>' );
			$store->unlink_everywhere( array_merge( $ids, is_array( $main ) ? $main : array() ), array_values( $store->ids( array_keys( $title ) ) ) );
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'watcher hide: ' . $e->getMessage() );
		}
	}

	/** A published post gets another status (draft, pending, private, trash, scheduled again). */
	public static function on_status( $new, $old, $post ) {
		if ( 'publish' === $old && 'publish' !== $new && $post instanceof WP_Post && self::relevant( $post ) ) {
			self::hide( $post );
		}
	}

	/** A published post is about to be deleted for good: while it still exists, its text stops being public. */
	public static function on_before_delete( $post_id ) {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status && self::relevant( $post ) ) {
			self::hide( $post );
		}
	}

	public static function on_update( $post_id, $after, $before ) {
		if ( ! self::relevant( $after ) ) {
			return;
		}
		if ( $after->post_name !== $before->post_name && $before->post_name ) {
			TraduPress_Slugs::original_changed( 'post', $post_id, $after->post_name );
		}
		$was     = 'publish' === $before->post_status;
		$changed = $after->post_content !== $before->post_content || $after->post_title !== $before->post_title || $after->post_excerpt !== $before->post_excerpt;
		if ( 'publish' !== $after->post_status ) {
			if ( $was && $changed ) {
				// on_status() saw the new wording: the one the post had while it was public goes too.
				self::hide( $before );
			}
			return;
		}
		$closed = '' === (string) $before->post_password && '' !== (string) $after->post_password;
		$opened = '' !== (string) $before->post_password && '' === (string) $after->post_password;
		if ( $was && ! $changed && ! $closed && ! $opened ) {
			return;
		}
		try {
			if ( $was && $closed ) {
				self::hide( $before );
			}
			$store   = tradupress()->store;
			$prio    = TraduPress_Queue::change_priority();
			$new     = self::sources( $after );
			// Only a post that was public has an earlier wording to compare with: the text of a
			// draft is never stored.
			$old     = $was ? self::sources( $before ) : array();
			$new_ids = $store->ensure( $new );
			self::remember_main( $post_id, $new_ids );
			$gone    = array_diff_key( $old, $new );
			$added   = array_diff_key( $new, $old );
			// Text that left the post is only looked up, never created here.
			$gone_ids = $gone ? $store->ids( array_keys( $gone ) ) : array();
			if ( $gone_ids && $added ) {
				$removed  = array();
				foreach ( $gone_ids as $h => $id ) {
					$removed[ $id ] = $gone[ $h ];
				}
				$add = array();
				foreach ( $added as $h => $src ) {
					if ( isset( $new_ids[ $h ] ) ) {
						$add[ $new_ids[ $h ] ] = $src;
					}
				}
				$n = TraduPress_Memory::carry_over( $removed, $add, $prio );
				if ( $n ) {
					TraduPress_Log::info( sprintf( 'Post %d edited: %d translation(s) carried over to edited sentences.', $post_id, $n ) );
				}
			}
			tradupress()->queue->enqueue_missing( $new_ids, $prio );
			if ( $gone_ids ) {
				// Text removed from the post is no longer public: not on its own page and not on
				// the pages that repeated it (lists, the front page). This happens now, not only
				// at the next visit; a page that still shows the text for another reason links
				// it again when it is next read.
				$store->unlink_everywhere( array_values( $gone_ids ) );
			}
			delete_transient( 'tradupress_disc_' . TraduPress_Translator::page_key_for( $post_id, '' ) );
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'watcher: ' . $e->getMessage() );
		}
	}

	public static function on_insert( $post_id, $post, $update, $before ) {
		if ( $update || ! self::relevant( $post ) || 'publish' !== $post->post_status ) {
			return;
		}
		try {
			$ids = tradupress()->store->ensure( self::sources( $post ) );
			self::remember_main( $post_id, $ids );
			tradupress()->queue->enqueue_missing( $ids, TraduPress_Queue::change_priority() );
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'watcher insert: ' . $e->getMessage() );
		}
	}

	/** Main-content string ids of a post: used for the "index only when translated" rule. */
	public static function remember_main( $post_id, array $ids ) {
		update_post_meta( $post_id, '_tradupress_main_ids', array_values( array_map( 'intval', $ids ) ) );
		delete_post_meta( $post_id, '_tradupress_cov' );
	}

	public static function on_delete( $post_id ) {
		if ( self::switched() ) {
			return;
		}
		TraduPress_Slugs::delete_object( 'post', $post_id );
		tradupress()->store->forget_post( $post_id );
	}

	public static function on_delete_term( $term_id ) {
		if ( self::switched() ) {
			return;
		}
		TraduPress_Slugs::delete_object( 'term', $term_id );
	}

	/**
	 * Scan published content without visiting pages (admin button / WP-CLI).
	 *
	 * @return array [posts, strings]
	 */
	public static function scan( $post_types = null, $limit = 500, $offset = 0 ) {
		$post_types = $post_types ? (array) $post_types : array_values( get_post_types( array( 'public' => true ) ) );
		$posts      = get_posts(
			array(
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$store      = tradupress()->store;
		$count      = 0;
		foreach ( $posts as $p ) {
			$src = self::sources( $p );
			$ids = $store->ensure( $src );
			self::remember_main( $p->ID, $ids );
			$store->record_page( TraduPress_Translator::page_key_for( $p->ID, '' ), get_permalink( $p ), $p->ID, '', array_values( $ids ) );
			tradupress()->queue->enqueue_missing( $ids );
			$count += count( $ids );
		}
		return array( count( $posts ), $count );
	}
}
