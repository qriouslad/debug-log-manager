<?php

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// We're using the singleton design pattern
// https://code.tutsplus.com/articles/design-patterns-in-wordpress-the-singleton-pattern--wp-31621
// https://carlalexander.ca/singletons-in-wordpress/
// https://torquemag.io/2016/11/singletons-wordpress-good-evil/

/**
 * Main class of the plugin used to add functionalities
 *
 * @since 1.0.0
 */
class Debug_Log_Manager {

	// Refers to a single instance of this class
	private static $instance = null;

	// For the debug log object
	private $debug_log;

	// For the wp-config object
	private $wp_config;

	// For the log trimmer object
	private $log_trimmer;

	/**
	 * Creates or returns a single instance of this class
	 *
	 * @return Debug_Log_Manager a single instance of this class.
	 */
	public static function get_instance() {

		if ( null == self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;

	}

	/**
	 * Initialize plugin functionalities
	 */
	private function __construct() {

		global $pagenow;

		// Register admin menu and subsequently the main admin page
		add_action( 'admin_menu', [ $this, 'register_admin_menu' ] );

		// Do not display any admin notices while viewing logs.
		add_action( 'admin_notices', [ $this, 'suppress_admin_notices' ], 0 );
		add_action( 'all_admin_notices', [ $this, 'suppress_generic_notices' ], 0 );

		// Add action links
		add_filter( 'plugin_action_links_'.DLM__SLUG.'/'.DLM__SLUG.'.php', [ $this, 'action_links' ] );
		add_filter( 'network_admin_plugin_action_links_'.DLM__SLUG.'/'.DLM__SLUG.'.php', [ $this, 'action_links' ] );

		if ( is_admin() && $this->is_dlm() ) {

			// Update footer text
			add_filter( 'admin_footer_text', [ $this, 'footer_text' ] );
			
			// Replace WP version text in footer
			add_filter( 'update_footer', [ $this, 'footer_version_text' ], 20 );

		}

		// Enqueue admin scripts and styles only on the plugin's main page. The hook suffix and capability are checked in the callback.
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_scripts' ] );

		// Enqueue admin scripts and styles on plugin editor page
		if ( 'plugin-editor.php' === $pagenow ) {
			add_action( 'admin_enqueue_scripts', [ $this, 'plugin_editor_scripts' ] );
		}

		// Enqueue admin scripts and styles on theme editor page
		if ( 'theme-editor.php' === $pagenow ) {
			add_action( 'admin_enqueue_scripts', [ $this, 'theme_editor_scripts' ] );
		}

		// Add admin bar icon if error logging is enabled and admin URL is not the plugin's main page. It will show on on the front end too (when logged-in), as we're also logging JavaScript errors.

		if ( DLM\Classes\Debug_Log::is_logging_enabled() && ! $this->is_dlm() ) {

			// https://developer.wordpress.org/reference/hooks/admin_bar_menu/
			add_action( 'admin_bar_menu', [ $this, 'admin_bar_icon' ], 100 );

		}

		// Add dashboard widget
		add_action( 'wp_dashboard_setup', [ $this, 'add_dashboard_widget' ] );
		
		// Add inline CSS for the admin bar icon (menu item)
		add_action( 'admin_enqueue_scripts', [ $this, 'admin_bar_icon_css' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'admin_bar_icon_css' ] );

		// Enqueue public scripts and styles
		add_action( 'wp_enqueue_scripts', [ $this, 'public_scripts' ] );

		// Schedule log trim cron for existing installs upgraded without re-activation.
		if ( self::is_allowed_site() && ! wp_next_scheduled( 'dlm_trim_debug_log' ) ) {
			wp_schedule_event( time(), 'hourly', 'dlm_trim_debug_log' );
		}

		$this->log_trimmer = new DLM\Classes\Log_Trimmer;
		add_action( 'dlm_trim_debug_log', [ $this->log_trimmer, 'maybe_trim_log' ] );

		// Register ajax calls
		$this->debug_log = new DLM\Classes\Debug_Log;
		add_action( DLM\Classes\Debug_Log::STRAY_LOG_HOOK, [ $this->debug_log, 'merge_stray_log' ] );
		$this->wp_config = new DLM\Classes\WP_Config_Transformer;

		// Protect the log directory and migrate the log file once per plugin version.
		add_action( 'init', [ $this->debug_log, 'maybe_upgrade' ] );

		add_action( 'wp_ajax_toggle_debugging', [ $this->debug_log, 'toggle_debugging' ] );
		add_action( 'wp_ajax_toggle_autorefresh', [ $this->debug_log, 'toggle_autorefresh' ] );
		add_action( 'wp_ajax_get_latest_entries', [ $this->debug_log, 'get_latest_entries' ] );
		add_action( 'wp_ajax_clear_log', [ $this->debug_log, 'clear_log' ] );
		add_action( 'wp_ajax_disable_wp_file_editor', [ $this->debug_log, 'disable_wp_file_editor' ] );
		add_action( 'wp_ajax_toggle_js_error_logging', [ $this->debug_log, 'toggle_js_error_logging' ] );
		add_action( 'wp_ajax_toggle_script_debug_modification_status', [ $this->debug_log, 'toggle_script_debug_modification_status' ] );
		add_action( 'wp_ajax_toggle_process_non_utc_timezones_status', [ $this->debug_log, 'toggle_process_non_utc_timezones_status' ] );
		add_action( 'wp_ajax_save_error_type_filter', [ $this->debug_log, 'save_error_type_filter' ] );
		add_action( 'wp_ajax_log_js_errors', [ $this->debug_log, 'log_js_errors' ] );
		add_action( 'wp_ajax_nopriv_log_js_errors', [ $this->debug_log, 'log_js_errors' ] );
		
	}

	/**
	 * Capability required to manage Debug Log Manager.
	 *
	 * On Multisite, wp-config.php and the log are shared by the whole network,
	 * so only Super Admins may manage them.
	 *
	 * @since 2.6.0
	 * @return string
	 */
	public static function get_required_capability() {

		return is_multisite() ? 'manage_network_options' : 'manage_options';

	}

	/**
	 * Whether Debug Log Manager can be managed from the current site. On
	 * Multisite this is the main site only.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function is_allowed_site() {

		return ( ! is_multisite() || is_main_site() );

	}

	/**
	 * Whether the current user can manage Debug Log Manager on this site.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function current_user_can_manage() {

		return ( self::is_allowed_site() && current_user_can( self::get_required_capability() ) );

	}

	/**
	 * URL of the plugin's main page (on the main site on Multisite).
	 *
	 * @since 2.6.0
	 * @return string
	 */
	public static function get_page_url() {

		if ( is_multisite() ) {
			return get_admin_url( get_main_site_id(), 'tools.php?page=' . DLM__SLUG );
		}

		return admin_url( 'tools.php?page=' . DLM__SLUG );

	}

	/**
	 * Check if current screen is this plugin's main page
	 *
	 * @since 1.0.0
	 */
	public function is_dlm() {

		global $pagenow;

		// Match the exact screen. A substring match on REQUEST_URI could be
		// triggered from any admin page, e.g. profile.php?tools.php?page=...
		return ( is_admin()
			&& isset( $pagenow )
			&& 'tools.php' === $pagenow
			&& isset( $_GET['page'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
			&& DLM__SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);

	}

	/**
	 * Register admin menu
	 *
	 * @since 1.0.0
	 */
	public function register_admin_menu() {

		if ( ! self::is_allowed_site() ) {
			return;
		}

		add_submenu_page(
			'tools.php',
			__( 'Debug Log Manager', 'debug-log-manager' ),
			__( 'Debug Log Manager', 'debug-log-manager' ),
			self::get_required_capability(),
			'debug-log-manager',
			[ $this, 'create_main_page' ]
		);

	}

	/**
	 * Register action links
	 *
	 * @since 1.0.0
	 */
	public function action_links( $links ) {

		if ( ! current_user_can( self::get_required_capability() ) ) {
			return $links;
		}

		$settings_link = '<a href="' . esc_url( self::get_page_url() ) . '">' . esc_html__( 'View Debug Log', 'debug-log-manager' ) . '</a>';

		array_unshift($links, $settings_link); 

		return $links; 

	}

	/**
	 * Change admin footer text
	 *
	 * @since 1.0.0
	 */
	public function footer_text() {
		?>
			<a href="https://bowo.io/dotorg-dlm" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Debug Log Manager', 'debug-log-manager' ); ?></a> is on <a href="https://bowo.io/github-dlm" target="_blank" rel="noopener noreferrer">github</a>
		<?php
	}
	
	/**
	 * Replace WP version number text in footer
	 * 
	 * @since 2.1.4
	 */
	public function footer_version_text() {
        return 'Also by Bowo &#8594; <a href="https://bowo.io/wpn-dlm" target="_blank" rel="noopener noreferrer">WordPress Newsboard</a>: The latest from 100+ sources';		
	}

	/**
	 * Add debug icon in the admin bar
	 *
	 * @since 1.6.0
	 */
	public function admin_bar_icon( WP_Admin_Bar $wp_admin_bar ) {

		// On Multisite subsites, Super Admins get a link to the main site.
		if ( current_user_can( self::get_required_capability() ) ) {

			// https://developer.wordpress.org/reference/classes/wp_admin_bar/add_menu/
			// https://developer.wordpress.org/reference/classes/wp_admin_bar/add_node/ for more examples
			$wp_admin_bar->add_menu( array(
				'id'		=> DLM__SLUG,
				'parent'	=> 'top-secondary',
				'group'		=> null,
				'title'		=> '<span class="dashicons dashicons-warning"></span>',
				'href'		=> self::get_page_url(),
				'meta'		=> array(
					'class'		=> 'dlm-admin-bar-icon',
					'title'		=> esc_attr__( 'Error logging is enabled. Click to access the Debug Log Manager.', 'debug-log-manager' )
				),
			) );

		}

	}

	/**
	 * Create the main admin page of the plugin
	 *
	 * @since 1.0.0
	 */
	public function create_main_page() {

		if ( ! self::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'debug-log-manager' ), 403 );
		}

		$log_file_path = DLM\Classes\Debug_Log::get_log_file_path();

		if ( false !== $log_file_path ) {
			$log_file_shortpath = DLM\Classes\Debug_Log::get_display_path( $log_file_path );
			$file_size          = size_format( is_file( $log_file_path ) ? (int) filesize( $log_file_path ) : 0 );
		} else {
			$log_file_shortpath = __( 'not created yet', 'debug-log-manager' );
			$file_size          = size_format( 0 );
		}

		?>

		<div class="wrap dlm-main-page">
			<div id="dlm-header" class="dlm-header">
				<div class="dlm-header-left">
					<h1 class="dlm-heading"><?php esc_html_e( 'Debug Log Manager', 'debug-log-manager' ); ?> <small><?php esc_html_e( 'by', 'debug-log-manager' ); ?> <a href="https://bowo.io/bowoio-dlm" target="_blank" rel="noopener noreferrer">Bowo</a></small></h1>
				</div>
				<div class="dlm-header-right">
					<a href="https://bowo.io/review-dlm" target="_blank" rel="noopener noreferrer" class="dlm-header-action"><span>★</span> <?php esc_html_e( 'Review', 'debug-log-manager' ); ?></a>
					<a href="https://bowo.io/feedback-dlm" target="_blank" rel="noopener noreferrer" class="dlm-header-action">✚ <?php esc_html_e( 'Feedback', 'debug-log-manager' ); ?></a>
					<a href="https://bowo.io/sponsor-dlm" target="_blank" rel="noopener noreferrer" class="button button-primary plugin-sponsor">&#10084; <?php esc_html_e( 'Sponsor', 'debug-log-manager' ); ?></a>
				</div>
			</div>
			<div class="dlm-body">
				<div class="dlm-log-management">
					<div class="dlm-logging-status">
						<div class="dlm-log-status-toggle">
							<input type="checkbox" id="debug-log-checkbox" class="inset-3 debug-log-checkbox"><label for="debug-log-checkbox" class="green debug-log-switcher"></label>
						</div>
						<?php echo wp_kses_post( $this->debug_log->get_status() ); ?>
					</div>
					<div class="dlm-autorefresh-status">
						<div class="dlm-log-autorefresh-toggle">
							<input type="checkbox" id="debug-autorefresh-checkbox" class="inset-3 debug-autorefresh-checkbox"><label for="debug-autorefresh-checkbox" class="green debug-autorefresh-switcher"></label>
						</div>
						<?php echo wp_kses_post( $this->debug_log->get_autorefresh_status() ); ?>
					</div>
				</div>
				<?php
					// Ref: https://docs.wpvip.com/vip-code-analysis-bot/customize-phpcs/
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already late-escaped before output here
					$this->debug_log->get_entries_datatable();
				?>
			</div>
			<div class="dlm-footer">
				<div id="dlm-log-file-location-section" class="dlm-footer-section">
					<div class="dlm-log-file-location"><strong><?php esc_html_e( 'Log file', 'debug-log-manager' ); ?></strong>: <?php echo esc_html( $log_file_shortpath ); ?> (<span id="dlm-log-file-size"><?php echo esc_html( $file_size ); ?></span>)</div>
					<button id="dlm-log-clear" class="button button-small button-secondary dlm-footer-button dlm-log-clear"><?php esc_html_e( 'Clear Log', 'debug-log-manager' ); ?></button>
				</div>
				<div id="dlm-disable-wp-file-editor-section" class="dlm-footer-section dlm-top-border" style="display:none;">
					<div><?php esc_html_e( 'Once error logging is enabled, the core\'s plugin/theme editor stays enabled even if error logging has been disabled later on. This allows for viewing the files where errors occurred even when logging has been disabled. You can optionally disable the editor here once you\'re done debugging.', 'debug-log-manager' ); ?></div>
					<button id="dlm-disable-wp-file-editor" class="button button-small button-secondary dlm-footer-button dlm-disable-wp-file-editor"><?php esc_html_e( 'Disable Editor', 'debug-log-manager' ); ?></button>
				</div>
				<div id="dlm-extra-settings" class="dlm-footer-section dlm-top-border">
					<div class="dlm-extra-setting">
						<div class="dlm-js-error-logging-status-toggle">
							<input type="checkbox" id="js-error-logging-checkbox" class="inset-3 js-error-logging-checkbox"><label for="js-error-logging-checkbox" class="green js-error-logging-switcher"></label>
						</div>
						<div class="dlm-extra-setting-label">
							<?php echo esc_html__( 'Do not log javascript errors', 'debug-log-manager' ); ?>
						</div>						
					</div>
					<div class="dlm-extra-setting">
						<div class="dlm-script-debug-mod-status-toggle">
							<input type="checkbox" id="script-debug-mod-checkbox" class="inset-3 script-debug-mod-checkbox"><label for="script-debug-mod-checkbox" class="green script-debug-mod-switcher"></label>
						</div>
						<div class="dlm-extra-setting-label">
							<?php echo esc_html__( 'Do not modify SCRIPT_DEBUG value in wp-config.php', 'debug-log-manager' ); ?>
						</div>						
					</div>
				</div>
				<?php
					echo wp_kses_post( $this->wp_config->wpconfig_file( 'status' ) );
				?>
			</div>
		</div>

		<?php

	}

	/**
	 * To stop other plugins' admin notices overlaying in the Debug Log Manager UI, remove them.
	 *
	 * @hooked admin_notices
	 *
	 * @since 1.8.7
	 */
	public function suppress_admin_notices() {

		global $plugin_page;

		if ( DLM__SLUG === $plugin_page ) {
			remove_all_actions( 'admin_notices' );
		}

	}

	/**
	 * Suppress all generic notices on the plugin settings page
	 *
	 * @since 1.8.8
	 */
	public function suppress_generic_notices() {

		global $plugin_page;

		// Suppress all notices

		if ( DLM__SLUG === $plugin_page ) {

			remove_all_actions( 'all_admin_notices' );

		}

	}

	/**
	 * Add dashboard widget with latest errors
	 *
	 * @since 1.8.0
	 */
	public function add_dashboard_widget() {

		if ( self::current_user_can_manage() ) {
			wp_add_dashboard_widget(
				'debug_log_manager_widget', // widget ID
				__( 'Debug Log | Latest Errors', 'debug-log-manager' ), // widget title
				array( $this, 'get_dashboard_widget_entries' ) // callback #1 to display entries
				// array( $this, 'dashboard_widget_settings' ) // callback #2 for configuration
			);			
		}

	}

	/**
	 * Load latest errors for dashboard widget
	 *
	 * @since 1.8.0
	 */
	public function get_dashboard_widget_entries() {

		$this->debug_log->get_dashboard_widget_entries();

	}

	/**
	 * Enqueue admin scripts
	 *
	 * @since 1.0.0
	 */
	public function admin_scripts( $hook_suffix = '' ) {

		if ( 'tools_page_' . DLM__SLUG !== $hook_suffix || ! self::current_user_can_manage() ) {
			return;
		}

		wp_enqueue_style( 'dlm-admin', DLM__URL . 'assets/css/admin.css', array(), DLM__VERSION );
		wp_enqueue_style( 'dlm-datatables', DLM__URL . 'assets/css/datatables.min.css', array(), DLM__VERSION );
		wp_enqueue_style( 'dlm-toast', DLM__URL . 'assets/css/jquery.toast.min.css', array(), DLM__VERSION );
		wp_enqueue_script( 'dlm-jsticky', DLM__URL . 'assets/js/jquery.jsticky.mod.min.js', array( 'jquery' ), DLM__VERSION, false );
		wp_enqueue_script( 'dlm-datatables', DLM__URL . 'assets/js/datatables.min.js', array( 'jquery' ), DLM__VERSION, false );
		wp_enqueue_script( 'dlm-toast', DLM__URL . 'assets/js/jquery.toast.min.js', array( 'jquery' ), DLM__VERSION, false );
		wp_enqueue_script( 'dlm-app', DLM__URL . 'assets/js/admin.js', array( 'jquery', 'dlm-jsticky', 'dlm-datatables', 'dlm-toast' ), DLM__VERSION, false );

		// Pass on data from PHP to JS

		$log_info = DLM\Classes\Debug_Log::get_logging_info();
		$log_status = $log_info['status']; // WP_DEBUG log status: enabled / disabled

		$autorefresh_status = get_option( 'debug_log_manager_autorefresh', 'disabled' );
		$js_error_logging_status = get_option( 'debug_log_manager_js_error_logging', 'enabled' );
		$modify_script_debug_status = get_option( 'debug_log_manager_modify_script_debug', 'enabled' );
		
		$title_of_column_to_filter = __( 'Type', 'debug-log-manager' );

		wp_localize_script( 
			'dlm-app', 
			'dlmVars', 
			array(
				'logStatus'						=> $log_status,
				'autorefreshStatus'				=> $autorefresh_status,
				'jsErrorLoggingStatus'			=> $js_error_logging_status,
				'modifyScriptDebugStatus'		=> $modify_script_debug_status,
				'titleOfColumnToFilter'			=> $title_of_column_to_filter,
				// One nonce per action.
				'nonces'			=> array(
					'toggleDebugging'				=> wp_create_nonce( 'dlm_toggle_debugging' ),
					'toggleAutorefresh'				=> wp_create_nonce( 'dlm_toggle_autorefresh' ),
					'getLatestEntries'				=> wp_create_nonce( 'dlm_get_latest_entries' ),
					'clearLog'						=> wp_create_nonce( 'dlm_clear_log' ),
					'disableWpFileEditor'			=> wp_create_nonce( 'dlm_disable_wp_file_editor' ),
					'toggleJsErrorLogging'			=> wp_create_nonce( 'dlm_toggle_js_error_logging' ),
					'toggleScriptDebugMod'			=> wp_create_nonce( 'dlm_toggle_script_debug_mod' ),
					'toggleProcessNonUtcTimezones'	=> wp_create_nonce( 'dlm_toggle_process_non_utc_timezones' ),
					'saveErrorTypeFilter'			=> wp_create_nonce( 'dlm_save_error_type_filter' ),
				),
				// Labels for the error type filter button.
				'typeFilter'		=> array(
					'allTypes'	=> __( 'All Types', 'debug-log-manager' ),
					'noTypes'	=> __( 'No Types', 'debug-log-manager' ),
					/* translators: 1: number of error types shown, 2: total number of error types */
					'someTypes'	=> __( '%1$s of %2$s Types', 'debug-log-manager' ),
				),
				'jsErrorLogging'	=> array(
					'status'	=> '',
					'url'		=> admin_url( 'admin-ajax.php' ),
					'nonce'		=> wp_create_nonce( DLM__SLUG ),
					'action'	=> 'log_js_errors',
					'maxReports'	=> DLM\Classes\Debug_Log::JS_LOG_MAX_REPORTS_PER_PAGE,
				),
				// jquery.toast renders text as HTML, so escape it here.
				'toastMessage'		=> array(
					'toggleDebugSuccess'	=> esc_html__( 'Error logging has been enabled and the latest entries have been loaded.', 'debug-log-manager' ),
					'copySuccess'			=> esc_html__( 'Entries have been copied from an existing debug.log file.', 'debug-log-manager' ),
					'logFileCleared'		=> esc_html__( 'Log file has been cleared.', 'debug-log-manager' ),
					'editoDisabled'			=> esc_html__( 'WordPress plugin/theme editor has been disabled. ', 'debug-log-manager' ),
					'paginationActive'		=> esc_html__( 'Pagination is active. Auto-refresh has been disabled.', 'debug-log-manager' ),
					'requestFailed'			=> esc_html__( 'The request failed. Please reload the page and try again.', 'debug-log-manager' ),
				),
				'dataTable'			=> array(
					'emptyTable'	=> __( 'No data available in table', 'debug-log-manager' ),
					'info'			=> __( 'Showing _START_ to _END_ of _TOTAL_ entries', 'debug-log-manager' ),
					'infoEmpty'		=> __( 'Showing 0 to 0 of 0 entries', 'debug-log-manager' ),
					'infoFiltered'	=> __( '(filtered from _MAX_ total entries)', 'debug-log-manager' ),
					'lengthMenu'	=> __( 'Show _MENU_ entries', 'debug-log-manager' ),
					'search'		=> __( 'Search:', 'debug-log-manager' ),
					'zeroRecords'	=> __( 'No matching records found', 'debug-log-manager' ),
					'paginate'		=> array(
					    'first'		=> __( 'First', 'debug-log-manager' ),
					    'last'		=> __( 'Last', 'debug-log-manager' ),
					    'next'		=> __( 'Next', 'debug-log-manager' ),
					    'previous'	=> __( 'Previous', 'debug-log-manager' ),
					),
				),
			) 
		);

	}

	/**
	 * Scripts for WP plugin editor page
	 *
	 * @since 2.0.0
	 */
	public function plugin_editor_scripts() {

		if ( ! current_user_can( 'edit_plugins' ) ) {
			return;
		}

		wp_enqueue_style( 'dlm-plugin-theme-editor', DLM__URL . 'assets/css/plugin-theme-editor.css', array(), DLM__VERSION );
		wp_enqueue_script( 'dlm-plugin-editor', DLM__URL . 'assets/js/plugin-editor.js', array( 'jquery', 'wp-theme-plugin-editor' ), DLM__VERSION, false );

	}

	/**
	 * Scripts for WP theme editor page
	 *
	 * @since 2.0.0
	 */
	public function theme_editor_scripts() {

		if ( ! current_user_can( 'edit_themes' ) ) {
			return;
		}

		wp_enqueue_style( 'dlm-plugin-theme-editor', DLM__URL . 'assets/css/plugin-theme-editor.css', array(), DLM__VERSION );
		wp_enqueue_script( 'dlm-theme-editor', DLM__URL . 'assets/js/theme-editor.js', array( 'jquery', 'wp-theme-plugin-editor' ), DLM__VERSION, false );

	}

	/**
	 * Admin bar icon's inline css
	 *
	 * @since 1.6.0
	 */
	public function admin_bar_icon_css() {

		// https://developer.wordpress.org/reference/functions/wp_add_inline_style/
		wp_add_inline_style( 'admin-bar', '

			#wpadminbar .dlm-admin-bar-icon .dashicons { 
				font-family: dashicons; 
				font-size: 20px; 
				width: 20px; 
				height: 20px; 
				line-height: 32px; 
			}

			#wpadminbar .quicklinks ul li.dlm-admin-bar-icon a { 
				background: green;
			}

			#wpadminbar:not(.mobile) .ab-top-menu>li:hover>.ab-item { 
				transition: .25s;
			}

			#wpadminbar:not(.mobile) .ab-top-menu>li.dlm-admin-bar-icon:hover>.ab-item,
			#wpadminbar:not(.mobile) .ab-top-menu>li.dlm-admin-bar-icon>.ab-item:focus { 
				background: #006600; 
				color: #fff; 
			}

		' );

	}

	/**
	 * Enqueue public scripts
	 *
	 * @since 1.4.0
	 */
	public function public_scripts() {

		// On Multisite, the main site's settings apply to the whole network.
		$js_error_logging_status = DLM\Classes\Debug_Log::get_dlm_option( 'debug_log_manager_js_error_logging', 'enabled' ); // enabled | disabled

		if ( DLM\Classes\Debug_Log::is_logging_enabled() && 'enabled' === $js_error_logging_status ) {
			wp_enqueue_script( 'dlm-public', DLM__URL . 'assets/js/public.js', array( 'jquery' ), DLM__VERSION, false );		

			wp_localize_script( 
				'dlm-public', 
				'dlmVars', 
				array(
					'logStatus'			=> 'enabled',
					'jsErrorLogging'	=> array(
						'status'	=> '',
						'url'		=> admin_url( 'admin-ajax.php' ),
						'nonce'		=> wp_create_nonce( DLM__SLUG ),
						'action'	=> 'log_js_errors',
						'maxReports'	=> DLM\Classes\Debug_Log::JS_LOG_MAX_REPORTS_PER_PAGE,
					),
				) 
			);			
		}
	}

}

Debug_Log_Manager::get_instance();