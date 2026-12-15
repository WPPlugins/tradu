<?php
/**
 * Media translation: a different image per language (banners with text, country-specific
 * packaging, legal badges). Set it on the attachment screen; the page output swaps
 * src/srcset (and uses the replacement's alt text) for that language.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Media {

	public static function hooks() {
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'fields' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save' ), 10, 2 );
	}

	public static function meta_key( $lang ) {
		return '_tradupress_media_' . $lang;
	}

	public static function fields( $fields, $post ) {
		if ( ! wp_attachment_is_image( $post ) ) {
			return $fields;
		}
		foreach ( tradupress()->settings->extra_langs() as $l ) {
			if ( ! TraduPress_Roles::can_translate( $l ) ) {
				continue; // Only translators of the language choose its image.
			}
			$val                         = (int) get_post_meta( $post->ID, self::meta_key( $l ), true );
			$fields[ 'tradupress_media_' . $l ] = array(
				/* translators: %s: language */
				'label' => sprintf( __( 'Image for %s', 'tradu' ), TraduPress_Languages::name( $l ) ),
				'input' => 'text',
				'value' => $val ? (string) $val : '',
				'helps' => __( 'Attachment ID of the replacement image (empty = same image).', 'tradu' ) . ( $val ? ' ' . wp_get_attachment_image( $val, array( 60, 60 ) ) : '' ),
			);
		}
		return $fields;
	}

	public static function save( $post, $attachment ) {
		foreach ( tradupress()->settings->extra_langs() as $l ) {
			$k = 'tradupress_media_' . $l;
			if ( ! isset( $attachment[ $k ] ) || ! TraduPress_Roles::can_translate( $l ) ) {
				continue;
			}
			$id  = absint( $attachment[ $k ] );
			$id  = $id && wp_attachment_is_image( $id ) && $id !== (int) $post['ID'] ? $id : 0;
			$old = (int) get_post_meta( $post['ID'], self::meta_key( $l ), true );
			if ( $id === $old ) {
				continue; // Nothing changed for this language: its cached pages stay.
			}
			if ( $id ) {
				update_post_meta( $post['ID'], self::meta_key( $l ), $id );
			} else {
				delete_post_meta( $post['ID'], self::meta_key( $l ) );
			}
			tradupress()->store->bump_gen( $l );
		}
		return $post;
	}

	/** @var array cache attachment => replacement */
	private static $map = array();

	/**
	 * Swap an <img> tag for the language's replacement image, if one is set.
	 */
	public static function swap_img( $tag, $lang ) {
		if ( ! preg_match( '/wp-image-(\d+)/', $tag, $m ) ) {
			return $tag;
		}
		$id  = (int) $m[1];
		$key = $lang . ':' . $id;
		if ( ! array_key_exists( $key, self::$map ) ) {
			self::$map[ $key ] = (int) get_post_meta( $id, self::meta_key( $lang ), true );
		}
		$rep = self::$map[ $key ];
		if ( ! $rep ) {
			return $tag;
		}
		$a    = TraduPress_Html::attrs( $tag );
		$size = 'full';
		if ( isset( $a['class'] ) && preg_match( '/\bsize-([\w\-]+)/', $a['class'], $sm ) ) {
			$size = $sm[1];
		}
		$src = wp_get_attachment_image_url( $rep, $size );
		if ( ! $src ) {
			return $tag;
		}
		$tag    = TraduPress_Html::set_attr( $tag, 'src', $src );
		$srcset = wp_get_attachment_image_srcset( $rep, $size );
		if ( isset( $a['srcset'] ) ) {
			$tag = $srcset ? TraduPress_Html::set_attr( $tag, 'srcset', $srcset ) : preg_replace( '/\ssrcset\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $tag );
		}
		$alt = get_post_meta( $rep, '_wp_attachment_image_alt', true );
		if ( '' !== (string) $alt ) {
			$tag = TraduPress_Html::set_attr( $tag, 'alt', $alt );
		}
		return str_replace( 'wp-image-' . $id, 'wp-image-' . $rep . ' tdp-media-' . $lang, $tag );
	}
}
