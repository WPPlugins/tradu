<?php
/**
 * Per-page control: exclude a page from some languages, edit translated slugs,
 * jump to the visual editor.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Metabox {

	public static function hooks() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
	}

	public static function add() {
		if ( ! tradupress()->settings->extra_langs() || ! TraduPress_Roles::can_translate() ) {
			return;
		}
		foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}
			add_meta_box( 'tradupress-box', __( 'Translations', 'tradu' ), array( __CLASS__, 'render' ), $pt, 'side', 'default' );
		}
	}

	public static function render( WP_Post $post ) {
		$s       = tradupress()->settings;
		$exclude = (array) get_post_meta( $post->ID, '_tradupress_exclude', true );
		$router  = tradupress()->router;
		$link    = get_permalink( $post );
		wp_nonce_field( 'tradupress_box', 'tradupress_box_nonce' );
		echo '<div class="tdp-box">';
		foreach ( $s->extra_langs() as $l ) {
			$slug = TraduPress_Slugs::get( 'post', $post->ID, $l );
			echo '<fieldset class="tdp-box-lang"><legend><strong>' . esc_html( TraduPress_Languages::name( $l, true ) ) . '</strong></legend>';
			echo '<label><input type="checkbox" name="tradupress_translate[]" value="' . esc_attr( $l ) . '" ' . checked( ! in_array( $l, $exclude, true ), true, false ) . '> ' . esc_html__( 'Translate this page', 'tradu' ) . '</label>';
			$cov = 'publish' === $post->post_status ? TraduPress_Seo::coverage( $post->ID, $l ) : null;
			if ( null !== $cov ) {
				$indexed = TraduPress_Seo::lang_indexable( $post->ID, $l );
				echo '<span class="tdp-box-cov"><span class="tdp-bar"><span style="width:' . (int) $cov . '%"></span></span> ' . (int) $cov . '% · ' . ( $indexed ? esc_html__( 'indexed by search engines', 'tradu' ) : esc_html__( 'noindex until translated', 'tradu' ) ) . '</span>';
			}
			if ( $s->get( 'slug_translation' ) && 'publish' === $post->post_status ) {
				echo '<label class="tdp-box-slug">' . esc_html__( 'URL slug', 'tradu' ) . ' <input type="text" name="tradupress_slug[' . esc_attr( $l ) . ']" value="' . esc_attr( $slug ) . '" placeholder="' . esc_attr( $post->post_name ) . '"></label>';
			}
			if ( 'publish' === $post->post_status && $link ) {
				echo '<a href="' . esc_url( add_query_arg( 'tradupress_editor', '1', $router->localize_url( $link, $l ) ) ) . '" target="_blank">' . esc_html__( 'Translate visually ↗', 'tradu' ) . '</a>';
			}
			echo '</fieldset>';
		}
		echo '<p class="description">' . esc_html__( 'Unticked: the page stays in the original language for that language and gets noindex there.', 'tradu' ) . '</p></div>';
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['tradupress_box_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['tradupress_box_nonce'] ), 'tradupress_box' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$langs   = tradupress()->settings->extra_langs();
		$on      = isset( $_POST['tradupress_translate'] ) ? array_map( 'sanitize_key', (array) $_POST['tradupress_translate'] ) : array();
		$exclude = array_values( array_diff( $langs, $on ) );
		if ( $exclude ) {
			update_post_meta( $post_id, '_tradupress_exclude', $exclude );
		} else {
			delete_post_meta( $post_id, '_tradupress_exclude' );
		}
		$slugs = isset( $_POST['tradupress_slug'] ) && is_array( $_POST['tradupress_slug'] ) ? map_deep( wp_unslash( $_POST['tradupress_slug'] ), 'sanitize_title' ) : array();
		foreach ( $slugs as $l => $slug ) {
			$l    = sanitize_key( $l );
			if ( ! is_string( $slug ) || '' === $slug || ! in_array( $l, $langs, true ) || ! TraduPress_Roles::can_translate( $l ) ) {
				continue;
			}
			if ( $slug !== TraduPress_Slugs::get( 'post', $post_id, $l ) ) {
				TraduPress_Slugs::set( 'post', $post_id, $post->post_name, $l, $slug, 'manual' );
			}
		}
		foreach ( $langs as $l ) {
			tradupress()->store->bump_gen( $l );
		}
	}
}
