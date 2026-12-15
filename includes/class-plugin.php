<?php
/**
 * Plugin container: wires every component together.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

final class TraduPress_Plugin {

	/** @var TraduPress_Plugin */
	private static $instance;

	/** @var TraduPress_Settings */
	public $settings;

	/** @var TraduPress_Router */
	public $router;

	/** @var TraduPress_Store */
	public $store;

	/** @var TraduPress_Translator */
	public $translator;

	/** @var TraduPress_Queue */
	public $queue;

	/** @var bool */
	private $booted = false;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted   = true;
		$this->settings = new TraduPress_Settings();
		$this->store    = new TraduPress_Store();
		$this->router   = new TraduPress_Router( $this->settings );
		$this->queue    = new TraduPress_Queue( $this->settings, $this->store );

		// Never let a pending/failed migration take the site down: run it in the background, keep serving.
		add_action( 'admin_init', array( 'TraduPress_Installer', 'maybe_upgrade' ) );
		add_action( 'tradupress_run_upgrade', array( 'TraduPress_Installer', 'maybe_upgrade' ) );
		add_action( 'admin_init', array( 'TraduPress_Installer', 'maybe_upgrade_data' ), 20 );
		add_action( 'tradupress_cron', array( 'TraduPress_Installer', 'maybe_upgrade_data' ), 1 );
		add_filter( 'wpmu_drop_tables', array( 'TraduPress_Installer', 'site_tables' ), 10, 2 );
		add_action( 'wp_uninitialize_site', array( 'TraduPress_Installer', 'site_deleted' ) );

		if ( ! TraduPress_Installer::is_ready() ) {
			// Schema not ready yet: passthrough mode (site untouched) + admin notice.
			add_action( 'admin_notices', array( 'TraduPress_Installer', 'notice_not_ready' ) );
			// Keep /fr/... URLs working (shown untranslated) instead of 404s while the update is pending.
			global $wpdb;
			$suppress = $wpdb->suppress_errors( true );
			$this->router->early_parse();
			$wpdb->suppress_errors( $suppress );
			if ( is_admin() ) {
				$this->load_admin();
			}
			return;
		}

		$this->router->early_parse();

		add_action( 'init', array( $this, 'init' ), 0 );
		$this->queue->hooks();
		TraduPress_Site_Job::hooks();
		TraduPress_Rest::hooks();
		TraduPress_Content_Watcher::hooks();
		TraduPress_Email::hooks();
		TraduPress_Woo::hooks();
		TraduPress_Blocks::hooks();
		add_action( 'wp_loaded', array( 'TraduPress_Slugs', 'build_bases' ) );
		TraduPress_Media::hooks();
		TraduPress_Dynamic::hooks();

		if ( is_admin() ) {
			$this->load_admin();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'tradupress', 'TraduPress_Cli' );
		}
	}

	private function load_admin() {
		TraduPress_Admin::hooks();
		TraduPress_Metabox::hooks();
	}


	public function init() {
		TraduPress_Roles::ensure();
		$this->router->hooks();
		TraduPress_Seo::hooks( $this->router, $this->settings );
		TraduPress_Switcher::hooks();
		add_action( 'admin_bar_menu', array( 'TraduPress_Editor', 'admin_bar' ), 80 );
		TraduPress_Editor::hooks();

		$this->translator = new TraduPress_Translator( $this->settings, $this->router, $this->store, $this->queue );
		$this->translator->hooks();
	}
}
