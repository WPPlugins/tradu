<?php
/**
 * Byte-preserving HTML segmenter.
 *
 * Why not DOMDocument? It rewrites the whole page (HTML5 tags, inline scripts,
 * encodings, self-closing tags) which is a classic source of broken layouts and
 * broken page builders. This tokenizer only touches the exact bytes of the text
 * it translates; everything else is emitted unchanged.
 *
 * Sentences are kept whole: inline markup (bold, links, spans, images...) becomes
 * numbered placeholders, so "Read <b>our terms</b> first" is ONE segment:
 *   "Read <1>our terms</1> first"
 * The translator moves the placeholders where the grammar needs them, and the
 * original tags (with their current attributes) are put back on output.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Html {

	/** Inline elements that live inside a sentence. */
	const INLINE = array(
		'a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'data', 'del', 'dfn', 'em', 'font',
		'i', 'img', 'ins', 'label', 'mark', 'nobr', 'q', 's', 'small', 'span', 'strike', 'strong', 'sub',
		'sup', 'time', 'tt', 'u', 'wbr', 'abbr',
	);

	/** Inline elements whose content must never be translated (kept as an opaque placeholder). */
	const OPAQUE = array( 'code', 'kbd', 'samp', 'var' );

	/** Elements whose content is not HTML text (skipped entirely). */
	const RAW = array( 'script', 'style', 'textarea', 'svg', 'math', 'noscript', 'template', 'pre', 'xmp', 'iframe', 'object' );

	/** Raw elements that may sit inside a sentence (icons). */
	const RAW_INLINE = array( 'svg', 'math' );

	const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/** @var array[] */
	public $tokens = array();

	/** @var array[] Translatable units. */
	public $units = array();

	/** @var string Name of the nearest non-inline element (context of the current run). */
	private $ctx = '';

	/** @var bool Inside <body>? */
	private $in_body = false;

	/** @var array[] Parsed exclusion selectors. */
	private $selectors = array();

	/**
	 * @param string   $html      Page HTML.
	 * @param string[] $selectors Simple CSS selectors to exclude (.class, #id, tag, tag.class, [attr], [attr=value]).
	 */
	public function __construct( $html, array $selectors = array() ) {
		$this->selectors = self::parse_selectors( $selectors );
		$this->tokens    = self::tokenize( $html );
		$this->collapse_excluded();
		$this->collect();
	}

	/* --------------------------------------------------------------------- */
	/* Tokenizer                                                              */
	/* --------------------------------------------------------------------- */

	public static function tokenize( $html ) {
		$tokens = array();
		$len    = strlen( $html );
		$pos    = 0;
		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				$tokens[] = array( 't' => 'text', 's' => substr( $html, $pos ) );
				break;
			}
			if ( $lt > $pos ) {
				$tokens[] = array( 't' => 'text', 's' => substr( $html, $pos, $lt - $pos ) );
			}
			$next = substr( $html, $lt, 4 );
			if ( '<!--' === $next ) {
				$end      = strpos( $html, '-->', $lt + 4 );
				$end      = false === $end ? $len : $end + 3;
				$tokens[] = array( 't' => 'other', 's' => substr( $html, $lt, $end - $lt ) );
				$pos      = $end;
				continue;
			}
			if ( '<!' === substr( $next, 0, 2 ) || '<?' === substr( $next, 0, 2 ) ) {
				if ( 0 === strncasecmp( substr( $html, $lt, 9 ), '<![CDATA[', 9 ) ) {
					$end = strpos( $html, ']]>', $lt );
					$end = false === $end ? $len : $end + 3;
				} else {
					$end = strpos( $html, '>', $lt );
					$end = false === $end ? $len : $end + 1;
				}
				$tokens[] = array( 't' => 'other', 's' => substr( $html, $lt, $end - $lt ) );
				$pos      = $end;
				continue;
			}
			if ( preg_match( '/\G<(\/?)([a-zA-Z][a-zA-Z0-9:\-]*)(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/', $html, $m, 0, $lt ) ) {
				$tag   = $m[0];
				$name  = strtolower( $m[2] );
				$close = '/' === $m[1];
				$pos   = $lt + strlen( $tag );
				if ( ! $close && in_array( $name, self::RAW, true ) && '/>' !== substr( $tag, -2 ) ) {
					$end = stripos( $html, '</' . $name, $pos );
					if ( false === $end ) {
						$end = $len;
					} else {
						$gt  = strpos( $html, '>', $end );
						$end = false === $gt ? $len : $gt + 1;
					}
					$tokens[] = array(
						't'  => 'raw',
						's'  => substr( $html, $lt, $end - $lt ),
						'n'  => $name,
						'ol' => strlen( $tag ),
					);
					$pos      = $end;
					continue;
				}
				$tokens[] = array(
					't' => 'tag',
					's' => $tag,
					'n' => $name,
					'c' => $close,
					'v' => ! $close && ( in_array( $name, self::VOID, true ) || '/>' === substr( $tag, -2 ) ),
				);
				continue;
			}
			// A lone "<" in text.
			$tokens[] = array( 't' => 'text', 's' => '<' );
			$pos      = $lt + 1;
		}
		return $tokens;
	}

	/**
	 * Parse attributes of a tag string.
	 *
	 * @return array name => value (decoded)
	 */
	public static function attrs( $tag ) {
		$out = array();
		$tag = preg_replace( '/^<\/?[a-zA-Z][a-zA-Z0-9:\-]*/', '', $tag );
		if ( preg_match_all( '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $tag, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $m ) {
				$v = '';
				if ( isset( $m[4] ) && '' !== $m[4] ) {
					$v = $m[4];
				} elseif ( isset( $m[3] ) && '' !== $m[3] ) {
					$v = $m[3];
				} elseif ( isset( $m[2] ) ) {
					$v = $m[2];
				}
				$name = strtolower( $m[1] );
				if ( ! isset( $out[ $name ] ) ) {
					$out[ $name ] = html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}
		return $out;
	}

	/**
	 * Replace (only) the value of one attribute inside a tag string. Value is raw (unescaped).
	 */
	public static function set_attr( $tag, $name, $value ) {
		$esc     = htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
		$pattern = '/(\s' . preg_quote( $name, '/' ) . '\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+)/i';
		$done    = false;
		$out     = preg_replace_callback(
			$pattern,
			static function ( $m ) use ( $esc, &$done ) {
				if ( $done ) {
					return $m[0];
				}
				$done = true;
				return $m[1] . '"' . $esc . '"';
			},
			$tag,
			1
		);
		if ( ! $done ) {
			// Attribute absent: append before the closing ">".
			$out = preg_replace( '/\s*(\/?)>$/', ' ' . $name . '="' . $esc . '"$1>', $tag, 1 );
		}
		return $out;
	}

	/* --------------------------------------------------------------------- */
	/* Exclusions                                                             */
	/* --------------------------------------------------------------------- */

	private static function parse_selectors( array $lines ) {
		$out = array();
		foreach ( $lines as $sel ) {
			$sel = trim( $sel );
			if ( '' === $sel ) {
				continue;
			}
			if ( preg_match( '/^([a-zA-Z0-9\-]*)((?:[.#][\w\-]+)*)(?:\[([\w\-:]+)(?:=["\']?([^"\'\]]*)["\']?)?\])?$/', $sel, $m ) ) {
				$s = array(
					'tag'   => strtolower( $m[1] ),
					'id'    => '',
					'class' => array(),
					'attr'  => isset( $m[3] ) ? strtolower( $m[3] ) : '',
					'val'   => isset( $m[4] ) ? $m[4] : null,
				);
				if ( preg_match_all( '/([.#])([\w\-]+)/', $m[2], $parts, PREG_SET_ORDER ) ) {
					foreach ( $parts as $p ) {
						if ( '#' === $p[1] ) {
							$s['id'] = $p[2];
						} else {
							$s['class'][] = $p[2];
						}
					}
				}
				$out[] = $s;
			}
		}
		return $out;
	}

	private function is_excluded( array $tok ) {
		$s = $tok['s'];
		// Quick reject: no attribute that could match.
		$maybe = false !== stripos( $s, 'translate' ) || false !== stripos( $s, 'data-tdp-skip' );
		if ( ! $maybe && $this->selectors ) {
			$maybe = true;
		}
		if ( ! $maybe ) {
			return false;
		}
		$a = self::attrs( $s );
		if ( isset( $a['translate'] ) && 'no' === strtolower( $a['translate'] ) ) {
			return true;
		}
		if ( isset( $a['data-no-translation'] ) || isset( $a['data-tdp-skip'] ) ) {
			return true;
		}
		$classes = isset( $a['class'] ) ? preg_split( '/\s+/', $a['class'] ) : array();
		if ( in_array( 'notranslate', $classes, true ) ) {
			return true;
		}
		foreach ( $this->selectors as $sel ) {
			if ( $sel['tag'] && $sel['tag'] !== $tok['n'] ) {
				continue;
			}
			if ( $sel['id'] && ( ! isset( $a['id'] ) || $a['id'] !== $sel['id'] ) ) {
				continue;
			}
			if ( $sel['class'] && array_diff( $sel['class'], $classes ) ) {
				continue;
			}
			if ( $sel['attr'] ) {
				if ( ! isset( $a[ $sel['attr'] ] ) ) {
					continue;
				}
				if ( null !== $sel['val'] && '' !== $sel['val'] && $a[ $sel['attr'] ] !== $sel['val'] ) {
					continue;
				}
			}
			if ( ! $sel['tag'] && ! $sel['id'] && ! $sel['class'] && ! $sel['attr'] ) {
				continue;
			}
			return true;
		}
		return false;
	}

	private function find_close( $i ) {
		$name  = $this->tokens[ $i ]['n'];
		$depth = 0;
		$n     = count( $this->tokens );
		for ( $j = $i + 1; $j < $n; $j++ ) {
			$t = $this->tokens[ $j ];
			if ( 'tag' !== $t['t'] || $t['n'] !== $name ) {
				continue;
			}
			if ( $t['c'] ) {
				if ( 0 === $depth ) {
					return $j;
				}
				$depth--;
			} elseif ( ! $t['v'] ) {
				$depth++;
			}
		}
		return -1;
	}

	/**
	 * Merge excluded elements and opaque inline elements (code, kbd...) into single tokens.
	 */
	private function collapse_excluded() {
		$out = array();
		$n   = count( $this->tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $this->tokens[ $i ];
			if ( 'tag' === $t['t'] && ! $t['c'] ) {
				$opaque   = in_array( $t['n'], self::OPAQUE, true );
				$excluded = $this->is_excluded( $t );
				if ( $excluded && $t['v'] ) {
					$t['x'] = true; // Void + excluded: do not touch its attributes.
					$out[]  = $t;
					continue;
				}
				if ( $opaque || $excluded ) {
					$j = $this->find_close( $i );
					if ( $j > $i ) {
						$s = '';
						for ( $k = $i; $k <= $j; $k++ ) {
							$s .= $this->tokens[ $k ]['s'];
						}
						$inline = $opaque || in_array( $t['n'], self::INLINE, true );
						$out[]  = array(
							't' => $inline ? 'opaque' : 'skip',
							's' => $s,
							'n' => $t['n'],
						);
						$i      = $j;
						continue;
					}
				}
			}
			if ( 'raw' === $t['t'] && $this->selectors && $this->is_excluded( array( 's' => substr( $t['s'], 0, $t['ol'] ), 'n' => $t['n'] ) ) ) {
				$t['x'] = true;
			}
			$out[] = $t;
		}
		$this->tokens = $out;
	}

	/* --------------------------------------------------------------------- */
	/* Unit collection                                                        */
	/* --------------------------------------------------------------------- */

	private function collect() {
		$run = array();
		foreach ( $this->tokens as $i => $t ) {
			switch ( $t['t'] ) {
				case 'text':
					$run[] = $i;
					break;
				case 'opaque':
					$run[] = $i;
					break;
				case 'tag':
					if ( ! $t['c'] && empty( $t['x'] ) ) {
						$this->collect_attrs( $i, $t['s'], $t['n'] );
					}
					if ( in_array( $t['n'], self::INLINE, true ) ) {
						$run[] = $i;
					} else {
						$this->flush( $run );
						if ( 'body' === $t['n'] && ! $t['c'] ) {
							$this->in_body = true;
						}
						$this->ctx = $t['c'] ? '' : $t['n'];
					}
					break;
				case 'raw':
					if ( empty( $t['x'] ) && in_array( $t['n'], array( 'textarea' ), true ) ) {
						$this->collect_attrs( $i, substr( $t['s'], 0, $t['ol'] ), $t['n'] );
					}
					if ( in_array( $t['n'], self::RAW_INLINE, true ) && $run ) {
						$run[] = $i;
					} else {
						$this->flush( $run );
					}
					break;
				default:
					$this->flush( $run );
			}
		}
		$this->flush( $run );
	}

	/** Translatable attributes for a tag. */
	public static function translatable_attrs( $name, array $a ) {
		$list = array( 'title', 'aria-label', 'aria-description' );
		switch ( $name ) {
			case 'link':
			case 'script':
			case 'style':
			case 'html':
			case 'head':
			case 'body':
				$list = array();
				break;
			case 'img':
			case 'area':
				$list[] = 'alt';
				break;
			case 'input':
				$type   = isset( $a['type'] ) ? strtolower( $a['type'] ) : 'text';
				$list[] = 'placeholder';
				if ( in_array( $type, array( 'submit', 'button', 'reset' ), true ) ) {
					$list[] = 'value';
				}
				if ( 'image' === $type ) {
					$list[] = 'alt';
				}
				break;
			case 'textarea':
				$list[] = 'placeholder';
				break;
			case 'optgroup':
			case 'track':
				$list[] = 'label';
				break;
			case 'meta':
				$key  = strtolower( isset( $a['name'] ) ? $a['name'] : ( isset( $a['property'] ) ? $a['property'] : '' ) );
				$list = array();
				if ( in_array( $key, array( 'description', 'og:title', 'og:description', 'og:site_name', 'og:image:alt', 'twitter:title', 'twitter:description', 'twitter:image:alt' ), true ) ) {
					$list[] = 'content';
				}
				break;
		}
		return apply_filters( 'tradupress_translatable_attributes', $list, $name, $a );
	}

	private function collect_attrs( $i, $tag, $name ) {
		// Quick reject: cheap strpos before parsing.
		if ( ! preg_match( '/\s(?:title|aria-label|aria-description|alt|placeholder|value|label|content)\s*=/i', $tag ) ) {
			return;
		}
		$a = self::attrs( $tag );
		foreach ( self::translatable_attrs( $name, $a ) as $attr ) {
			if ( ! isset( $a[ $attr ] ) ) {
				continue;
			}
			$src = self::normalize_ws( $a[ $attr ] );
			if ( ! self::has_letters( $src ) || strlen( $src ) > 5000 ) {
				continue;
			}
			$this->units[] = array(
				'kind'   => 'attr',
				'token'  => $i,
				'attr'   => $attr,
				'source' => $src,
				'hash'   => self::hash( $src ),
			);
		}
	}

	private function is_ws_text( $i ) {
		$t = $this->tokens[ $i ];
		return 'text' === $t['t'] && '' === trim( html_entity_decode( $t['s'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), " \t\n\r\0\x0B" );
	}

	private function is_voidish( $i ) {
		$t = $this->tokens[ $i ];
		return 'opaque' === $t['t'] || 'raw' === $t['t'] || ( 'tag' === $t['t'] && $t['v'] );
	}

	private function flush( array &$run ) {
		if ( ! $run ) {
			return;
		}
		$idx = $run;
		$run = array();
		$s   = 0;
		$e   = count( $idx ) - 1;

		// Peel wrapping / edge tags so the segment is just the sentence.
		for ( $guard = 0; $guard < 200; $guard++ ) {
			while ( $s <= $e && $this->is_ws_text( $idx[ $s ] ) ) {
				$s++;
			}
			while ( $e >= $s && $this->is_ws_text( $idx[ $e ] ) ) {
				$e--;
			}
			if ( $s > $e ) {
				return;
			}
			$first = $this->tokens[ $idx[ $s ] ];
			$last  = $this->tokens[ $idx[ $e ] ];
			if ( $this->is_voidish( $idx[ $s ] ) || ( 'tag' === $first['t'] && $first['c'] ) ) {
				$s++;
				continue;
			}
			if ( $this->is_voidish( $idx[ $e ] ) || ( 'tag' === $last['t'] && ! $last['c'] ) ) {
				$e--;
				continue;
			}
			if ( 'tag' === $first['t'] && 'tag' === $last['t'] && $first['n'] === $last['n'] && $this->pair_of( $idx, $s, $e ) === $e ) {
				$s++;
				$e--;
				continue;
			}
			break;
		}
		if ( $s > $e ) {
			return;
		}
		$slice = array_slice( $idx, $s, $e - $s + 1 );

		$unit = $this->build_unit( $slice );
		if ( $unit ) {
			$this->units[] = $unit;
			return;
		}
		// Unbalanced markup: fall back to translating each text node on its own.
		foreach ( $slice as $i ) {
			if ( 'text' === $this->tokens[ $i ]['t'] ) {
				$u = $this->build_unit( array( $i ) );
				if ( $u ) {
					$this->units[] = $u;
				}
			}
		}
	}

	/** Is this a full document (has <html> or <body>)? Fragments count as body. */
	private function saw_html() {
		static $cache = array();
		$k = spl_object_id( $this );
		if ( ! isset( $cache[ $k ] ) ) {
			$cache[ $k ] = false;
			foreach ( $this->tokens as $t ) {
				if ( 'tag' === $t['t'] && ( 'body' === $t['n'] || 'html' === $t['n'] ) ) {
					$cache[ $k ] = true;
					break;
				}
			}
		}
		return $cache[ $k ];
	}

	/** Index (within $idx) of the closing tag matching the opening tag at $s, or -1. */
	private function pair_of( array $idx, $s, $e ) {
		$name  = $this->tokens[ $idx[ $s ] ]['n'];
		$depth = 0;
		for ( $k = $s + 1; $k <= $e; $k++ ) {
			$t = $this->tokens[ $idx[ $k ] ];
			if ( 'tag' !== $t['t'] || $t['n'] !== $name || $t['v'] ) {
				continue;
			}
			if ( $t['c'] ) {
				if ( 0 === $depth ) {
					return $k;
				}
				$depth--;
			} else {
				$depth++;
			}
		}
		return -1;
	}

	/**
	 * Build a text unit from token indexes. Returns null when markup is unbalanced or there is no text.
	 */
	private function build_unit( array $slice ) {
		$src   = '';
		$ph    = array();
		$stack = array();
		$num   = 0;
		$text  = '';
		foreach ( $slice as $i ) {
			$t = $this->tokens[ $i ];
			if ( 'text' === $t['t'] ) {
				$dec   = html_entity_decode( $t['s'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$src  .= $dec;
				$text .= $dec;
				continue;
			}
			if ( 'tag' === $t['t'] && ! $t['v'] ) {
				if ( ! $t['c'] ) {
					$num++;
					$ph[ $num ] = array( 'o' => $i );
					$stack[]    = array( $num, $t['n'] );
					$src       .= '<' . $num . '>';
				} else {
					$top = array_pop( $stack );
					if ( ! $top || $top[1] !== $t['n'] ) {
						return null;
					}
					$ph[ $top[0] ]['c'] = $i;
					$src               .= '</' . $top[0] . '>';
				}
				continue;
			}
			// Void tag, opaque element or inline raw (svg).
			$num++;
			$ph[ $num ] = array( 'v' => $i );
			$src       .= '<' . $num . '/>';
		}
		if ( $stack ) {
			return null;
		}
		if ( ! self::has_letters( $text ) ) {
			return null;
		}
		// Leading/trailing whitespace stays outside the segment.
		$lead  = '';
		$trail = '';
		if ( preg_match( '/^[ \t\n\r\f]+/', $src, $m ) ) {
			$lead = $m[0];
		}
		if ( preg_match( '/[ \t\n\r\f]+$/', $src, $m ) ) {
			$trail = $m[0];
		}
		$norm = self::normalize_ws( $src );
		if ( '' === $norm || strlen( $norm ) > 20000 ) {
			return null;
		}
		return array(
			'kind'   => 'text',
			'ctx'    => $this->ctx,
			'body'   => $this->in_body || ! $this->saw_html(),
			'start'  => $slice[0],
			'end'    => $slice[ count( $slice ) - 1 ],
			'lead'   => $lead,
			'trail'  => $trail,
			'ph'     => $ph,
			'source' => $norm,
			'hash'   => self::hash( $norm ),
		);
	}

	/* --------------------------------------------------------------------- */
	/* Rendering                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Rebuild the HTML.
	 *
	 * @param array         $tr     hash => translation (placeholder text).
	 * @param callable|null $tag_cb fn( string $tag, string $name, int $index ): string — rewrite tags (URLs, lang...).
	 * @param callable|null $wrap   fn( string $html, array $unit, bool $translated ): string — editor wrapping.
	 * @return string
	 */
	public function render( array $tr, $tag_cb = null, $wrap = null ) {
		$mod  = array();
		$runs = array();
		// 1. Attribute translations first…
		foreach ( $this->units as $u ) {
			if ( 'attr' === $u['kind'] ) {
				if ( isset( $tr[ $u['hash'] ] ) ) {
					$i   = $u['token'];
					$cur = isset( $mod[ $i ] ) ? $mod[ $i ] : $this->tokens[ $i ]['s'];
					if ( 'raw' === $this->tokens[ $i ]['t'] ) {
						$ol        = $this->tokens[ $i ]['ol'];
						$mod[ $i ] = self::set_attr( substr( $cur, 0, $ol ), $u['attr'], $tr[ $u['hash'] ] ) . substr( $cur, $ol );
					} else {
						$mod[ $i ] = self::set_attr( $cur, $u['attr'], $tr[ $u['hash'] ] );
					}
				}
			} else {
				$runs[ $u['start'] ] = $u;
			}
		}
		// 2. …then tag rewrites (URLs, lang, per-language images), which see the translated tag
		// and may override it (a replacement image brings its own alt text).
		if ( $tag_cb ) {
			foreach ( $this->tokens as $i => $t ) {
				if ( 'tag' === $t['t'] && ! $t['c'] ) {
					$cur = isset( $mod[ $i ] ) ? $mod[ $i ] : $t['s'];
					$new = call_user_func( $tag_cb, $cur, $t['n'], $i );
					if ( $new !== $cur ) {
						$mod[ $i ] = $new;
					}
				}
			}
		}

		$out = '';
		$n   = count( $this->tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( isset( $runs[ $i ] ) ) {
				$u    = $runs[ $i ];
				$done = isset( $tr[ $u['hash'] ] );
				if ( $done ) {
					$html = self::render_text( $tr[ $u['hash'] ], $u['ph'], $this->tokens, $mod );
				} else {
					$html = '';
					for ( $k = $u['start']; $k <= $u['end']; $k++ ) {
						$html .= isset( $mod[ $k ] ) ? $mod[ $k ] : $this->tokens[ $k ]['s'];
					}
					// Keep original whitespace exactly when untranslated.
					$out .= $wrap ? call_user_func( $wrap, $html, $u, false ) : $html;
					$i    = $u['end'];
					continue;
				}
				if ( $wrap ) {
					$html = call_user_func( $wrap, $html, $u, true );
				}
				$out .= self::ws_html( $u['lead'] ) . $html . self::ws_html( $u['trail'] );
				$i    = $u['end'];
				continue;
			}
			$out .= isset( $mod[ $i ] ) ? $mod[ $i ] : $this->tokens[ $i ]['s'];
		}
		return $out;
	}

	private static function ws_html( $ws ) {
		return '' === $ws ? '' : ( false !== strpos( $ws, "\n" ) ? "\n" : ' ' );
	}

	/**
	 * Turn a placeholder translation into HTML with the page's current tags.
	 */
	public static function render_text( $translation, array $ph, array $tokens, array $mod = array() ) {
		$get   = static function ( $i ) use ( $tokens, $mod ) {
			return isset( $mod[ $i ] ) ? $mod[ $i ] : $tokens[ $i ]['s'];
		};
		$parts = preg_split( '/(<\/?\d+\/?>)/', $translation, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		$open  = array();
		foreach ( $parts as $p ) {
			if ( '' === $p ) {
				continue;
			}
			if ( preg_match( '/^<(\/?)(\d+)(\/?)>$/', $p, $m ) ) {
				$n = (int) $m[2];
				if ( ! isset( $ph[ $n ] ) ) {
					continue;
				}
				if ( isset( $ph[ $n ]['v'] ) ) {
					$out .= $get( $ph[ $n ]['v'] );
				} elseif ( '/' === $m[1] ) {
					if ( isset( $open[ $n ] ) ) {
						$out .= $get( $ph[ $n ]['c'] );
						unset( $open[ $n ] );
					}
				} elseif ( ! isset( $open[ $n ] ) && isset( $ph[ $n ]['c'] ) ) {
					$out       .= $get( $ph[ $n ]['o'] );
					$open[ $n ] = true;
				}
				continue;
			}
			$out .= htmlspecialchars( $p, ENT_NOQUOTES, 'UTF-8' );
		}
		foreach ( array_reverse( array_keys( $open ) ) as $n ) {
			$out .= $get( $ph[ $n ]['c'] );
		}
		return $out;
	}

	/* --------------------------------------------------------------------- */
	/* Helpers                                                                */
	/* --------------------------------------------------------------------- */

	public static function normalize_ws( $s ) {
		return trim( preg_replace( '/[ \t\n\r\f]+/', ' ', (string) $s ) );
	}

	public static function has_letters( $s ) {
		$s = preg_replace( '/<\/?\d+\/?>/', '', (string) $s );
		return (bool) preg_match( '/\p{L}/u', $s );
	}

	public static function hash( $normalized ) {
		return md5( $normalized );
	}

	/** Plain text of a placeholder string (for word counts, similarity). */
	public static function plain( $s ) {
		return trim( preg_replace( '/\s+/', ' ', preg_replace( '/<\/?\d+\/?>/', ' ', (string) $s ) ) );
	}

	public static function words( $s ) {
		return (int) preg_match_all( '/[\p{L}\p{N}]+/u', self::plain( $s ) );
	}

	/** Placeholder tokens present in a string, e.g. ["<1>","</1>","<2/>"]. */
	public static function placeholders( $s ) {
		preg_match_all( '/<\/?\d+\/?>/', (string) $s, $m );
		return $m[0];
	}

	/**
	 * Extract unique source strings from an HTML fragment (used by scans / edit tracking).
	 *
	 * @return array hash => source
	 */
	public static function extract( $html, array $selectors = array() ) {
		$doc = new self( $html, $selectors );
		$out = array();
		foreach ( $doc->units as $u ) {
			$out[ $u['hash'] ] = $u['source'];
		}
		return $out;
	}
}
