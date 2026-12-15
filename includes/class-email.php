<?php
/**
 * Customer e-mails in the customer's language (WooCommerce order e-mails, account e-mails).
 *
 * Admin e-mails always stay in the site language. Missing strings are translated on the
 * spot (budget-capped) because an e-mail is sent once and cannot wait for the queue.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Email {

	/** @var string Language for the e-mail being built. */
	private static $lang = '';

	public static function hooks() {
		if ( ! tradupress()->settings->get( 'translate_customer_emails' ) ) {
			return;
		}
		add_action( 'woocommerce_email_header', array( __CLASS__, 'wc_header' ), 1, 2 );
		add_filter( 'woocommerce_email_subject_customer_processing_order', array( __CLASS__, 'noop' ) );
		add_filter( 'wp_mail', array( __CLASS__, 'wp_mail' ), 5 );
		add_action( 'woocommerce_email_sent', array( __CLASS__, 'reset' ) );
	}

	public static function noop( $v ) {
		return $v;
	}

	/** @var string[] Personal values of the order/customer the current e-mail is about. */
	private static $pii = array();

	/** Customer-data blocks in WooCommerce e-mails: never segmented. */
	const PII_SELECTORS = array( '#addresses', 'address', '.address', '#customer_details', '.customer-details', '.td-customer-details' );

	public static function reset() {
		self::$lang = '';
		self::$pii  = array();
	}

	/** Collect the personal values of an order or user, so they can be masked. */
	private static function collect_pii( $obj ) {
		$vals = array();
		if ( is_object( $obj ) && method_exists( $obj, 'get_billing_email' ) ) {
			foreach ( array( 'billing', 'shipping' ) as $t ) {
				// No state / country: they only appear inside the (already excluded) address block, are not
				// identifying on their own, and short codes like "CA" or "IN" would collide with real words.
				foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'phone', 'email' ) as $f ) {
					$m = 'get_' . $t . '_' . $f;
					if ( method_exists( $obj, $m ) ) {
						$vals[] = (string) $obj->$m();
					}
				}
			}
			if ( method_exists( $obj, 'get_customer_note' ) ) {
				$vals[] = (string) $obj->get_customer_note();
			}
		} elseif ( $obj instanceof WP_User ) {
			$vals = array( $obj->display_name, $obj->user_login, $obj->user_email, $obj->first_name, $obj->last_name );
		}
		// WooCommerce prints a value the way WordPress formats text: an order note line by line,
		// with curly quotes and dashes (wptexturize()). Each line, and that form of it, is a
		// value of its own, so the masking finds it however it is printed.
		$forms = array();
		foreach ( $vals as $v ) {
			foreach ( array_merge( array( $v ), preg_split( '/\R/u', (string) $v ) ) as $line ) {
				$line = trim( (string) $line );
				if ( '' === $line ) {
					continue;
				}
				$fancy   = wptexturize( $line );
				$forms[] = $line;
				$forms[] = $fancy;
				$forms[] = html_entity_decode( $fancy, ENT_QUOTES, 'UTF-8' );
			}
		}
		$vals = array_values(
			array_unique(
				array_filter(
					$forms,
					static function ( $v ) {
						// One character is enough for a name written in a script other than
						// Latin (伟); a single Latin letter or digit would match ordinary words.
						return mb_strlen( $v ) >= 2 || ( 1 === mb_strlen( $v ) && ! preg_match( '/^[\x00-\x7F]$/', $v ) );
					}
				)
			)
		);
		usort(
			$vals,
			static function ( $a, $b ) {
				return mb_strlen( $b ) - mb_strlen( $a );
			}
		);
		self::$pii = $vals;
	}

	/** Does a plain text contain one of the current e-mail's personal values (or look personal)? */
	private static function has_pii( $text ) {
		$re = self::pii_regex();
		if ( $re && preg_match( $re, $text ) ) {
			return true;
		}
		return TraduPress_Translator::looks_personal( $text );
	}

	/**
	 * One regex for all personal values of the current e-mail:
	 *  - whole tokens only (Unicode-aware): "CA" never matches inside "Cash", "94105" never inside "1941050";
	 *  - values shorter than 4 characters match case-sensitively ("Al" not "al"), longer ones in any case;
	 *  - longest first, so a first name inside an e-mail address is wrapped once, never nested.
	 *
	 * @return string|null
	 */
	private static function pii_regex() {
		if ( ! self::$pii ) {
			return null;
		}
		$alts = array();
		foreach ( self::$pii as $v ) {
			foreach ( array_unique( array( $v, esc_html( $v ) ) ) as $form ) {
				$q      = preg_quote( $form, '/' );
				$alts[] = array( mb_strlen( $form ) < 4 ? '(?-i:' . $q . ')' : $q, strlen( $form ) );
			}
		}
		usort(
			$alts,
			static function ( $a, $b ) {
				return $b[1] - $a[1];
			}
		);
		return '/(?<![\p{L}\p{N}])(?:' . implode( '|', array_column( $alts, 0 ) ) . ')(?![\p{L}\p{N}])/iu';
	}

	/**
	 * Wrap the customer's personal values in the e-mail body as never-translate spans:
	 * "Hi Zed," becomes the reusable segment "Hi <1/>," and the name is never stored or sent.
	 * Only text nodes are touched, never attributes (mailto: links stay intact).
	 */
	private static function mask_pii( $html ) {
		if ( ! self::$pii ) {
			return $html;
		}
		$re  = self::pii_regex();
		$out = '';
		foreach ( TraduPress_Html::tokenize( $html ) as $t ) {
			$out .= 'text' !== $t['t'] ? $t['s'] : preg_replace_callback(
				$re,
				static function ( $m ) {
					return '<span class="notranslate">' . $m[0] . '</span>';
				},
				$t['s']
			);
		}
		return $out;
	}

	public static function set_lang( $lang ) {
		self::$lang = in_array( $lang, tradupress()->settings->extra_langs(), true ) ? $lang : '';
	}

	public static function wc_header( $heading, $email = null ) {
		if ( ! $email || ! is_object( $email ) || ! method_exists( $email, 'is_customer_email' ) || ! $email->is_customer_email() ) {
			self::$lang = '';
			return;
		}
		$lang = '';
		$obj  = isset( $email->object ) ? $email->object : null;
		if ( is_object( $obj ) && method_exists( $obj, 'get_meta' ) ) {
			$lang = (string) $obj->get_meta( '_tradupress_lang' );
			if ( ! $lang && method_exists( $obj, 'get_customer_id' ) && $obj->get_customer_id() ) {
				$lang = (string) get_user_option( 'tradupress_lang', (int) $obj->get_customer_id() );
			}
		} elseif ( $obj instanceof WP_User ) {
			$lang = (string) get_user_option( 'tradupress_lang', (int) $obj->ID );
		}
		self::collect_pii( $obj );
		self::set_lang( $lang );
	}

	public static function wp_mail( $args ) {
		$lang = self::$lang;
		if ( ! $lang ) {
			return $args;
		}
		self::$lang = '';
		try {
			if ( ! empty( $args['subject'] ) && ! self::has_pii( $args['subject'] ) ) {
				$args['subject'] = self::translate_text( $args['subject'], $lang, true, true );
			}
			if ( ! empty( $args['message'] ) && is_string( $args['message'] ) ) {
				$args['message'] = false !== strpos( $args['message'], '<' )
					? self::translate_html( $args['message'], $lang, true, true, true )
					: self::translate_lines( $args['message'], $lang );
			}
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'email: ' . $e->getMessage() );
		}
		self::$pii = array();
		return $args;
	}

	/**
	 * Translate an HTML fragment (no page cache, no fuzzy, optional on-the-spot MT).
	 */
	public static function translate_html( $html, $lang, $rewrite_urls = true, $translate_missing = false, $private = false ) {
		$plugin = tradupress();
		$sel    = $plugin->settings->lines( 'excluded_selectors' );
		if ( $private ) {
			// Customer e-mail: personal values become opaque placeholders, address blocks are skipped.
			$html = self::mask_pii( $html );
			$sel  = array_merge( $sel, self::PII_SELECTORS, TraduPress_Translator::PII_SELECTORS );
		}
		$doc = new TraduPress_Html( $html, $sel );
		if ( ! $doc->units ) {
			return $html;
		}
		$sources = array();
		foreach ( $doc->units as $u ) {
			$sources[ $u['hash'] ] = $u['source'];
		}
		$tr = self::resolve( $sources, $lang, $translate_missing, $private );
		$cb = null;
		if ( $rewrite_urls ) {
			$router = $plugin->router;
			$cb     = static function ( $tag, $name ) use ( $router, $lang ) {
				return TraduPress_Translator::rewrite_tag( $tag, $name, $lang, $router );
			};
		}
		return $doc->render( $tr, $cb );
	}

	public static function translate_text( $text, $lang, $translate_missing = true, $private = false ) {
		$src = TraduPress_Html::normalize_ws( $text );
		if ( ! TraduPress_Html::has_letters( $src ) ) {
			return $text;
		}
		$h  = TraduPress_Html::hash( $src );
		$tr = self::resolve( array( $h => $src ), $lang, $translate_missing, $private );
		return isset( $tr[ $h ] ) ? TraduPress_Html::plain( $tr[ $h ] ) : $text;
	}

	private static function translate_lines( $text, $lang ) {
		$lines = preg_split( '/(\r\n|\n)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$src   = array();
		foreach ( $lines as $l ) {
			$n = TraduPress_Html::normalize_ws( $l );
			if ( TraduPress_Html::has_letters( $n ) && ! self::has_pii( $n ) ) {
				$src[ TraduPress_Html::hash( $n ) ] = $n;
			}
		}
		$tr = self::resolve( $src, $lang, true, true );
		foreach ( $lines as $i => $l ) {
			$h = TraduPress_Html::hash( TraduPress_Html::normalize_ws( $l ) );
			if ( isset( $tr[ $h ] ) ) {
				$lines[ $i ] = TraduPress_Html::plain( $tr[ $h ] );
			}
		}
		return implode( '', $lines );
	}

	/**
	 * @return array hash => translation
	 */
	private static function resolve( array $sources, $lang, $translate_missing, $private = false ) {
		$store = tradupress()->store;
		$found = $store->lookup( array_keys( $sources ), $lang );
		$tr     = array();
		$need   = array();
		$review = TraduPress_Translator::review_required( $lang );
		foreach ( $sources as $h => $src ) {
			if ( isset( $found[ $h ] ) && null !== $found[ $h ]['translation'] ) {
				if ( $review && TraduPress_Store::MACHINE === (int) $found[ $h ]['status'] ) {
					continue; // Awaiting approval: keep the original text.
				}
				$tr[ $h ] = $found[ $h ]['translation'];
			} else {
				$need[ $h ] = $src;
			}
		}
		if ( $private ) {
			// Safety net: anything that still looks personal is never stored nor sent to an engine.
			foreach ( $need as $h => $src ) {
				if ( self::has_pii( TraduPress_Html::plain( $src ) ) ) {
					unset( $need[ $h ] );
				}
			}
		}
		if ( $need && $translate_missing ) {
			$ids = $store->ensure( $need, 'email' );
			if ( tradupress()->settings->is_auto_lang( $lang ) ) {
				$res = tradupress()->queue->translate_ids( array_values( $ids ), $lang );
				if ( ! is_wp_error( $res ) && $res['translated'] ) {
					$again = $store->lookup( array_keys( $need ), $lang );
					foreach ( $again as $h => $row ) {
						if ( null !== $row['translation'] ) {
							$tr[ $h ] = $row['translation'];
						}
					}
				}
			}
		}
		return $tr;
	}
}
