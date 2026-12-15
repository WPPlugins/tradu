<?php
/**
 * Admin screens.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Admin {

	const SLUG = 'tradupress';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		foreach ( array( 'save_settings', 'export', 'import', 'migrate', 'glossary', 'flush_cache', 'clear_log', 'retry_upgrade', 'retry_failed', 'cloud_connect', 'cloud_callback', 'cloud_disconnect', 'cloud_refresh' ) as $a ) {
			add_action( 'admin_post_tradupress_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_action( 'load-toplevel_page_tradupress', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'user_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_fields' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRADUPRESS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/** Suggested text for the site's privacy policy (Settings → Privacy → Policy Guide). */
	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p>' . esc_html__( 'This site uses Tradu to show its content in several languages. The language you read the site in is part of the page address (for example /fr/); no cookie is set for it. The language of an order is saved with the order so that its e-mails are sent in that language, and the language of a signed-in user may be saved with their account.', 'tradu' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If automatic translation is enabled, the text of this site\'s public pages, and of e-mails sent to customers when needed, is sent to the Tradu Cloud translation service. Pages are read the way a visitor who is not logged in sees them, including approved comments and reviews with their authors\' names as the page shows them. In e-mails to customers, the customer\'s name, address, e-mail address, phone number and order note are removed before anything is sent. Visitors\' browsing is never sent.', 'tradu' ) . '</p>';
		$text .= '<p>' . sprintf(
			/* translators: %s: link to the Tradu privacy policy */
			esc_html__( 'Tradu Cloud privacy policy: %s', 'tradu' ),
			'<a href="https://tradupress.com/privacy">https://tradupress.com/privacy</a>'
		) . '</p>';
		wp_add_privacy_policy_content( 'Tradu', wp_kses_post( $text ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=tradupress-settings' ) ) . '">' . esc_html__( 'Settings', 'tradu' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_menu_page( 'Tradu', 'Tradu', TraduPress_Roles::CAP, self::SLUG, array( __CLASS__, 'page_strings' ), 'dashicons-translation', 81 );
		add_submenu_page( self::SLUG, __( 'Translations', 'tradu' ), __( 'Translations', 'tradu' ), TraduPress_Roles::CAP, self::SLUG, array( __CLASS__, 'page_strings' ) );
		add_submenu_page( self::SLUG, __( 'Settings', 'tradu' ), __( 'Settings', 'tradu' ), 'manage_options', 'tradupress-settings', array( __CLASS__, 'page_settings' ) );
		add_submenu_page( self::SLUG, __( 'Glossary', 'tradu' ), __( 'Glossary', 'tradu' ), 'manage_options', 'tradupress-glossary', array( __CLASS__, 'page_glossary' ) );
		add_submenu_page( self::SLUG, __( 'Import / Export', 'tradu' ), __( 'Import / Export', 'tradu' ), 'manage_options', 'tradupress-io', array( __CLASS__, 'page_io' ) );
		add_submenu_page( self::SLUG, __( 'Health', 'tradu' ), __( 'Health', 'tradu' ), 'manage_options', 'tradupress-health', array( __CLASS__, 'page_health' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'tradupress' ) && ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'tradupress-admin', TRADUPRESS_URL . 'assets/admin.css', array(), TRADUPRESS_VERSION );
		wp_enqueue_script( 'tradupress-admin', TRADUPRESS_URL . 'assets/admin.js', array(), TRADUPRESS_VERSION, true );
		wp_localize_script(
			'tradupress-admin',
			'tradupressAdmin',
			array(
				'rest'  => esc_url_raw( rest_url( TraduPress_Rest::NS ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => array(
					'saved'   => __( 'Saved', 'tradu' ),
					'working' => __( 'Working…', 'tradu' ),
					'done'    => __( 'Done', 'tradu' ),
					/* translators: 1: language 2: words done 3: words left */
					'jobLang' => __( '%1$s: about %2$s words translated, about %3$s left', 'tradu' ),
					/* translators: %s: duration, e.g. "3 h 20 min" */
					'jobEta'  => __( 'Estimated time left: about %s', 'tradu' ),
					'jobStop' => __( 'Stop the whole-site translation and clear what is not sent yet? Translations already made stay.', 'tradu' ),
					/* translators: %1$s: list of language names */
					'jobSkip' => __( 'Not included: %1$s. Automatic translation into these languages isn\'t available on your current plan yet; you can translate them by hand or import a file.', 'tradu' ),
					'hours'   => __( 'h', 'tradu' ),
					'minutes' => __( 'min', 'tradu' ),
					'badges'  => array(
						'reviewed' => __( 'Reviewed', 'tradu' ),
						'machine'  => __( 'Machine', 'tradu' ),
						'none'     => __( 'Untranslated', 'tradu' ),
					),
					/* translators: 1: number of posts 2: number of strings */
					'scanning' => __( 'Scanned %1$s posts, %2$s strings…', 'tradu' ),
					/* translators: %1$s: number of strings */
					'scanDone' => __( 'Done: %1$s strings found. Reloading…', 'tradu' ),
				),
			)
		);
	}

	private static function s() {
		return tradupress()->settings;
	}

	private static function current_lang() {
		$langs = TraduPress_Roles::allowed_langs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which language's list to show; checked against the languages this user may translate.
		$l = isset( $_GET['lang'] ) ? sanitize_key( $_GET['lang'] ) : '';
		return in_array( $l, $langs, true ) ? $l : ( $langs ? $langs[0] : '' );
	}

	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		$ours   = $screen && false !== strpos( (string) $screen->id, 'tradupress' );
		if ( $ours && ! self::s()->extra_langs() ) {
			echo '<div class="notice notice-info"><p>' . wp_kses_post( sprintf( /* translators: %s: url */ __( '<strong>Welcome to Tradu.</strong> Add your first language in <a href="%s">Settings</a> — every language and every feature is free.', 'tradu' ), esc_url( admin_url( 'admin.php?page=tradupress-settings' ) ) ) ) . '</p></div>';
		}
		$hit = (int) get_option( 'tradupress_budget_hit' );
		if ( $ours && $hit && time() - $hit < DAY_IN_SECONDS && is_wp_error( TraduPress_Budget::can_spend( 1000 ) ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . wp_kses_post( sprintf( /* translators: %s: url */ __( 'Tradu stopped machine translation because your spending limit was reached. Nothing more will be charged. <a href="%s">Adjust the limit</a>.', 'tradu' ), esc_url( admin_url( 'admin.php?page=tradupress-settings&tab=auto' ) ) ) ) . '</p></div>';
		}
		$conf = TraduPress_Compat::conflicting_plugins();
		if ( $conf && $ours ) {
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( /* translators: %s: plugin names */ __( 'Another multilingual plugin is active (%s). Running two at once breaks URLs. Import its translations (Import / Export → Migrate), then deactivate it.', 'tradu' ), implode( ', ', $conf ) ) ) . '</p></div>';
		}
		$cn = get_transient( 'tradupress_cloud_notice_' . get_current_user_id() );
		if ( $ours && is_array( $cn ) && ! empty( $cn['message'] ) ) {
			delete_transient( 'tradupress_cloud_notice_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $cn['message'] );
			if ( ! empty( $cn['link'] ) && 0 === strpos( $cn['link'], TraduPress_Engine_Cloud::DASHBOARD . '/' ) ) {
				echo ' <a href="' . esc_url( $cn['link'] ) . '" target="_blank" rel="noopener">' . esc_html( ! empty( $cn['link_text'] ) ? $cn['link_text'] : $cn['link'] ) . '</a>';
			}
			echo '</p></div>';
		}
		// The message itself is never taken from the URL: the redirect only carries a flag, and
		// the text was stored for this user by the action that just ran (see flash()).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only a flag that a message is waiting (see above).
		if ( $ours && isset( $_GET['tradupress_msg'] ) ) {
			$key = 'tradupress_msg_' . get_current_user_id();
			$msg = get_transient( $key );
			delete_transient( $key );
			if ( is_string( $msg ) && '' !== $msg ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
			}
		}
	}

	/** Keep a result message for the current user's next Tradu screen. */
	private static function flash( $msg ) {
		set_transient( 'tradupress_msg_' . get_current_user_id(), (string) $msg, 5 * MINUTE_IN_SECONDS );
	}

	private static function back( $page, $msg, $extra = array() ) {
		self::flash( $msg );
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page, 'tradupress_msg' => 1 ), $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ======================================================= Translations page */

	public static function page_strings() {
		$langs = TraduPress_Roles::allowed_langs();
		$lang  = self::current_lang();
		$stats = tradupress()->store->stats();
		echo '<div class="wrap tdp-wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Translations', 'tradu' ) . '</h1>';
		if ( ! $langs ) {
			echo '<p>' . esc_html__( 'No language to translate yet.', 'tradu' ) . '</p></div>';
			return;
		}
		echo ' <a class="page-title-action" href="' . esc_url( add_query_arg( 'tradupress_editor', '1', tradupress()->router->localize_url( home_url( '/' ), $lang ) ) ) . '">' . esc_html__( 'Open visual editor', 'tradu' ) . '</a>';
		echo '<hr class="wp-header-end">';

		// Progress cards.
		echo '<div class="tdp-cards">';
		foreach ( $langs as $l ) {
			$s     = isset( $stats['langs'][ $l ] ) ? $stats['langs'][ $l ] : array();
			$done  = array_sum( $s );
			$total = max( 1, $stats['strings'] );
			$pct   = min( 100, (int) round( 100 * $done / $total ) );
			printf(
				'<a class="tdp-card%s" href="%s"><strong>%s</strong><span class="tdp-bar"><span style="width:%d%%"></span></span><span>%s</span><small>%s</small></a>',
				$l === $lang ? ' is-current' : '',
				esc_url( admin_url( 'admin.php?page=tradupress&lang=' . $l ) ),
				esc_html( TraduPress_Languages::name( $l, true ) ),
				(int) $pct,
				esc_html( sprintf( /* translators: 1: percent 2: done 3: total */ __( '%1$d%% · %2$s of %3$s strings', 'tradu' ), $pct, number_format_i18n( $done ), number_format_i18n( $stats['strings'] ) ) ),
				esc_html(
					sprintf(
						/* translators: 1: reviewed 2: machine 3: needs review */
						__( '%1$s reviewed · %2$s machine · %3$s need review', 'tradu' ),
						number_format_i18n( isset( $s[3] ) ? $s[3] : 0 ),
						number_format_i18n( isset( $s[1] ) ? $s[1] : 0 ),
						number_format_i18n( isset( $s[2] ) ? $s[2] : 0 )
					)
				)
			);
		}
		echo '</div>';

		// Actions.
		if ( current_user_can( 'manage_options' ) ) {
			$engine = TraduPress_Engines::get();
			echo '<div class="tdp-actions-bar">';
			echo '<button type="button" class="button" id="tdp-scan">' . esc_html__( 'Scan site content', 'tradu' ) . '</button> ';
			if ( $engine && $engine->ready() ) {
				self::site_job_panel();
			} else {
				echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=tradupress-settings&tab=auto' ) ) . '">' . esc_html__( 'Set up machine translation', 'tradu' ) . '</a> ';
			}
			echo '<span class="tdp-budget">' . esc_html( self::usage_line( $engine ) ) . '</span> <span id="tdp-progress" aria-live="polite"></span>';
			echo '</div>';
		}

		$table = new TraduPress_Strings_Table( $lang );
		$table->prepare_items();
		echo '<form method="get" class="tdp-search-form"><input type="hidden" name="page" value="tradupress"><input type="hidden" name="lang" value="' . esc_attr( $lang ) . '">';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the filter of this list, kept when searching; nothing is changed.
		if ( isset( $_GET['status'] ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( sanitize_key( $_GET['status'] ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		}
		$table->search_box( __( 'Search original or translation', 'tradu' ), 'tradupress-search' );
		echo '</form>';
		$table->views();
		echo '<form method="post" id="tdp-strings-form" data-lang="' . esc_attr( $lang ) . '">';
		wp_nonce_field( 'tradupress_bulk' );
		echo '<input type="hidden" name="lang" value="' . esc_attr( $lang ) . '">';
		$table->display();
		echo '</form></div>';
	}

	/** "Tradu Cloud: 9 of 20,000 words used this month · Queue: 0" (the Cloud's own counters). */
	private static function usage_line( $engine ) {
		$queue = number_format_i18n( tradupress()->store->queue_count() );
		/* translators: %s: number of strings waiting in the background queue */
		$q  = sprintf( __( 'Queue: %s', 'tradu' ), $queue );
		$st = $engine instanceof TraduPress_Engine_Cloud && $engine->ready() ? $engine->status() : null;
		if ( ! is_array( $st ) || ! isset( $st['words_used'], $st['words_limit'] ) ) {
			return $q;
		}
		return sprintf(
			/* translators: 1: words used 2: words included in the plan 3: "Queue: N" */
			__( 'Tradu Cloud: %1$s of %2$s words used this month · %3$s', 'tradu' ),
			number_format_i18n( (int) $st['words_used'] ),
			number_format_i18n( (int) $st['words_limit'] ),
			$q
		);
	}

	public static function handle_bulk() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method || ! isset( $_POST['_wpnonce'] ) ) {
			return;
		}
		check_admin_referer( 'tradupress_bulk' );
		$lang = isset( $_POST['lang'] ) ? sanitize_key( $_POST['lang'] ) : '';
		if ( ! TraduPress_Roles::can_translate( $lang ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		$do = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( '' === $do || '-1' === $do ) {
			$do = isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : '';
		}
		$ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) $_POST['ids'] ) : array();
		$store = tradupress()->store;
		$msg   = __( 'Nothing selected.', 'tradu' );
		if ( $ids ) {
			switch ( $do ) {
				case 'machine':
					$res = tradupress()->queue->translate_ids( $ids, $lang );
					$msg = is_wp_error( $res ) ? $res->get_error_message() : sprintf( /* translators: %d: count */ __( '%d strings machine translated.', 'tradu' ), $res['translated'] );
					break;
				case 'queue':
					$store->enqueue( $ids, $lang, array(), TraduPress_Queue::PRIORITY_INTERACTIVE );
					$msg = __( 'Added to the background queue.', 'tradu' );
					break;
				case 'review':
					$store->set_status( $ids, $lang, TraduPress_Store::REVIEWED );
					$msg = __( 'Marked as reviewed.', 'tradu' );
					break;
				case 'delete_translation':
					$store->delete_translation( $ids, $lang );
					$msg = __( 'Translations deleted.', 'tradu' );
					break;
				case 'delete_string':
					if ( current_user_can( 'manage_options' ) ) {
						$store->delete_strings( $ids );
						$msg = __( 'Strings deleted.', 'tradu' );
					}
					break;
			}
		}
		$ref = wp_get_referer();
		self::flash( $msg );
		wp_safe_redirect( add_query_arg( 'tradupress_msg', 1, $ref ? $ref : admin_url( 'admin.php?page=tradupress' ) ) );
		exit;
	}

	/* ======================================================= Settings */

	private static function tabs() {
		return array(
			'languages' => __( 'Languages', 'tradu' ),
			'auto'      => __( 'Automatic translation', 'tradu' ),
			'seo'       => __( 'URLs & SEO', 'tradu' ),
			'switcher'  => __( 'Language switcher', 'tradu' ),
			'advanced'  => __( 'Advanced', 'tradu' ),
		);
	}

	private static function field_check( $key, $label, $help = '' ) {
		printf(
			'<label class="tdp-check"><input type="checkbox" name="tradupress[%1$s]" value="1" %2$s> %3$s</label>%4$s',
			esc_attr( $key ),
			checked( (bool) self::s()->get( $key ), true, false ),
			esc_html( $label ),
			$help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : ''
		);
	}

	private static function field_text( $key, $label, $type = 'text', $help = '', array $attrs = array() ) {
		echo '<tr><th scope="row"><label for="tdp-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input class="regular-text" type="' . esc_attr( $type ) . '" id="tdp-' . esc_attr( $key ) . '" name="tradupress[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) self::s()->get( $key ) ) . '"';
		foreach ( $attrs as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		echo ' autocomplete="off">';
		if ( $help ) {
			echo '<p class="description">' . wp_kses_post( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function field_select( $key, $label, array $options, $help = '' ) {
		echo '<tr><th scope="row"><label for="tdp-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><select id="tdp-' . esc_attr( $key ) . '" name="tradupress[' . esc_attr( $key ) . ']">';
		foreach ( $options as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '" ' . selected( (string) self::s()->get( $key ), (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select>' . ( $help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : '' ) . '</td></tr>';
	}

	private static function field_textarea( $key, $label, $help = '' ) {
		printf(
			'<tr><th scope="row"><label for="tdp-%1$s">%2$s</label></th><td><textarea class="large-text code" rows="5" id="tdp-%1$s" name="tradupress[%1$s]">%3$s</textarea>%4$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_textarea( (string) self::s()->get( $key ) ),
			$help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : ''
		);
	}

	public static function page_settings() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which settings tab to show; checked against the list of tabs.
		$tab = isset( $_GET['tab'] ) && array_key_exists( sanitize_key( $_GET['tab'] ), self::tabs() ) ? sanitize_key( $_GET['tab'] ) : 'languages';
		echo '<div class="wrap tdp-wrap"><h1>' . esc_html__( 'Tradu settings', 'tradu' ) . '</h1>';
		echo '<p class="tdp-free">' . esc_html__( 'Everything here is free: unlimited languages, translated URLs, SEO, the visual editor, glossary and import/export. Automatic translation is optional, through Tradu Cloud.', 'tradu' ) . '</p>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::tabs() as $k => $l ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=tradupress-settings&tab=' . $k ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tradupress_save_settings' );
		echo '<input type="hidden" name="action" value="tradupress_save_settings"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		submit_button();
		echo '</form></div>';
	}

	private static function tab_languages() {
		$s     = self::s();
		$all   = TraduPress_Languages::all();
		$extra = $s->extra_langs();
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="tdp-default_lang">' . esc_html__( 'Site language (original)', 'tradu' ) . '</label></th><td><select id="tdp-default_lang" name="tradupress[default_lang]">';
		foreach ( $all as $code => $l ) {
			echo '<option value="' . esc_attr( $code ) . '" ' . selected( $s->default_lang(), $code, false ) . '>' . esc_html( $l[0] . ' — ' . $l[1] ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'The language your content is written in. Its URLs have no prefix.', 'tradu' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Translation languages', 'tradu' ) . '</th><td>';
		echo '<input type="search" class="regular-text tdp-lang-filter" placeholder="' . esc_attr__( 'Filter languages…', 'tradu' ) . '" aria-label="' . esc_attr__( 'Filter languages', 'tradu' ) . '">';
		$cloud = new TraduPress_Engine_Cloud( $s );
		$known = $cloud->ready() && null !== TraduPress_Engine_Cloud::languages();
		echo '<div class="tdp-lang-grid">';
		foreach ( $all as $code => $l ) {
			if ( $code === $s->default_lang() ) {
				continue;
			}
			$na = $known && ! TraduPress_Engine_Cloud::supports( $code );
			printf(
				'<label class="tdp-lang" data-name="%5$s"><input type="checkbox" name="tradupress[languages][]" value="%1$s" %2$s> <span>%3$s</span> <small>%4$s · /%1$s/%6$s</small></label>',
				esc_attr( $code ),
				checked( in_array( $code, $extra, true ), true, false ),
				esc_html( $l[1] ),
				esc_html( $l[0] ),
				esc_attr( strtolower( $l[0] . ' ' . $l[1] . ' ' . $code ) ),
				$na ? ' · ' . esc_html__( 'manual only on your current plan', 'tradu' ) : ''
			);
		}
		echo '</div><p class="description">' . esc_html__( 'Unlimited and free. Each language lives under its own folder (example.com/fr/…).', 'tradu' ) . '</p>';
		if ( $known ) {
			$na = array();
			foreach ( $extra as $code ) {
				if ( ! TraduPress_Engine_Cloud::supports( $code ) ) {
					$na[] = TraduPress_Languages::name( $code );
				}
			}
			if ( $na ) {
				/* translators: %s: list of language names */
				echo '<p class="description tdp-warn">' . esc_html( sprintf( __( 'On your current plan, automatic translation isn\'t available yet for %s. You can translate these by hand or import a file.', 'tradu' ), implode( ', ', $na ) ) ) . '</p>';
			}
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Theme & plugin texts', 'tradu' ) . '</th><td>';
		self::field_check( 'use_language_packs', __( 'Use official WordPress translations for themes and plugins (installed automatically)', 'tradu' ), __( 'WooCommerce, your theme and most plugins already ship professional translations. Using them costs nothing and saves machine-translation characters.', 'tradu' ) );
		echo '</td></tr></table>';
	}

	private static function tab_auto() {
		$s     = self::s();
		$used  = TraduPress_Budget::month_used();
		$cloud = new TraduPress_Engine_Cloud( $s );
		echo '<h2>' . esc_html__( 'Tradu Cloud', 'tradu' ) . '</h2>';
		echo '<p>' . esc_html__( 'Automatic translation runs through Tradu Cloud. Every other feature (visual editor, list view, translated URLs, SEO, glossary, import and export) works without it. Your translations are stored in your own database and stay there if you disconnect.', 'tradu' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		self::field_select(
			'engine',
			__( 'Automatic translation', 'tradu' ),
			array_merge( array( 'none' => __( 'Off (manual translation only)', 'tradu' ) ), TraduPress_Engines::labels() )
		);
		echo '<tr><th scope="row">' . esc_html__( 'Account', 'tradu' ) . '</th><td>';
		if ( $cloud->ready() ) {
			$st = $cloud->status();
			if ( is_wp_error( $st ) ) {
				echo '<p class="tdp-warn">' . esc_html( $st->get_error_message() ) . '</p>';
			} else {
				self::cloud_status_html( $st );
				self::cloud_languages_html();
			}
			echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tradupress_cloud_refresh' ), 'tradupress_cloud_refresh' ) ) . '">' . esc_html__( 'Refresh', 'tradu' ) . '</a> ';
			echo '<a class="button-link-delete" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tradupress_cloud_disconnect' ), 'tradupress_cloud_disconnect' ) ) . '">' . esc_html__( 'Disconnect this site', 'tradu' ) . '</a></p>';
		} else {
			echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tradupress_cloud_connect' ), 'tradupress_cloud_connect' ) ) . '">' . esc_html__( 'Connect to Tradu Cloud', 'tradu' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Opens cloud.tradupress.com, where you create a free account or sign in, then brings you back here. Every site gets a free monthly allowance of words.', 'tradu' ) . '</p>';
			echo '<details class="tdp-details"><summary>' . esc_html__( 'Connect with a site token instead', 'tradu' ) . '</summary>';
			echo '<p><label for="tdp-cloud_token_paste">' . esc_html__( 'Site token (from your cloud.tradupress.com dashboard)', 'tradu' ) . '</label><br><input class="regular-text" type="password" id="tdp-cloud_token_paste" name="tradupress[cloud_token_paste]" value="" autocomplete="off"></p></details>';
		}
		echo '</td></tr>';
		self::field_textarea( 'llm_instructions', __( 'Style instructions', 'tradu' ), __( 'E.g. "Friendly tone, address the reader informally, keep product names in English."', 'tradu' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Test', 'tradu' ) . '</th><td><button type="button" class="button" id="tdp-test-engine">' . esc_html__( 'Test the connection', 'tradu' ) . '</button> <span id="tdp-test-result" aria-live="polite"></span></td></tr>';
		echo '</table><h2>' . esc_html__( 'When to translate', 'tradu' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Automatic', 'tradu' ) . '</th><td>';
		self::field_check( 'auto_translate', __( 'Automatically translate new and changed text in the background', 'tradu' ), __( 'A sentence is sent once and translated once for the whole site. When you edit a sentence, its earlier wording and translation are sent with the new one; it keeps its old translation until the new one arrives. Machine translate in the editor sends the text you select again.', 'tradu' ) );
		self::field_check( 'refresh_fuzzy', __( 'When a sentence is edited, re-translate only that sentence (using the old translation as a starting point)', 'tradu' ) );
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Languages', 'tradu' ) . '</th><td>';
		foreach ( $s->extra_langs() as $l ) {
			printf( '<label class="tdp-check"><input type="checkbox" name="tradupress[auto_langs][]" value="%s" %s> %s</label> ', esc_attr( $l ), checked( in_array( $l, (array) $s->get( 'auto_langs' ), true ), true, false ), esc_html( TraduPress_Languages::name( $l ) ) );
		}
		echo '<p class="description">' . esc_html__( 'None ticked = all languages.', 'tradu' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Quality control', 'tradu' ) . '</th><td>';
		self::field_check( 'require_review', __( 'Publish machine translations only after a person approves them', 'tradu' ), __( 'Until approved (Translations → Mark as reviewed, or Save in the editor), visitors see the original text. Editors still see machine drafts in the visual editor.', 'tradu' ) );
		foreach ( $s->extra_langs() as $l ) {
			printf( '<label class="tdp-check"><input type="checkbox" name="tradupress[review_langs][]" value="%s" %s> %s</label> ', esc_attr( $l ), checked( in_array( $l, (array) $s->get( 'review_langs' ), true ), true, false ), esc_html( TraduPress_Languages::name( $l ) ) );
		}
		echo '<p class="description">' . esc_html__( 'Languages that need approval (none ticked = all).', 'tradu' ) . '</p>';
		self::field_check( 'mt_notice', __( 'Show a small "translated automatically" note on pages that contain unreviewed machine translation', 'tradu' ), __( 'Google recommends telling readers when content is produced automatically. The note links to the original-language page.', 'tradu' ) );
		echo '</td></tr></table>';
		echo '<h2>' . esc_html__( 'Spending limits', 'tradu' ) . '</h2><table class="form-table" role="presentation">';
		self::field_text( 'monthly_char_limit', __( 'Monthly limit (characters)', 'tradu' ), 'number', sprintf( /* translators: %s: used */ esc_html__( 'Hard stop. Used this month: %s characters. 0 = no limit.', 'tradu' ), '<strong>' . number_format_i18n( $used ) . '</strong>' ), array( 'min' => 0, 'step' => 1000 ) );
		self::field_text( 'daily_char_limit', __( 'Daily limit (characters)', 'tradu' ), 'number', __( '0 = no daily limit.', 'tradu' ), array( 'min' => 0, 'step' => 1000 ) );
		self::field_text( 'discovery_per_hour', __( 'New strings per hour (crawler protection)', 'tradu' ), 'number', __( 'Known bots and crawlers, search pages, 404s and filter URLs never create strings. This caps everything else.', 'tradu' ), array( 'min' => 0 ) );
		echo '</table>';
		$hist = TraduPress_Budget::history();
		if ( $hist ) {
			echo '<h3>' . esc_html__( 'Usage history (every call is logged)', 'tradu' ) . '</h3><table class="widefat striped tdp-narrow"><thead><tr><th>' . esc_html__( 'Month', 'tradu' ) . '</th><th>' . esc_html__( 'Engine', 'tradu' ) . '</th><th>' . esc_html__( 'Characters', 'tradu' ) . '</th><th>' . esc_html__( 'Strings', 'tradu' ) . '</th><th>' . esc_html__( 'Calls', 'tradu' ) . '</th></tr></thead><tbody>';
			foreach ( $hist as $h ) {
				echo '<tr><td>' . esc_html( $h['month'] ) . '</td><td>' . esc_html( $h['engine'] ) . '</td><td>' . esc_html( number_format_i18n( $h['chars'] ) ) . '</td><td>' . esc_html( number_format_i18n( $h['items'] ) ) . '</td><td>' . esc_html( number_format_i18n( $h['calls'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	private static function tab_seo() {
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'URLs', 'tradu' ) . '</th><td>';
		self::field_check( 'slug_translation', __( 'Translate URLs (slugs) — generated from the translated title, editable per page', 'tradu' ), __( 'Old translated URLs automatically 301-redirect to the new one when you change a slug.', 'tradu' ) );
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Search engines', 'tradu' ) . '</th><td>';
		self::field_check( 'hreflang', __( 'Announce language versions to search engines (hreflang)', 'tradu' ) );
		self::field_check( 'x_default', __( 'Add x-default (points to the original language)', 'tradu' ) );
		self::field_check( 'html_lang', __( 'Set <html lang> and dir="rtl" for each language', 'tradu' ) );
		echo '</td></tr>';
		self::field_select(
			'hreflang_method',
			__( 'hreflang method', 'tradu' ),
			array(
				'head'    => __( 'HTML <head> links (recommended)', 'tradu' ),
				'sitemap' => __( 'XML sitemap (WordPress, Yoast, Rank Math, SEOPress…)', 'tradu' ),
			),
			__( 'Google: use one method per page set — never both. Sitemap mode lists every language version as its own entry with the full alternate set.', 'tradu' ) . ( TraduPress_Seo::sitemap_mode_blocked() ? ' <strong>' . esc_html__( 'All in One SEO is active: it discards other plugins\' sitemap output, so Tradu uses <head> links automatically.', 'tradu' ) . '</strong>' : '' )
		);
		self::field_text( 'index_min_coverage', __( 'Index a language version from (% of main content translated)', 'tradu' ), 'number', __( 'Below this, the translated page gets <code>noindex</code> and is left out of hreflang and sitemaps — Google treats pages whose main content is still in the original language as duplicates. Counts only approved translations when review is required. 0 = always index.', 'tradu' ), array( 'min' => 0, 'max' => 100 ) );
		$auto = array();
		foreach ( self::s()->extra_langs() as $l ) {
			foreach ( TraduPress_Slugs::bases( $l ) as $o => $t ) {
				$auto[] = $l . ': ' . $o . ' → ' . $t;
			}
		}
		self::field_textarea( 'url_bases', __( 'Translated URL bases', 'tradu' ), __( 'One per line, e.g. <code>fr: product = produit</code>, <code>de: category = kategorie</code>. WooCommerce and WordPress bases are translated automatically from their official language packs.', 'tradu' ) . ( $auto ? '<br>' . esc_html__( 'Active now:', 'tradu' ) . ' <code>' . esc_html( implode( ' · ', $auto ) ) . '</code>' : '' ) );
		echo '</table>';
	}

	private static function tab_switcher() {
		$menus = array( '' => __( '— none —', 'tradu' ) );
		foreach ( get_registered_nav_menus() as $loc => $name ) {
			$menus[ $loc ] = $name;
		}
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Floating switcher', 'tradu' ) . '</th><td>';
		self::field_check( 'switcher_floating', __( 'Show a floating language switcher', 'tradu' ) );
		echo '</td></tr>';
		self::field_select(
			'switcher_position',
			__( 'Position', 'tradu' ),
			array(
				'bottom-right' => __( 'Bottom right', 'tradu' ),
				'bottom-left'  => __( 'Bottom left', 'tradu' ),
				'top-right'    => __( 'Top right', 'tradu' ),
				'top-left'     => __( 'Top left', 'tradu' ),
			)
		);
		self::field_select( 'switcher_menu', __( 'Add to menu location', 'tradu' ), $menus );
		self::field_select(
			'switcher_style',
			__( 'Default style', 'tradu' ),
			array(
				'dropdown' => __( 'Dropdown', 'tradu' ),
				'list'     => __( 'List', 'tradu' ),
				'inline'   => __( 'Inline codes (EN · FR)', 'tradu' ),
			)
		);
		self::field_select(
			'switcher_names',
			__( 'Language names', 'tradu' ),
			array(
				'native'  => __( 'Native (Français)', 'tradu' ),
				'english' => __( 'English (French)', 'tradu' ),
				'both'    => __( 'Both', 'tradu' ),
				'code'    => __( 'Code (FR)', 'tradu' ),
			)
		);
		echo '<tr><th scope="row">' . esc_html__( 'Suggest language', 'tradu' ) . '</th><td>';
		self::field_check( 'detect_banner', __( 'Show a small banner suggesting the visitor\'s browser language (never redirects)', 'tradu' ), __( 'Automatic redirects cause loops and hide pages from search engines, so Tradu only suggests.', 'tradu' ) );
		echo '</td></tr></table>';
		echo '<h2>' . esc_html__( 'Use anywhere', 'tradu' ) . '</h2><p><code>[tradupress_switcher style="dropdown|list|inline" names="native|english|both|code"]</code> · <code>&lt;?php tradupress_switcher(); ?&gt;</code> · ' . esc_html__( 'Widget: "Language switcher (Tradu)".', 'tradu' ) . '</p>';
		echo '<p>' . esc_html__( 'Restyle with CSS variables:', 'tradu' ) . ' <code>.tdp-switcher { --tdp-bg; --tdp-fg; --tdp-accent; --tdp-border; --tdp-radius; --tdp-font-size; }</code></p>';
		echo '<div class="tdp-preview">' . wp_kses( TraduPress_Switcher::render( array( 'style' => 'list' ) ), TraduPress_Switcher::allowed_html() ) . '</div>';
	}

	private static function tab_advanced() {
		echo '<table class="form-table" role="presentation">';
		self::field_textarea( 'excluded_selectors', __( 'Never translate (selectors)', 'tradu' ), __( 'One per line: <code>.class</code>, <code>#id</code>, <code>tag</code>, <code>tag.class</code>, <code>[attribute]</code>. Also respected automatically: <code>translate="no"</code>, <code>class="notranslate"</code>, <code>data-no-translation</code>. Inline elements become placeholders, so brand names stay inside the sentence.', 'tradu' ) );
		self::field_textarea( 'excluded_paths', __( 'Never translate (paths)', 'tradu' ), __( 'One per line, wildcards allowed: <code>/members/*</code>', 'tradu' ) );
		self::field_text( 'fuzzy_threshold', __( 'Edited sentence similarity (%)', 'tradu' ), 'number', __( 'How similar an edited sentence must be to keep its old translation (default 75).', 'tradu' ), array( 'min' => 40, 'max' => 100 ) );
		echo '<tr><th scope="row">' . esc_html__( 'Speed', 'tradu' ) . '</th><td>';
		self::field_check( 'page_cache', __( 'Cache translated pages (recommended)', 'tradu' ), __( 'Works together with WP Rocket, LiteSpeed, Cloudflare etc.: each language has its own URL, so page caches just work.', 'tradu' ) );
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Dynamic content', 'tradu' ) . '</th><td>';
		self::field_check( 'dynamic_translation', __( 'Translate text that appears after the page loads (AJAX filters, popups, live search, form messages)', 'tradu' ), __( 'A small script asks a public, read-only endpoint for translations that already exist. Nothing is saved and no translation service is called from the browser.', 'tradu' ) );
		self::field_check( 'dynamic_learn', __( 'Learn new dynamic text while a translator browses the translated site', 'tradu' ), __( 'Off by default. While this is on and you are logged in as a translator, text that scripts add to a translated page in your browser is saved as new text to translate, and translated automatically if automatic translation is on. It is saved from your own view of the page: keep this off on pages that show you things visitors do not see. Text in editable areas, and anything that looks like an e-mail address or a phone number, is never saved.', 'tradu' ) );
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'E-mails', 'tradu' ) . '</th><td>';
		self::field_check( 'translate_customer_emails', __( 'Send WooCommerce customer e-mails in the customer\'s language', 'tradu' ) );
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Uninstall', 'tradu' ) . '</th><td>';
		self::field_check( 'delete_on_uninstall', __( 'Delete all Tradu data when the plugin is deleted', 'tradu' ), __( 'Tables, options, cache files, roles — nothing is left behind. Export first if you may need the translations later.', 'tradu' ) );
		echo '</td></tr></table>';
	}

	/**
	 * Narrow each field of the settings form to its type: multi-line fields keep their
	 * line breaks, the three lists of languages become lists of codes, everything else is
	 * one line of text. A field sent in another shape than its own is read as empty.
	 */
	private static function sanitize_settings_input( array $raw ) {
		$textarea = array( 'llm_instructions', 'url_bases', 'excluded_selectors', 'excluded_paths' );
		$lists    = array( 'languages', 'auto_langs', 'review_langs' );
		$out      = array();
		foreach ( $raw as $k => $v ) {
			$k = sanitize_key( $k );
			if ( in_array( $k, $lists, true ) ) {
				$out[ $k ] = array_values( array_map( 'sanitize_key', array_filter( (array) $v, 'is_scalar' ) ) );
			} elseif ( ! is_scalar( $v ) ) {
				$out[ $k ] = '';
			} elseif ( in_array( $k, $textarea, true ) ) {
				$out[ $k ] = sanitize_textarea_field( (string) $v );
			} else {
				$out[ $k ] = sanitize_text_field( (string) $v );
			}
		}
		return $out;
	}

	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_save_settings' );
		$tab  = isset( $_POST['tab'] ) ? sanitize_key( $_POST['tab'] ) : 'languages';
		$in   = self::sanitize_settings_input( isset( $_POST['tradupress'] ) && is_array( $_POST['tradupress'] ) ? map_deep( wp_unslash( $_POST['tradupress'] ), 'sanitize_textarea_field' ) : array() );
		$s    = self::s();
		$bool = array(
			'languages' => array( 'use_language_packs' ),
			'auto'      => array( 'auto_translate', 'refresh_fuzzy', 'require_review', 'mt_notice' ),
			'seo'       => array( 'slug_translation', 'hreflang', 'x_default', 'html_lang' ),
			'switcher'  => array( 'switcher_floating', 'detect_banner' ),
			'advanced'  => array( 'page_cache', 'translate_customer_emails', 'delete_on_uninstall', 'dynamic_translation', 'dynamic_learn' ),
		);
		$new  = array();
		foreach ( isset( $bool[ $tab ] ) ? $bool[ $tab ] : array() as $k ) {
			$new[ $k ] = ! empty( $in[ $k ] );
		}
		switch ( $tab ) {
			case 'languages':
				$def                 = isset( $in['default_lang'] ) && TraduPress_Languages::get( $in['default_lang'] ) ? $in['default_lang'] : $s->default_lang();
				$new['default_lang'] = $def;
				$new['languages']    = array_values(
					array_filter(
						array_map( 'sanitize_key', isset( $in['languages'] ) ? (array) $in['languages'] : array() ),
						static function ( $c ) use ( $def ) {
							return TraduPress_Languages::get( $c ) && $c !== $def;
						}
					)
				);
				break;
			case 'auto':
				$eng           = isset( $in['engine'] ) ? sanitize_key( $in['engine'] ) : '';
				$new['engine'] = 'none' === $eng || array_key_exists( $eng, TraduPress_Engines::classes() ) ? $eng : $s->get( 'engine' );
				if ( ! empty( $in['cloud_token_paste'] ) ) {
					$new['cloud_token'] = trim( sanitize_text_field( $in['cloud_token_paste'] ) );
					if ( 'none' === $new['engine'] ) {
						$new['engine'] = 'cloud';
					}
					delete_transient( 'tradupress_cloud_status' );
					TraduPress_Engine_Cloud::resume();
				}
				$new['llm_instructions']   = isset( $in['llm_instructions'] ) ? sanitize_textarea_field( $in['llm_instructions'] ) : '';
				$new['auto_langs']         = array_map( 'sanitize_key', isset( $in['auto_langs'] ) ? (array) $in['auto_langs'] : array() );
				$new['monthly_char_limit'] = max( 0, (int) ( isset( $in['monthly_char_limit'] ) ? $in['monthly_char_limit'] : 0 ) );
				$new['daily_char_limit']   = max( 0, (int) ( isset( $in['daily_char_limit'] ) ? $in['daily_char_limit'] : 0 ) );
				$new['discovery_per_hour'] = max( 0, (int) ( isset( $in['discovery_per_hour'] ) ? $in['discovery_per_hour'] : 0 ) );
				$new['review_langs']       = array_map( 'sanitize_key', isset( $in['review_langs'] ) ? (array) $in['review_langs'] : array() );
				delete_option( 'tradupress_budget_hit' );
				break;
			case 'seo':
				$new['url_bases']          = isset( $in['url_bases'] ) ? sanitize_textarea_field( $in['url_bases'] ) : '';
			$new['hreflang_method']    = isset( $in['hreflang_method'] ) && 'sitemap' === $in['hreflang_method'] ? 'sitemap' : 'head';
			$new['index_min_coverage'] = min( 100, max( 0, (int) ( isset( $in['index_min_coverage'] ) ? $in['index_min_coverage'] : 80 ) ) );
				TraduPress_Slugs::build_bases( true );
				break;
			case 'switcher':
				foreach ( array( 'switcher_position', 'switcher_style', 'switcher_names' ) as $k ) {
					$new[ $k ] = isset( $in[ $k ] ) ? sanitize_key( $in[ $k ] ) : $s->get( $k );
				}
				$new['switcher_menu'] = isset( $in['switcher_menu'] ) ? sanitize_key( $in['switcher_menu'] ) : '';
				break;
			case 'advanced':
				$new['excluded_selectors'] = isset( $in['excluded_selectors'] ) ? sanitize_textarea_field( $in['excluded_selectors'] ) : '';
				$new['excluded_paths']     = isset( $in['excluded_paths'] ) ? sanitize_textarea_field( $in['excluded_paths'] ) : '';
				$new['fuzzy_threshold']    = min( 100, max( 40, (int) ( isset( $in['fuzzy_threshold'] ) ? $in['fuzzy_threshold'] : 75 ) ) );
				break;
		}
		$s->update( $new );
		tradupress()->store->bump_gen_all();
		$msg = __( 'Settings saved.', 'tradu' );
		if ( 'languages' === $tab && $s->get( 'use_language_packs' ) ) {
			$msg .= ' ' . self::install_language_packs( $s->extra_langs() );
		}
		self::back( 'tradupress-settings', $msg, array( 'tab' => $tab ) );
	}

	private static function install_language_packs( array $langs ) {
		// The same permission WordPress asks for to install a language (on a network: super
		// admins only, because language files are shared by every site).
		if ( ! current_user_can( 'install_languages' ) ) {
			return '';
		}
		// Core's language-pack API (wp_can_install_language_pack(), wp_download_language_pack())
		// is not part of wp-admin/includes/admin.php, so admin-post.php does not load it.
		if ( ! function_exists( 'wp_can_install_language_pack' ) ) {
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		}
		if ( ! wp_can_install_language_pack() ) {
			return '';
		}
		$installed = get_available_languages();
		$done      = array();
		foreach ( $langs as $l ) {
			$loc = TraduPress_Languages::locale( $l );
			if ( 'en_US' === $loc || in_array( $loc, $installed, true ) ) {
				continue;
			}
			if ( wp_download_language_pack( $loc ) ) {
				$done[] = $loc;
			}
		}
		if ( $done ) {
			// Plugin/theme packs for the new locales.
			wp_clean_update_cache();
			wp_update_plugins();
			wp_update_themes();
			// wp_download_language_pack() has already loaded the upgrader classes.
			if ( class_exists( 'Language_Pack_Upgrader' ) && class_exists( 'Automatic_Upgrader_Skin' ) ) {
				$up = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
				$up->bulk_upgrade();
			}
			/* translators: %s: locales */
			return sprintf( __( 'Installed WordPress translations: %s.', 'tradu' ), implode( ', ', $done ) );
		}
		return '';
	}

	/* ======================================================= Glossary */

	public static function page_glossary() {
		$entries   = TraduPress_Glossary::all();
		$entries[] = array(
			'term'        => '',
			'lang'        => '',
			'translation' => '',
			'case'        => false,
		);
		echo '<div class="wrap tdp-wrap"><h1>' . esc_html__( 'Glossary', 'tradu' ) . '</h1><p>' . esc_html__( 'Brand names and fixed terms. Used by the visual editor hints and sent to Tradu Cloud with every automatic translation.', 'tradu' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tradupress_glossary' );
		echo '<input type="hidden" name="action" value="tradupress_glossary"><table class="widefat striped tdp-glossary"><thead><tr><th>' . esc_html__( 'Term', 'tradu' ) . '</th><th>' . esc_html__( 'Language', 'tradu' ) . '</th><th>' . esc_html__( 'Translation (empty = never translate)', 'tradu' ) . '</th><th>' . esc_html__( 'Case-sensitive', 'tradu' ) . '</th></tr></thead><tbody>';
		foreach ( $entries as $i => $e ) {
			echo '<tr><td><input type="text" name="g[' . (int) $i . '][term]" value="' . esc_attr( $e['term'] ) . '" aria-label="' . esc_attr__( 'Term', 'tradu' ) . '"></td><td><select name="g[' . (int) $i . '][lang]" aria-label="' . esc_attr__( 'Language', 'tradu' ) . '"><option value="">' . esc_html__( 'All languages', 'tradu' ) . '</option>';
			foreach ( self::s()->extra_langs() as $l ) {
				echo '<option value="' . esc_attr( $l ) . '" ' . selected( $e['lang'], $l, false ) . '>' . esc_html( TraduPress_Languages::name( $l ) ) . '</option>';
			}
			echo '</select></td><td><input type="text" name="g[' . (int) $i . '][translation]" value="' . esc_attr( $e['translation'] ) . '" aria-label="' . esc_attr__( 'Translation', 'tradu' ) . '"></td><td><input type="checkbox" name="g[' . (int) $i . '][case]" value="1" ' . checked( ! empty( $e['case'] ), true, false ) . ' aria-label="' . esc_attr__( 'Case-sensitive', 'tradu' ) . '"></td></tr>';
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Save to get another empty row. Clear a term to delete the row.', 'tradu' ) . '</p>';
		submit_button();
		echo '</form></div>';
	}

	public static function handle_glossary() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_glossary' );
		$rows = array();
		// Every value arrives as plain text; each field is then narrowed to its own type.
		$raw = isset( $_POST['g'] ) && is_array( $_POST['g'] ) ? map_deep( wp_unslash( $_POST['g'] ), 'sanitize_text_field' ) : array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$rows[] = array(
				'term'        => isset( $row['term'] ) && is_string( $row['term'] ) ? sanitize_text_field( $row['term'] ) : '',
				'lang'        => isset( $row['lang'] ) && is_string( $row['lang'] ) ? sanitize_key( $row['lang'] ) : '',
				'translation' => isset( $row['translation'] ) && is_string( $row['translation'] ) ? sanitize_text_field( $row['translation'] ) : '',
				'case'        => ! empty( $row['case'] ),
			);
		}
		TraduPress_Glossary::save_all( $rows );
		self::back( 'tradupress-glossary', __( 'Glossary saved.', 'tradu' ) );
	}

	/* ======================================================= Import / Export */

	public static function page_io() {
		$langs = self::s()->extra_langs();
		echo '<div class="wrap tdp-wrap"><h1>' . esc_html__( 'Import / Export', 'tradu' ) . '</h1><p>' . esc_html__( 'Your translations are yours. Standard formats work with any translation agency or CAT tool (Trados, memoQ, Poedit, Crowdin, Lokalise…).', 'tradu' ) . '</p>';
		echo '<div class="tdp-io"><div class="card"><h2>' . esc_html__( 'Export', 'tradu' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tradupress_export' );
		echo '<input type="hidden" name="action" value="tradupress_export"><p><label>' . esc_html__( 'Language', 'tradu' ) . ' <select name="lang">';
		foreach ( $langs as $l ) {
			echo '<option value="' . esc_attr( $l ) . '">' . esc_html( TraduPress_Languages::name( $l ) ) . '</option>';
		}
		echo '</select></label></p><p><label>' . esc_html__( 'Format', 'tradu' ) . ' <select name="format"><option value="xliff">XLIFF 1.2</option><option value="po">PO (gettext)</option><option value="csv">CSV (Excel)</option></select></label></p>';
		echo '<p><label>' . esc_html__( 'Strings', 'tradu' ) . ' <select name="status"><option value="all">' . esc_html__( 'All', 'tradu' ) . '</option><option value="untranslated">' . esc_html__( 'Untranslated only (send to a translator)', 'tradu' ) . '</option><option value="fuzzy">' . esc_html__( 'Needs review', 'tradu' ) . '</option><option value="machine">' . esc_html__( 'Machine only', 'tradu' ) . '</option><option value="reviewed">' . esc_html__( 'Reviewed only', 'tradu' ) . '</option></select></label></p>';
		submit_button( __( 'Download', 'tradu' ), 'primary', 'submit', false );
		echo '</form></div>';

		echo '<div class="card"><h2>' . esc_html__( 'Import', 'tradu' ) . '</h2><form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tradupress_import' );
		echo '<input type="hidden" name="action" value="tradupress_import"><p><input type="file" name="file" accept=".xlf,.xliff,.po,.csv" required></p><p><label>' . esc_html__( 'Language', 'tradu' ) . ' <select name="lang"><option value="">' . esc_html__( 'From the file', 'tradu' ) . '</option>';
		foreach ( $langs as $l ) {
			echo '<option value="' . esc_attr( $l ) . '">' . esc_html( TraduPress_Languages::name( $l ) ) . '</option>';
		}
		echo '</select></label></p><p><label><input type="checkbox" name="as_machine" value="1"> ' . esc_html__( 'Import as machine translations (not reviewed)', 'tradu' ) . '</label></p>';
		submit_button( __( 'Import', 'tradu' ), 'primary', 'submit', false );
		echo '</form></div>';

		$mig = TraduPress_Io::available_migrations();
		echo '<div class="card"><h2>' . esc_html__( 'Migrate from another plugin', 'tradu' ) . '</h2>';
		if ( $mig ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tradupress_migrate' );
			echo '<input type="hidden" name="action" value="tradupress_migrate">';
			foreach ( $mig as $k => $label ) {
				echo '<p><button class="button" name="from" value="' . esc_attr( $k ) . '">' . esc_html( sprintf( /* translators: %s: plugin */ __( 'Import translations from %s', 'tradu' ), $label ) ) . '</button></p>';
			}
			echo '<p class="description">' . esc_html__( 'Data of the other plugin is read only, never changed. WPML / Polylang: translated posts are matched sentence by sentence; their translated slugs are kept.', 'tradu' ) . '</p></form>';
		} else {
			echo '<p>' . esc_html__( 'No TranslatePress, WPML or Polylang data found on this site.', 'tradu' ) . '</p>';
		}
		echo '</div></div>';
		echo '<p>' . esc_html__( 'WP-CLI:', 'tradu' ) . ' <code>wp tradupress export --lang=fr --format=xliff --file=fr.xlf</code> · <code>wp tradupress import fr.xlf</code> · <code>wp tradupress migrate translatepress</code></p></div>';
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_export' );
		$lang   = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
		$format = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : '';
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$ext    = array(
			'xliff' => 'xlf',
			'po'    => 'po',
			'csv'   => 'csv',
		);
		if ( ! in_array( $lang, self::s()->extra_langs(), true ) ) {
			self::back( 'tradupress-io', __( 'Pick a language to export.', 'tradu' ) );
		}
		$format = isset( $ext[ $format ] ) ? $format : 'xliff';
		$status = in_array( $status, array( 'untranslated', 'machine', 'fuzzy', 'reviewed' ), true ) ? $status : 'all';
		$body   = TraduPress_Io::export( $lang, $format, $status );
		nocache_headers();
		header( 'Content-Type: ' . ( 'csv' === $format ? 'text/csv' : 'application/octet-stream' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="tradupress-' . $lang . '-' . gmdate( 'Ymd' ) . '.' . $ext[ $format ] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		// The response is a translation file (XLIFF, PO or CSV) sent as a download, never HTML.
		// TraduPress_Io encodes every value for the format of the file while it builds it: XML
		// entities, PO string quoting, CSV quoting with spreadsheet formulas neutralised.
		file_put_contents( 'php://output', $body );
		exit;
	}

	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_import' );
		// The file stays in PHP's temporary upload folder: it is read once and never kept on the server.
		$tmp   = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the path PHP gave the upload; checked with is_uploaded_file() below.
		$error = isset( $_FILES['file']['error'] ) ? absint( $_FILES['file']['error'] ) : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::back( 'tradupress-io', __( 'No file uploaded.', 'tradu' ) );
		}
		$name = isset( $_FILES['file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ) : '';
		$type = wp_check_filetype(
			$name,
			array(
				'xlf|xliff' => 'application/xliff+xml',
				'po'        => 'text/x-gettext-translation',
				'csv'       => 'text/csv',
			)
		);
		$size = isset( $_FILES['file']['size'] ) ? absint( $_FILES['file']['size'] ) : 0;
		if ( ! $type['ext'] ) {
			self::back( 'tradupress-io', __( 'Please upload an XLIFF, PO or CSV file.', 'tradu' ) );
		}
		if ( $size > 50 * MB_IN_BYTES ) {
			self::back( 'tradupress-io', __( 'The file is too large (50 MB at most).', 'tradu' ) );
		}
		$contents = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded file checked with is_uploaded_file() above; it is only read.
		$lang     = isset( $_POST['lang'] ) ? sanitize_key( $_POST['lang'] ) : '';
		$status   = ! empty( $_POST['as_machine'] ) ? TraduPress_Store::MACHINE : TraduPress_Store::REVIEWED;
		$res      = TraduPress_Io::import( (string) $contents, $lang, $status );
		if ( is_wp_error( $res ) ) {
			self::back( 'tradupress-io', $res->get_error_message() );
		}
		/* translators: 1: count 2: language 3: skipped */
		self::back( 'tradupress-io', sprintf( __( 'Imported %1$d translations into %2$s (%3$d empty or skipped).', 'tradu' ), $res['imported'], TraduPress_Languages::name( $res['lang'] ), $res['skipped'] ) );
	}

	public static function handle_migrate() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_migrate' );
		$from = isset( $_POST['from'] ) ? sanitize_key( $_POST['from'] ) : '';
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a one-off import started by an administrator; it can take minutes on a large site.
		}
		switch ( $from ) {
			case 'translatepress':
				$r = TraduPress_Io::migrate_translatepress();
				break;
			case 'wpml':
				$r = TraduPress_Io::migrate_wpml();
				break;
			case 'polylang':
				$r = TraduPress_Io::migrate_polylang();
				break;
			default:
				$r = array();
		}
		$parts = array();
		foreach ( $r as $l => $n ) {
			$parts[] = TraduPress_Languages::name( $l ) . ': ' . $n;
		}
		/* translators: %s: list such as "French: 120, German: 80" */
		self::back( 'tradupress-io', $parts ? sprintf( __( 'Imported: %s. Enable those languages in Settings if needed.', 'tradu' ), implode( ', ', $parts ) ) : __( 'Nothing to import.', 'tradu' ) );
	}

	/* ======================================================= Health */

	public static function page_health() {
		global $wpdb;
		$s      = self::s();
		$engine = TraduPress_Engines::get();
		$checks = array();

		$checks[] = array( TraduPress_Installer::is_ready(), __( 'Database tables', 'tradu' ), TraduPress_Installer::is_ready() ? __( 'Up to date', 'tradu' ) : (string) get_option( TraduPress_Installer::OPT_ERROR, __( 'Pending', 'tradu' ) ) );
		$checks[] = array( ! TraduPress_Router::plain_permalinks(), __( 'Pretty permalinks', 'tradu' ), TraduPress_Router::plain_permalinks() ? __( 'Plain permalinks: languages use ?lang=fr. Choose another structure in Settings → Permalinks for /fr/ URLs.', 'tradu' ) : __( 'OK — languages use /code/ folders', 'tradu' ) );
		$dir      = TraduPress_Translator::cache_dir();
		$writable = TraduPress_Translator::cache_ready() && wp_is_writable( $dir );
		$checks[] = array( $writable, __( 'Page cache folder', 'tradu' ), $writable ? $dir : __( 'Not writable — translated pages are not cached (slower).', 'tradu' ) );
		$checks[] = array( (bool) $s->extra_langs(), __( 'Languages', 'tradu' ), implode( ', ', array_map( array( 'TraduPress_Languages', 'name' ), $s->all_langs() ) ) );
		$checks[] = array( $engine && $engine->ready(), __( 'Machine translation', 'tradu' ), $engine ? ( $engine->ready() ? $engine->label() : $engine->label() . ' — ' . __( 'key missing', 'tradu' ) ) : __( 'Not configured (manual only)', 'tradu' ) );
		$conf     = TraduPress_Compat::conflicting_plugins();
		$checks[] = array( ! $conf, __( 'Other multilingual plugins', 'tradu' ), $conf ? implode( ', ', $conf ) : __( 'None', 'tradu' ) );
		$cron     = wp_next_scheduled( 'tradupress_cron' );
		$checks[] = array( (bool) $cron, __( 'Background worker', 'tradu' ), $cron ? sprintf( /* translators: %s: time */ __( 'Next run in %s', 'tradu' ), human_time_diff( $cron ) ) . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? ' (' . __( 'WP-Cron disabled: make sure a system cron calls wp-cron.php, or run "wp tradupress translate"', 'tradu' ) . ')' : '' ) : __( 'Not scheduled', 'tradu' ) );

		echo '<div class="wrap tdp-wrap"><h1>' . esc_html__( 'Health', 'tradu' ) . '</h1><p>' . esc_html__( 'Everything Tradu knows about its state, in one place — copy it into a support request, or fix it yourself.', 'tradu' ) . '</p>';
		echo '<table class="widefat striped tdp-health"><tbody>';
		foreach ( $checks as $c ) {
			echo '<tr><td class="tdp-ok-' . ( $c[0] ? 'yes' : 'no' ) . '">' . ( $c[0] ? '✔' : '!' ) . '</td><th scope="row">' . esc_html( $c[1] ) . '</th><td>' . esc_html( $c[2] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$integ = TraduPress_Compat::detected_integrations();
		echo '<h2>' . esc_html__( 'Detected plugins & builders', 'tradu' ) . '</h2><p>' . ( $integ ? esc_html( implode( ' · ', $integ ) ) : esc_html__( 'None', 'tradu' ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Builder editors (Elementor, Divi, Bricks, Breakdance, Oxygen, Beaver, WPBakery, Customizer…) are never processed. JSON, REST, AJAX and feeds are never touched.', 'tradu' ) . '</p>';

		$stats = tradupress()->store->stats();
		$size  = 0;
		foreach ( TraduPress_Installer::tables() as $t ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the size of the plugin's tables for the Health screen; WordPress has no API for it.
			$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT (data_length + index_length) AS s FROM information_schema.TABLES WHERE table_schema = %s AND table_name = %s', DB_NAME, $t ), ARRAY_A );
			$size += $row ? (int) $row['s'] : 0;
		}
		echo '<h2>' . esc_html__( 'Data', 'tradu' ) . '</h2><p>' . esc_html(
			sprintf(
				/* translators: 1: strings 2: words 3: size 4: queue 5: failed */
				__( '%1$s unique strings (%2$s words) · database size %3$s · queue %4$s pending, %5$s failed', 'tradu' ),
				number_format_i18n( $stats['strings'] ),
				number_format_i18n( $stats['words'] ),
				size_format( $size ),
				number_format_i18n( tradupress()->store->queue_count() ),
				number_format_i18n( tradupress()->store->queue_count( 'failed' ) )
			)
		) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tdp-inline-forms">';
		wp_nonce_field( 'tradupress_health' );
		echo '<button class="button" name="action" value="tradupress_flush_cache">' . esc_html__( 'Clear translated page cache', 'tradu' ) . '</button> <button class="button" name="action" value="tradupress_retry_failed">' . esc_html__( 'Retry failed queue items', 'tradu' ) . '</button> <button class="button" name="action" value="tradupress_clear_log">' . esc_html__( 'Clear log', 'tradu' ) . '</button></form>';

		$log = TraduPress_Log::all();
		echo '<h2>' . esc_html__( 'Recent events', 'tradu' ) . '</h2>';
		if ( $log ) {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $log as $l ) {
				echo '<tr><td style="width:170px">' . esc_html( wp_date( 'Y-m-d H:i:s', $l['time'] ) ) . '</td><td style="width:60px">' . esc_html( $l['level'] ) . '</td><td><code>' . esc_html( $l['msg'] ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'Nothing logged.', 'tradu' ) . '</p>';
		}
		echo '<h2>' . esc_html__( 'System report', 'tradu' ) . '</h2><textarea class="large-text code tdp-select-all" rows="8" readonly>' . esc_textarea(
			'Tradu ' . TRADUPRESS_VERSION . ' (db ' . get_option( TraduPress_Installer::OPT_VERSION ) . ")\nWordPress " . get_bloginfo( 'version' ) . ' · PHP ' . PHP_VERSION . ' · ' . $wpdb->db_server_info() . "\nTheme: " . wp_get_theme()->get( 'Name' ) . "\nLanguages: " . implode( ',', $s->all_langs() ) . "\nEngine: " . $s->get( 'engine' ) . "\nIntegrations: " . implode( ', ', $integ ) . "\nConflicts: " . implode( ', ', $conf ) . "\nStrings: " . $stats['strings']
		) . '</textarea></div>';
	}

	public static function handle_flush_cache() {
		self::health_guard();
		TraduPress_Translator::flush_cache();
		TraduPress_Slugs::flush();
		self::back( 'tradupress-health', __( 'Cache cleared.', 'tradu' ) );
	}

	public static function handle_clear_log() {
		self::health_guard();
		TraduPress_Log::clear();
		self::back( 'tradupress-health', __( 'Log cleared.', 'tradu' ) );
	}

	public static function handle_retry_failed() {
		self::health_guard();
		$n = tradupress()->queue->retry_failed();
		/* translators: %d: count */
		self::back( 'tradupress-health', sprintf( __( '%d items re-queued.', 'tradu' ), $n ) );
	}

	/** "Translate whole site": start, progress, pause/resume/stop (admin.js keeps it current). */
	private static function site_job_panel() {
		$p = TraduPress_Site_Job::progress();
		echo '<div class="tdp-job" id="tdp-job" data-progress="' . esc_attr( wp_json_encode( $p ) ) . '">';
		echo '<h3>' . esc_html__( 'Translate whole site', 'tradu' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Translates every published post, page, product, category, tag and menu in the background — you can close this page. Each page goes live in a language as soon as its text is translated; until then visitors see the original. Pages you edit are translated first.', 'tradu' ) . '</p>';
		echo '<div class="tdp-job-start"' . ( in_array( $p['state'], array( 'running', 'paused' ), true ) ? ' hidden' : '' ) . '>';
		foreach ( self::s()->extra_langs() as $l ) {
			if ( ! TraduPress_Engine_Cloud::supports( $l ) ) {
				printf( '<label class="tdp-check tdp-na"><input type="checkbox" class="tdp-job-lang" value="%s" disabled> %s <small>%s</small></label> ', esc_attr( $l ), esc_html( TraduPress_Languages::name( $l ) ), esc_html__( '(not on your current plan yet)', 'tradu' ) );
				continue;
			}
			printf( '<label class="tdp-check"><input type="checkbox" class="tdp-job-lang" value="%s" checked> %s</label> ', esc_attr( $l ), esc_html( TraduPress_Languages::name( $l ) ) );
		}
		echo ' <button type="button" class="button button-primary" data-job="start">' . esc_html__( 'Translate whole site', 'tradu' ) . '</button></div>';
		echo '<div class="tdp-job-run"' . ( in_array( $p['state'], array( 'running', 'paused' ), true ) ? '' : ' hidden' ) . '>';
		echo '<div class="tdp-job-langs"></div><p class="tdp-job-wait" aria-live="polite"></p><p class="tdp-job-eta"></p>';
		echo '<button type="button" class="button" data-job="pause">' . esc_html__( 'Pause', 'tradu' ) . '</button> ';
		echo '<button type="button" class="button" data-job="resume">' . esc_html__( 'Resume', 'tradu' ) . '</button> ';
		echo '<button type="button" class="button-link-delete" data-job="stop">' . esc_html__( 'Stop and clear the backlog', 'tradu' ) . '</button>';
		echo '</div><p class="tdp-job-skip description"' . ( empty( $p['skipped'] ) ? ' hidden' : '' ) . '></p><p class="tdp-job-done"' . ( 'done' === $p['state'] ? '' : ' hidden' ) . '>' . esc_html__( 'Your whole site is translated. New and edited content keeps being translated automatically.', 'tradu' ) . '</p>';
		echo '</div>';
	}

	/* ======================================================= Tradu Cloud */

	private static function cloud_guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( $action );
	}

	/** Start the connect flow: a one-time state bound to this user, then off to cloud.tradupress.com. */
	public static function handle_cloud_connect() {
		self::cloud_guard( 'tradupress_cloud_connect' );
		$state = wp_generate_password( 32, false );
		set_transient( 'tradupress_cloud_state_' . get_current_user_id(), $state, 30 * MINUTE_IN_SECONDS );
		$url  = TraduPress_Engine_Cloud::connect_url( admin_url( 'admin-post.php?action=tradupress_cloud_callback' ), $state );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		// The connect page is on the Cloud's own host: allow that one host for this redirect.
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/** Return from cloud.tradupress.com with a one-time code, exchanged server-to-server for the site token. */
	public static function handle_cloud_callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		$key      = 'tradupress_cloud_state_' . get_current_user_id();
		$expected = (string) get_transient( $key );
		delete_transient( $key );
		// The one-time state replaces a nonce here: it was created for this user in handle_cloud_connect().
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time state is checked below instead of a nonce.
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		if ( '' === $expected || '' === $code || ! hash_equals( $expected, $state ) ) {
			self::back( 'tradupress-settings', __( 'Tradu Cloud: the connection could not be verified. Please try again.', 'tradu' ), array( 'tab' => 'auto' ) );
		}
		$res = TraduPress_Engine_Cloud::exchange( $code );
		if ( is_wp_error( $res ) ) {
			// Shown as an error notice on the next page; the link is ours, never taken from the URL.
			$d = $res->get_error_data();
			set_transient(
				'tradupress_cloud_notice_' . get_current_user_id(),
				array(
					'message'   => $res->get_error_message(),
					'link'      => is_array( $d ) && isset( $d['link'] ) ? (string) $d['link'] : '',
					'link_text' => is_array( $d ) && isset( $d['link_text'] ) ? (string) $d['link_text'] : '',
				),
				5 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( admin_url( 'admin.php?page=tradupress-settings&tab=auto' ) );
			exit;
		}
		$s   = self::s();
		$new = array(
			'cloud_token'   => $res['token'],
			'cloud_site_id' => $res['site_id'],
		);
		if ( 'none' === $s->get( 'engine' ) ) {
			$new['engine'] = 'cloud';
		}
		$s->update( $new );
		delete_transient( 'tradupress_cloud_status' );
		TraduPress_Engine_Cloud::resume();
		self::back( 'tradupress-settings', __( 'Connected to Tradu Cloud.', 'tradu' ), array( 'tab' => 'auto' ) );
	}

	public static function handle_cloud_disconnect() {
		self::cloud_guard( 'tradupress_cloud_disconnect' );
		$s     = self::s();
		$cloud = new TraduPress_Engine_Cloud( $s );
		$cloud->revoke();
		$new = array(
			'cloud_token'   => '',
			'cloud_site_id' => '',
		);
		if ( 'cloud' === $s->get( 'engine' ) ) {
			$new['engine'] = 'none';
		}
		$s->update( $new );
		delete_transient( 'tradupress_cloud_status' );
		TraduPress_Engine_Cloud::resume();
		self::back( 'tradupress-settings', __( 'Disconnected. Your translations stay on this site.', 'tradu' ), array( 'tab' => 'auto' ) );
	}

	public static function handle_cloud_refresh() {
		self::cloud_guard( 'tradupress_cloud_refresh' );
		$cloud = new TraduPress_Engine_Cloud( self::s() );
		$st    = $cloud->status( true );
		self::back( 'tradupress-settings', is_wp_error( $st ) ? $st->get_error_message() : __( 'Usage refreshed.', 'tradu' ), array( 'tab' => 'auto' ) );
	}

	/** Plan, allowance and usage as reported by the Cloud (the service is the source of truth). */
	private static function cloud_status_html( array $st ) {
		$int  = function ( $k ) use ( $st ) {
			return isset( $st[ $k ] ) && is_numeric( $st[ $k ] ) ? (int) $st[ $k ] : null;
		};
		$plan = isset( $st['plan_label'] ) ? (string) $st['plan_label'] : ( isset( $st['plan'] ) ? (string) $st['plan'] : '' );
		$lim  = $int( 'words_limit' );
		$used = $int( 'words_used' );
		$left = $int( 'words_remaining' );
		echo '<table class="widefat striped tdp-narrow"><tbody>';
		echo '<tr><th>' . esc_html__( 'Plan', 'tradu' ) . '</th><td>' . esc_html( $plan ? $plan : '—' ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Words this period', 'tradu' ) . '</th><td>' . esc_html( null === $used ? '—' : number_format_i18n( $used ) ) . ' / ' . esc_html( null === $lim ? '∞' : number_format_i18n( $lim ) ) . '</td></tr>';
		if ( null !== $left ) {
			echo '<tr><th>' . esc_html__( 'Remaining', 'tradu' ) . '</th><td>' . esc_html( number_format_i18n( $left ) ) . '</td></tr>';
		}
		if ( ! empty( $st['period_end'] ) ) {
			$ts = strtotime( (string) $st['period_end'] );
			echo '<tr><th>' . esc_html__( 'Renews', 'tradu' ) . '</th><td>' . esc_html( $ts ? wp_date( get_option( 'date_format' ), $ts ) : (string) $st['period_end'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$manage = TraduPress_Engine_Cloud::account_url( isset( $st['manage_url'] ) ? (string) $st['manage_url'] : '' );
		echo '<p><a href="' . esc_url( $manage ) . '" target="_blank" rel="noopener">' . esc_html__( 'Manage your plan on cloud.tradupress.com', 'tradu' ) . '</a></p>';
	}

	/**
	 * Which of the site's languages the current Cloud plan covers. The Cloud sends a language list
	 * only when it limits this site; without one, nothing is shown (there is no limit to explain).
	 */
	private static function cloud_languages_html() {
		$extra = self::s()->extra_langs();
		if ( ! $extra || null === TraduPress_Engine_Cloud::languages() ) {
			return;
		}
		$ok = array();
		$na = array();
		foreach ( $extra as $l ) {
			if ( TraduPress_Engine_Cloud::supports( $l ) ) {
				$ok[] = TraduPress_Languages::name( $l );
			} else {
				$na[] = TraduPress_Languages::name( $l );
			}
		}
		if ( ! $na ) {
			return;
		}
		$text = $ok
			/* translators: 1: languages covered, e.g. "French, German" 2: languages not covered, e.g. "Portuguese" */
			? sprintf( __( 'On your current plan, automatic translation covers %1$s. Not available yet: %2$s (you can translate by hand or import a file).', 'tradu' ), implode( ', ', $ok ), implode( ', ', $na ) )
			/* translators: %s: languages not covered, e.g. "Portuguese" */
			: sprintf( __( 'On your current plan, automatic translation isn\'t available yet for %s: translate by hand or import a file.', 'tradu' ), implode( ', ', $na ) );
		echo '<p class="description tdp-lang-cover">' . esc_html( $text ) . '</p>';
	}

	private static function health_guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_health' );
	}

	public static function handle_retry_upgrade() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tradu' ) );
		}
		check_admin_referer( 'tradupress_retry_upgrade' );
		delete_option( 'tradupress_upgrade_lock' );
		TraduPress_Installer::maybe_upgrade( true );
		wp_safe_redirect( admin_url( 'admin.php?page=tradupress-health' ) );
		exit;
	}

	/* ======================================================= Translator accounts */

	public static function user_fields( $user ) {
		if ( ! current_user_can( 'manage_options' ) || ! user_can( $user, TraduPress_Roles::CAP ) ) {
			return;
		}
		$allowed = TraduPress_Roles::user_langs( $user->ID );
		echo '<h2>Tradu</h2><table class="form-table" role="presentation"><tr><th>' . esc_html__( 'May translate', 'tradu' ) . '</th><td>';
		wp_nonce_field( 'tradupress_user', 'tradupress_user_nonce' );
		foreach ( self::s()->extra_langs() as $l ) {
			echo '<label class="tdp-check"><input type="checkbox" name="tradupress_langs[]" value="' . esc_attr( $l ) . '" ' . checked( in_array( $l, $allowed, true ), true, false ) . '> ' . esc_html( TraduPress_Languages::name( $l ) ) . '</label> ';
		}
		echo '<p class="description">' . esc_html__( 'None ticked = all languages. Give translators the "Translator" role: they can only translate.', 'tradu' ) . '</p></td></tr></table>';
	}

	public static function save_user_fields( $user_id ) {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['tradupress_user_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['tradupress_user_nonce'] ), 'tradupress_user' ) ) {
			return;
		}
		$langs = isset( $_POST['tradupress_langs'] ) ? array_map( 'sanitize_key', (array) $_POST['tradupress_langs'] ) : array();
		TraduPress_Roles::set_user_langs( $user_id, array_intersect( $langs, self::s()->extra_langs() ) );
	}
}
