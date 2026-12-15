<?php
/**
 * Tradu Cloud: the automatic-translation service behind Tradu.
 *
 * The plugin sends only the text segments to translate (with numbered placeholders for inline
 * markup), the language pair, the glossary and the style instructions. Customer data is masked
 * before anything is sent. Usage, plans and the monthly free allowance are handled server-side.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Engine_Cloud extends TraduPress_Engine {

	/** Error codes after which the queue must stop without marking items as failed. */
	const PAUSE_CODES = array( 'tradupress_cloud_quota', 'tradupress_cloud_rate', 'tradupress_cloud_auth', 'tradupress_cloud_unavailable', 'tradupress_cloud_daily', 'tradupress_cloud_admission', 'tradupress_pacing' );

	/** Transient holding the connect proof while an exchange is in flight. */
	const PROOF = 'tradupress_connect_proof';

	/** Target engine time per request: the engine is shared, so no request should hold it long. */
	const TARGET_SECONDS = 20;

	/** Characters per second assumed before the first answer says otherwise (about 15 words/s). */
	const DEFAULT_CHARS_PER_SECOND = 100;

	/** Customer dashboard and connect page. */
	const DASHBOARD = 'https://cloud.tradupress.com';

	public static function api_base() {
		// The constant exists for Tradu's own staging/development servers.
		$base = defined( 'TRADUPRESS_CLOUD_API' ) ? TRADUPRESS_CLOUD_API : 'https://api.tradupress.com/v1';
		return untrailingslashit( (string) $base );
	}

	/** Where site owners create an account / connect a site. */
	public static function connect_url( $return_url, $state ) {
		$base = defined( 'TRADUPRESS_CLOUD_CONNECT' ) ? TRADUPRESS_CLOUD_CONNECT : self::DASHBOARD . '/connect';
		return add_query_arg(
			array(
				'site'   => rawurlencode( home_url( '/' ) ),
				'return' => rawurlencode( $return_url ),
				'state'  => rawurlencode( $state ),
			),
			$base
		);
	}

	public function id() {
		return 'cloud';
	}

	public function label() {
		return 'Tradu Cloud';
	}

	public function ready() {
		return '' !== trim( (string) $this->settings->get( 'cloud_token' ) );
	}

	public function supports_revisions() {
		return true;
	}

	public function paced() {
		return true;
	}

	/** @var array index => 'review', from the last translate() answer. */
	private $flags = array();

	/** Target language of the request being sent (for the "not available yet" message). */
	private $target = '';

	public function item_flags() {
		return $this->flags;
	}

	/**
	 * Size requests to about TARGET_SECONDS of engine time, learnt from timing.engine_ms of
	 * earlier answers (between 600 and 6,000 characters, at most 40 segments).
	 */
	public function batch_limits() {
		$cps   = (float) get_option( 'tradupress_cloud_speed', 0 );
		$cps   = $cps > 0 ? $cps : self::DEFAULT_CHARS_PER_SECOND;
		$chars = (int) max( 600, min( TraduPress_Queue::BATCH_CHARS, $cps * self::TARGET_SECONDS ) );
		if ( 'interactive' === $this->priority ) {
			// Only small requests count as interactive on the server; keep them under its limit.
			$chars = min( $chars, TraduPress_Pacing::interactive_max_words() * TraduPress_Site_Job::CHARS_WORD );
		}
		return array( TraduPress_Queue::BATCH_ITEMS, $chars );
	}

	/** Learn the engine's speed from an answer (characters sent / engine seconds), smoothed. */
	private static function learn_speed( array $items, $data ) {
		$ms = isset( $data['timing']['engine_ms'] ) ? (float) $data['timing']['engine_ms'] : 0;
		if ( $ms < 1000 ) {
			return; // Cached or tiny answers say nothing about the engine's speed.
		}
		$chars = 0;
		foreach ( $items as $it ) {
			$chars += mb_strlen( $it['text'], 'UTF-8' );
		}
		$now = $chars / ( $ms / 1000 );
		$old = (float) get_option( 'tradupress_cloud_speed', 0 );
		update_option( 'tradupress_cloud_speed', round( $old > 0 ? 0.5 * $old + 0.5 * $now : $now, 1 ), false );
	}

	private function headers() {
		return array(
			'Authorization'        => 'Bearer ' . trim( (string) $this->settings->get( 'cloud_token' ) ),
			'X-TraduPress-Site'    => home_url( '/' ),
			'X-TraduPress-Version' => TRADUPRESS_VERSION,
			'Accept'               => 'application/json',
		);
	}

	/**
	 * Map an HTTP failure to a plugin error code the queue understands.
	 */
	private function http_error( $code, $data, $res ) {
		$msg = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : '';
		switch ( (int) $code ) {
			case 401:
			case 403:
				return self::pause( 'tradupress_cloud_auth', HOUR_IN_SECONDS );
			case 402:
				return self::pause( 'tradupress_cloud_quota', HOUR_IN_SECONDS );
			case 429:
				// Nothing was translated or charged: wait as long as the Cloud asks, then resend.
				$retry = is_array( $data ) && isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 0;
				$retry = $retry ? $retry : ( is_array( $data ) && isset( $data['error']['retry_after'] ) ? (int) $data['error']['retry_after'] : 0 );
				$retry = $retry ? $retry : (int) wp_remote_retrieve_header( $res, 'retry-after' );
				$retry = max( 1, $retry ? $retry : 30 );
				$kind  = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
				if ( 'paced' === $kind ) {
					// Too early for this kind of request: hold only this lane; interactive edits still go.
					TraduPress_Pacing::hold( $retry, 'interactive' === $this->priority );
					return new WP_Error( 'tradupress_pacing', __( 'Waiting before the next background request, as Tradu Cloud asked.', 'tradu' ) );
				}
				if ( 'daily_cap' === $kind ) {
					TraduPress_Pacing::note_daily_from( $data );
					return self::pause( 'tradupress_cloud_daily', $retry );
				}
				if ( 'admission_full' === $kind ) {
					return self::pause( 'tradupress_cloud_admission', $retry );
				}
				return self::pause( 'tradupress_cloud_rate', max( 5, $retry ) );
			case 422:
				if ( is_array( $data ) && isset( $data['code'] ) && 'language_not_supported' === $data['code'] ) {
					// Not an outage and nothing was charged: this language is simply not covered yet.
					if ( isset( $data['languages'] ) && is_array( $data['languages'] ) ) {
						self::note_languages( $data['languages'] );
					}
					return new WP_Error( 'tradupress_cloud_language', self::unsupported_message( $this->target ) );
				}
				return new WP_Error( 'tradupress_cloud_rejected', 'Tradu Cloud: ' . ( $msg ? $msg : 'request rejected' ) );
		}
		if ( $code >= 500 ) {
			return self::pause( 'tradupress_cloud_unavailable', 60 );
		}
		return new WP_Error( 'tradupress_cloud_http', 'Tradu Cloud HTTP ' . (int) $code . ( $msg ? ': ' . $msg : '' ) );
	}

	private static function messages() {
		return array(
			'tradupress_cloud_auth'        => __( 'Tradu Cloud: this site is not connected (invalid or revoked token). Reconnect it in Settings → Automatic translation.', 'tradu' ),
			'tradupress_cloud_quota'       => __( 'Tradu Cloud: no words left this period. Translation resumes when your allowance renews or after you add words.', 'tradu' ),
			'tradupress_cloud_rate'        => __( 'Tradu Cloud: busy, retrying shortly.', 'tradu' ),
			'tradupress_cloud_unavailable' => __( 'Tradu Cloud is temporarily unavailable, retrying shortly.', 'tradu' ),
			'tradupress_cloud_daily'       => __( 'Tradu Cloud: the daily translation share for this site is used. It continues automatically after the daily reset.', 'tradu' ),
			'tradupress_cloud_admission'   => __( 'Tradu Cloud: no new whole-site translations can start today. It starts automatically later.', 'tradu' ),
		);
	}

	/** Remember a pause so the queue doesn't call the service again before it can succeed. */
	/* ------------------------------------------------------------------ languages */

	/** Option: the language codes the Cloud translates today (absent = every language). */
	const LANGS_OPTION = 'tradupress_cloud_languages';

	/** @return string[]|null The Cloud's languages, or null when it covers every language. */
	public static function languages() {
		$l = get_option( self::LANGS_OPTION, null );
		return is_array( $l ) ? $l : null;
	}

	/**
	 * Remember the languages the Cloud reported (null = all), and send back to the queue any
	 * text that was set aside for a language that is covered now.
	 */
	public static function note_languages( $list ) {
		if ( is_array( $list ) ) {
			$clean = array();
			foreach ( $list as $code ) {
				if ( is_string( $code ) && '' !== $code ) {
					$clean[] = strtolower( str_replace( '_', '-', $code ) );
				}
			}
			update_option( self::LANGS_OPTION, array_values( array_unique( $clean ) ), false );
		} else {
			delete_option( self::LANGS_OPTION );
		}
		TraduPress_Queue::revive_skipped();
	}

	/** Is a site language code (e.g. "pt-br") in the Cloud's list (exactly, or by its base "pt")? */
	private static function listed( $code, array $list ) {
		$code = strtolower( str_replace( '_', '-', (string) $code ) );
		if ( in_array( $code, $list, true ) ) {
			return true;
		}
		$base = strtok( $code, '-' );
		return false !== $base && in_array( $base, $list, true );
	}

	/** Can the Cloud translate the site's language into $lang? */
	public static function supports( $lang ) {
		$list = self::languages();
		if ( null === $list ) {
			return true;
		}
		return self::listed( tradupress()->settings->default_lang(), $list ) && self::listed( $lang, $list );
	}

	/**
	 * "Automatic translation into Portuguese isn't available on your current plan yet. ..." The Cloud
	 * only sends a language list when it limits this site, so the wording is about the site's plan.
	 */
	public static function unsupported_message( $lang ) {
		$list = self::languages();
		$from = tradupress()->settings->default_lang();
		if ( null !== $list && ! self::listed( $from, $list ) ) {
			/* translators: %s: language name, e.g. "Portuguese" */
			return sprintf( __( 'Automatic translation from %s isn\'t available on your current plan yet. You can translate by hand or import a file.', 'tradu' ), TraduPress_Languages::name( $from ) );
		}
		/* translators: %s: language name, e.g. "Portuguese" */
		return sprintf( __( 'Automatic translation into %s isn\'t available on your current plan yet. You can translate by hand or import a file.', 'tradu' ), TraduPress_Languages::name( $lang ) );
	}

	private static function pause( $code, $seconds ) {
		set_transient(
			'tradupress_cloud_pause',
			array(
				'code'  => $code,
				'until' => time() + $seconds,
			),
			$seconds
		);
		$m = self::messages();
		return new WP_Error( $code, $m[ $code ] );
	}

	/** Clear a pause (after reconnecting or refreshing the status). */
	public static function resume() {
		delete_transient( 'tradupress_cloud_pause' );
	}

	/** @return WP_Error|null The active pause, if any. */
	public static function paused() {
		$p = get_transient( 'tradupress_cloud_pause' );
		if ( ! is_array( $p ) || empty( $p['code'] ) || (int) $p['until'] <= time() ) {
			return null;
		}
		$m = self::messages();
		return isset( $m[ $p['code'] ] ) ? new WP_Error( $p['code'], $m[ $p['code'] ] ) : null;
	}

	private function request( $method, $path, $body = null, $timeout = 60 ) {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $this->headers(),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::api_base() . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'tradupress_cloud_unavailable', 'Tradu Cloud: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			return $this->http_error( $code, $data, $res );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'tradupress_engine_parse', 'Tradu Cloud: invalid response' );
		}
		return $data;
	}

	public function translate( array $items, $from, $to ) {
		$this->flags  = array();
		$this->target = (string) $to;
		$pause = self::paused();
		if ( $pause ) {
			return $pause;
		}
		$segments = array();
		foreach ( $items as $it ) {
			$seg = array( 'text' => $it['text'] );
			if ( ! empty( $it['prev_source'] ) && isset( $it['prev_translation'] ) ) {
				$seg['prev_source']      = $it['prev_source'];
				$seg['prev_translation'] = $it['prev_translation'];
			}
			$segments[] = $seg;
		}
		$glossary = array();
		foreach ( TraduPress_Glossary::for_lang( $to ) as $g ) {
			$glossary[] = array(
				'term'        => $g['term'],
				'translation' => $g['translation'],
				'case'        => ! empty( $g['case'] ),
			);
		}
		$data = $this->request(
			'POST',
			'/translate',
			array(
				'source'       => $from,
				'target'       => $to,
				'segments'     => $segments,
				'glossary'     => $glossary,
				'instructions' => (string) $this->settings->get( 'llm_instructions' ),
				'priority'     => $this->priority,
			),
			120
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$list = isset( $data['translations'] ) && is_array( $data['translations'] ) ? array_values( $data['translations'] ) : null;
		if ( null === $list || count( $list ) !== count( $items ) ) {
			return new WP_Error( 'tradupress_engine_parse', 'Tradu Cloud: unexpected answer (count mismatch)' );
		}
		// The Cloud's quality verdict per segment: "review" = returned but failed its checks.
		if ( isset( $data['status'] ) && is_array( $data['status'] ) ) {
			foreach ( array_values( $data['status'] ) as $i => $st ) {
				if ( 'review' === $st ) {
					$this->flags[ $i ] = 'review';
				}
			}
		}
		if ( isset( $data['account'] ) && is_array( $data['account'] ) ) {
			set_transient( 'tradupress_cloud_status', $data['account'], 10 * MINUTE_IN_SECONDS );
		}
		self::learn_speed( $items, $data );
		TraduPress_Pacing::note( $data, 'bulk' === $this->priority );
		return array_map( 'strval', $list );
	}

	/**
	 * Where the admin manages the plan. A manage_url from the API is used only if it points at
	 * the dashboard host (or the dev override's host), never at an arbitrary site.
	 */
	public static function account_url( $from_api = '' ) {
		$base = defined( 'TRADUPRESS_CLOUD_CONNECT' ) ? TRADUPRESS_CLOUD_CONNECT : self::DASHBOARD;
		$ok   = array( wp_parse_url( self::DASHBOARD, PHP_URL_HOST ), wp_parse_url( $base, PHP_URL_HOST ) );
		if ( $from_api && in_array( wp_parse_url( $from_api, PHP_URL_SCHEME ), array( 'https', 'http' ), true ) && in_array( wp_parse_url( $from_api, PHP_URL_HOST ), $ok, true ) ) {
			return $from_api;
		}
		return self::DASHBOARD . '/account';
	}

	/**
	 * Exchange the one-time code from the connect flow for this site's token.
	 *
	 * @return array{token:string,site_id:string}|WP_Error
	 */
	public static function exchange( $code ) {
		// Proof that this site asked for the connection: while the exchange call waits, the Cloud
		// fetches it from the public verify route (see verify()) and compares it with sha256( code ).
		set_transient( self::PROOF, hash( 'sha256', (string) $code ), 2 * MINUTE_IN_SECONDS );
		$res = wp_remote_post(
			self::api_base() . '/sites/exchange',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type'         => 'application/json',
					'Accept'               => 'application/json',
					'X-TraduPress-Version' => TRADUPRESS_VERSION,
				),
				'body'    => wp_json_encode(
					array(
						'code' => (string) $code,
						'site' => home_url( '/' ),
					)
				),
			)
		);
		delete_transient( self::PROOF );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'tradupress_cloud_unavailable', 'Tradu Cloud: ' . $res->get_error_message() );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$err  = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
		if ( 'site_not_confirmed' === $err ) {
			return new WP_Error( 'tradupress_cloud_auth', sprintf( /* translators: %s: URL */ __( 'Tradu Cloud could not confirm this site. It must be able to open %s directly (no redirect, no login or firewall in front of it) while you connect.', 'tradu' ), rest_url( 'tradupress/v1/cloud/verify' ) ) );
		}
		if ( 'free_site_limit' === $err ) {
			$msg = isset( $data['message'] ) ? sanitize_text_field( (string) $data['message'] ) : '';
			return new WP_Error(
				'tradupress_cloud_free_site_limit',
				$msg ? $msg : __( 'The Free plan covers one domain (with its sub-domains), and this account already uses it.', 'tradu' ),
				array(
					'link'      => self::DASHBOARD . '/plans',
					'link_text' => __( 'See the plans on cloud.tradupress.com', 'tradu' ),
				)
			);
		}
		if ( 'domain_owned' === $err ) {
			$fee = isset( $data['transfer_fee_cents'] ) ? max( 0, (int) $data['transfer_fee_cents'] ) : 0;
			$msg = __( 'This domain already belongs to another Tradu account. Its owner can disconnect it, or you can ask for a transfer to your account.', 'tradu' );
			if ( $fee ) {
				/* translators: %s: transfer fee, e.g. "€9.00" */
				$msg .= ' ' . sprintf( __( 'A transfer costs %s.', 'tradu' ), '€' . number_format_i18n( $fee / 100, 2 ) );
			}
			return new WP_Error(
				'tradupress_cloud_domain_owned',
				$msg,
				array(
					'link'      => self::DASHBOARD . '/account',
					'link_text' => __( 'Request a transfer on cloud.tradupress.com', 'tradu' ),
				)
			);
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! is_array( $data ) || empty( $data['token'] ) ) {
			return new WP_Error( 'tradupress_cloud_auth', __( 'Tradu Cloud: the connection code was refused or has expired. Please try again.', 'tradu' ) );
		}
		return array(
			'token'   => sanitize_text_field( (string) $data['token'] ),
			'site_id' => isset( $data['site_id'] ) ? sanitize_text_field( (string) $data['site_id'] ) : '',
		);
	}

	/**
	 * Public REST answer for the Cloud's connection check: the pending proof, or 404.
	 * Holds no secret beyond a hash of a single-use code that the exchange consumes.
	 */
	public static function verify() {
		$proof = get_transient( self::PROOF );
		$res   = is_string( $proof ) && '' !== $proof
			? new WP_REST_Response( array( 'token' => $proof ), 200 )
			: new WP_REST_Response( array( 'code' => 'no_pending_connect' ), 404 );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/** Tell the Cloud this site disconnected (best effort; the token is forgotten locally either way). */
	public function revoke() {
		if ( $this->ready() ) {
			$this->request( 'POST', '/sites/revoke', array(), 10 );
		}
	}

	/**
	 * Account status for the settings screen: plan, allowance, used, remaining, period end.
	 *
	 * @return array|WP_Error
	 */
	public function status( $fresh = false, $pending_words = null ) {
		if ( ! $this->ready() ) {
			return new WP_Error( 'tradupress_cloud_auth', __( 'Not connected.', 'tradu' ) );
		}
		$cached = get_transient( 'tradupress_cloud_status' );
		if ( ! $fresh && null === $pending_words && is_array( $cached ) ) {
			return $cached;
		}
		$path = null === $pending_words ? '/status' : '/status?pending_words=' . max( 0, (int) $pending_words );
		$data = $this->request( 'GET', $path, null, 15 );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$pause = self::paused();
		if ( $fresh && $pause && 'tradupress_cloud_quota' === $pause->get_error_code() && ( ! isset( $data['words_remaining'] ) || (int) $data['words_remaining'] > 0 ) ) {
			self::resume(); // Words were added or the period renewed: let the queue continue now.
		}
		self::note_languages( array_key_exists( 'languages', $data ) ? $data['languages'] : null );
		set_transient( 'tradupress_cloud_status', $data, 10 * MINUTE_IN_SECONDS );
		return $data;
	}
}
