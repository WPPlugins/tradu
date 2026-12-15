<?php
/**
 * Block editor integration:
 *  - "Language switcher" block (works in block themes / Site Editor headers).
 *  - A "Languages" panel on EVERY block: show the block only in, or hide it from, chosen languages.
 *  - [tradupress_lang only="fr,de"]…[/tradupress_lang] / [tradupress_lang not="fr"]…[/tradupress_lang] shortcode for classic content.
 *  - CSS classes tdp-only-fr / tdp-hide-fr on any element (page builders: Elementor, Divi, Bricks…).
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Blocks {

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register' ), 20 );
		add_filter( 'render_block', array( __CLASS__, 'render_block' ), 5, 2 );
		add_shortcode( 'tradupress_lang', array( __CLASS__, 'shortcode' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_assets' ) );
		// The editor adds tdpLangs/tdpMode to every block; the server must know them too, or
		// server-rendered block previews (ServerSideRender) reject the unknown attributes.
		add_filter( 'register_block_type_args', array( __CLASS__, 'block_args' ), 10, 2 );
	}

	public static function block_args( $args, $name ) {
		$args['attributes'] = isset( $args['attributes'] ) && is_array( $args['attributes'] ) ? $args['attributes'] : array();
		$args['attributes'] += array(
			'tdpLangs' => array(
				'type'    => 'array',
				'default' => array(),
				'items'   => array( 'type' => 'string' ),
			),
			'tdpMode'  => array(
				'type'    => 'string',
				'default' => 'only',
			),
		);
		return $args;
	}

	public static function register() {
		wp_register_style( 'tradupress-switcher', TRADUPRESS_URL . 'assets/switcher.css', array(), TRADUPRESS_VERSION );
		register_block_type(
			'tradupress/switcher',
			array(
				'api_version'     => 2,
				'style'           => 'tradupress-switcher',
				'title'           => __( 'Language switcher', 'tradu' ),
				'category'        => 'widgets',
				'icon'            => 'translation',
				'attributes'      => array(
					'style' => array(
						'type'    => 'string',
						'default' => 'dropdown',
					),
					'names' => array(
						'type'    => 'string',
						'default' => 'native',
					),
				),
				'supports'        => array(
					'align'      => array( 'left', 'right', 'center' ),
					'html'       => false,
					'spacing'    => array( 'margin' => true, 'padding' => true ),
					'typography' => array( 'fontSize' => true ),
				),
				'render_callback' => static function ( $atts ) {
					return TraduPress_Switcher::render(
						array(
							'style' => isset( $atts['style'] ) ? $atts['style'] : 'dropdown',
							'names' => isset( $atts['names'] ) ? $atts['names'] : 'native',
						)
					);
				},
			)
		);
	}

	public static function editor_assets() {
		$langs = array();
		foreach ( tradupress()->settings->all_langs() as $l ) {
			$langs[] = array(
				'value' => $l,
				'label' => TraduPress_Languages::name( $l ),
			);
		}
		wp_enqueue_script( 'tradupress-blocks', TRADUPRESS_URL . 'assets/blocks.js', array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-hooks', 'wp-compose', 'wp-server-side-render', 'wp-i18n' ), TRADUPRESS_VERSION, true );
		wp_localize_script( 'tradupress-blocks', 'tradupressBlocks', array( 'langs' => $langs ) );
		wp_set_script_translations( 'tradupress-blocks', 'tradu' );
	}

	/** Is $lang allowed by an only/not list? */
	public static function visible( $lang, $only, $not ) {
		$only = array_filter( array_map( 'trim', is_array( $only ) ? $only : explode( ',', (string) $only ) ) );
		$not  = array_filter( array_map( 'trim', is_array( $not ) ? $not : explode( ',', (string) $not ) ) );
		if ( $only && ! in_array( $lang, $only, true ) ) {
			return false;
		}
		return ! in_array( $lang, $not, true );
	}

	public static function render_block( $content, $block ) {
		if ( empty( $block['attrs']['tdpLangs'] ) || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $content;
		}
		$mode = isset( $block['attrs']['tdpMode'] ) && 'hide' === $block['attrs']['tdpMode'] ? 'hide' : 'only';
		$lang = tradupress()->router->current();
		$list = (array) $block['attrs']['tdpLangs'];
		$ok   = 'only' === $mode ? self::visible( $lang, $list, array() ) : self::visible( $lang, array(), $list );
		return $ok ? $content : '';
	}

	public static function shortcode( $atts, $content = '' ) {
		$atts = shortcode_atts(
			array(
				'only' => '',
				'not'  => '',
			),
			$atts
		);
		return self::visible( tradupress()->router->current(), $atts['only'], $atts['not'] ) ? wp_kses_post( do_shortcode( (string) $content ) ) : '';
	}

	/**
	 * Remove elements carrying tdp-only-xx / tdp-hide-xx classes that do not apply to $lang.
	 * Works on final HTML, so any builder can use it through its CSS-class field.
	 */
	public static function filter_html( $html, $lang ) {
		if ( false === strpos( $html, 'tdp-only-' ) && false === strpos( $html, 'tdp-hide-' ) ) {
			return $html;
		}
		$tokens = TraduPress_Html::tokenize( $html );
		$out    = '';
		$n      = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $tokens[ $i ];
			if ( 'tag' === $t['t'] && ! $t['c'] && preg_match( '/class\s*=\s*["\'][^"\']*\btdp-(only|hide)-/i', $t['s'] ) ) {
				$a       = TraduPress_Html::attrs( $t['s'] );
				$classes = isset( $a['class'] ) ? preg_split( '/\s+/', $a['class'] ) : array();
				$only    = array();
				$hide    = array();
				foreach ( $classes as $c ) {
					if ( preg_match( '/^tdp-only-([a-z\-]+)$/', $c, $m ) ) {
						$only[] = $m[1];
					} elseif ( preg_match( '/^tdp-hide-([a-z\-]+)$/', $c, $m ) ) {
						$hide[] = $m[1];
					}
				}
				if ( ! self::visible( $lang, $only, $hide ) ) {
					if ( $t['v'] ) {
						continue;
					}
					// Skip to the matching close tag.
					$depth = 0;
					for ( $j = $i + 1; $j < $n; $j++ ) {
						$u = $tokens[ $j ];
						if ( 'tag' !== $u['t'] || $u['n'] !== $t['n'] ) {
							continue;
						}
						if ( $u['c'] ) {
							if ( 0 === $depth ) {
								break;
							}
							$depth--;
						} elseif ( ! $u['v'] ) {
							$depth++;
						}
					}
					if ( $j < $n ) {
						$i = $j;
						continue;
					}
				}
			}
			$out .= $t['s'];
		}
		return $out;
	}
}
