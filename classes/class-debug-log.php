<?php

namespace DLM\Classes;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class related to the debug log file and entries
 *
 * @since 1.0.0
 */
class Debug_Log {

	/**
	 * Log prefix for browser-submitted JavaScript errors.
	 *
	 * @since 2.5.1
	 */
	const JS_LOG_PREFIX = '[DLM JS] ';

	/**
	 * Log prefix used by versions before 2.5.1 for JavaScript errors.
	 *
	 * @since 2.6.0
	 */
	const LEGACY_JS_LOG_PREFIX = 'JavaScript Error: ';

	/**
	 * Max JS error log requests per client per rate-limit window.
	 *
	 * @since 2.5.1
	 */
	const JS_LOG_RATE_LIMIT = 30;

	/**
	 * Max JS error log requests per site per rate-limit window, across all clients.
	 *
	 * @since 2.6.0
	 */
	const JS_LOG_GLOBAL_RATE_LIMIT = 300;

	/**
	 * Max distinct clients tracked per rate-limit window.
	 *
	 * @since 2.6.0
	 */
	const JS_LOG_RATE_MAX_CLIENTS = 1000;

	/**
	 * JS error log rate-limit window in seconds.
	 *
	 * @since 2.5.1
	 */
	const JS_LOG_RATE_WINDOW = 60;

	/**
	 * Option that holds the JS error log rate-limit state.
	 *
	 * @since 2.6.0
	 */
	const JS_LOG_RATE_OPTION = 'dlm_js_log_rate';

	/**
	 * Max accepted request body size for JS error logging, in bytes.
	 *
	 * @since 2.6.0
	 */
	const JS_LOG_MAX_BODY_BYTES = 16384;

	/**
	 * Max reports the browser sends per page load.
	 *
	 * @since 2.6.0
	 */
	const JS_LOG_MAX_REPORTS_PER_PAGE = 10;

	/**
	 * Regex (without delimiters) for the timestamp PHP writes at the start of
	 * each error_log() line, e.g. [15-Dec-2026 10:00:00 UTC] or
	 * [15-Dec-2026 10:00:00 America/New_York]. Group 1 is the timestamp.
	 *
	 * @since 2.6.0
	 */
	const TIMESTAMP_REGEX = '\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]\r\n]+)\]';

	/**
	 * Name of the directory, inside the uploads directory, that holds the log file.
	 *
	 * @since 2.6.0
	 */
	const LOG_DIRECTORY_NAME = 'debug-log-manager';

	/**
	 * Option used as a lock while the upgrade routine runs.
	 *
	 * @since 2.6.0
	 */
	const UPGRADE_LOCK_OPTION = 'dlm_upgrade_lock';

	/**
	 * Option holding the pre-2.6.0 log path while late writes to it are caught.
	 *
	 * @since 2.6.0
	 */
	const STRAY_LOG_OPTION = 'dlm_stray_log_path';

	/**
	 * Cron hook that moves late writes from the old log path into the live log.
	 *
	 * @since 2.6.0
	 */
	const STRAY_LOG_HOOK = 'dlm_merge_stray_log';

	/**
	 * User meta holding the error type keys the user hides in the log viewer.
	 *
	 * @since 2.6.0
	 */
	const HIDDEN_TYPES_META = 'dlm_hidden_error_types';

	// The wp_config object
	private $wp_config;

	/**
	 * Cached log directory path for this request.
	 *
	 * @var string|false|null
	 */
	private static $log_directory = null;

	/**
	 * Per-request lookups used while parsing log entries.
	 *
	 * @var array
	 */
	private $parse_context = array();

	/**
	 * Class constructor
	 */
	public function __construct() {

		$this->wp_config = new WP_Config_Transformer; // already in the DLM\Classes namespace, so, no need to repeat

	}

	/* ----------------------------------------------------------------------
	 * Options and Multisite
	 * ------------------------------------------------------------------- */

	/**
	 * Get a DLM option. On Multisite, DLM settings live on the main site.
	 *
	 * @since 2.6.0
	 * @param string $name    Option name.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_dlm_option( $name, $default = false ) {

		if ( is_multisite() && ! is_main_site() ) {
			return get_blog_option( get_main_site_id(), $name, $default );
		}

		return get_option( $name, $default );

	}

	/**
	 * Get the error logging status option, with defaults.
	 *
	 * @since 2.6.0
	 * @return array With status and on keys.
	 */
	public static function get_logging_info() {

		$default_value = array(
			'status' => 'disabled',
			'on'     => gmdate( 'Y-m-d H:i:s' ),
		);

		$log_info = self::get_dlm_option( 'debug_log_manager', $default_value );

		if ( ! is_array( $log_info ) || ! isset( $log_info['status'] ) ) {
			return $default_value;
		}

		if ( ! isset( $log_info['on'] ) ) {
			$log_info['on'] = $default_value['on'];
		}

		return $log_info;

	}

	/**
	 * Whether error logging is enabled.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function is_logging_enabled() {

		$log_info = self::get_logging_info();

		return ( 'enabled' === $log_info['status'] );

	}

	/* ----------------------------------------------------------------------
	 * Error types
	 * ------------------------------------------------------------------- */

	/**
	 * Error types shown in the log viewer, as key => translated label. The
	 * labels are the ones classify_message() gives each entry.
	 *
	 * @since 2.6.0
	 * @return array
	 */
	public static function get_error_types() {

		return array(
			'fatal'      => __( 'PHP Fatal', 'debug-log-manager' ),
			'warning'    => __( 'PHP Warning', 'debug-log-manager' ),
			'notice'     => __( 'PHP Notice', 'debug-log-manager' ),
			'deprecated' => __( 'PHP Deprecated', 'debug-log-manager' ),
			'parse'      => __( 'PHP Parse', 'debug-log-manager' ),
			'exception'  => __( 'PHP Exception', 'debug-log-manager' ),
			'database'   => __( 'Database', 'debug-log-manager' ),
			'js'         => __( 'JavaScript', 'debug-log-manager' ),
			'other'      => __( 'Other', 'debug-log-manager' ),
		);

	}

	/**
	 * Keep only known error type keys.
	 *
	 * @since 2.6.0
	 * @param mixed $keys Type keys.
	 * @return array
	 */
	private static function sanitize_error_type_keys( $keys ) {

		if ( ! is_array( $keys ) ) {
			return array();
		}

		$keys = array_map( 'sanitize_key', array_filter( $keys, 'is_string' ) );

		return array_values( array_intersect( array_keys( self::get_error_types() ), $keys ) );

	}

	/**
	 * Error type keys the current user hides in the log viewer. Empty means
	 * every type is shown.
	 *
	 * @since 2.6.0
	 * @return array
	 */
	public static function get_hidden_error_types() {

		return self::sanitize_error_type_keys( get_user_meta( get_current_user_id(), self::HIDDEN_TYPES_META, true ) );

	}

	/**
	 * Save which error types the current user hides in the log viewer.
	 *
	 * @since 2.6.0
	 */
	public function save_error_type_filter() {

		$this->verify_admin_ajax_request( 'dlm_save_error_type_filter' );

		// Sanitized by sanitize_error_type_keys(): only known type keys are kept.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$hidden  = isset( $_POST['hidden'] ) ? self::sanitize_error_type_keys( wp_unslash( (array) $_POST['hidden'] ) ) : array();
		$user_id = get_current_user_id();

		if ( empty( $hidden ) ) {
			delete_user_meta( $user_id, self::HIDDEN_TYPES_META );
		} else {
			update_user_meta( $user_id, self::HIDDEN_TYPES_META, $hidden );
		}

		wp_send_json_success( array( 'hidden' => $hidden ) );

	}

	/* ----------------------------------------------------------------------
	 * Log file location and protection
	 * ------------------------------------------------------------------- */

	/**
	 * Get the directory that holds the log file. On Multisite this is always
	 * in the main site's uploads directory, because WP_DEBUG_LOG is network-wide.
	 *
	 * @since 2.6.0
	 * @return string|false Normalized path without a trailing slash.
	 */
	public static function get_log_directory() {

		if ( null !== self::$log_directory ) {
			return self::$log_directory;
		}

		$switched = false;

		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$switched = true;
		}

		$upload_dir = wp_upload_dir( null, false );

		if ( $switched ) {
			restore_current_blog();
		}

		if ( empty( $upload_dir['basedir'] ) ) {
			self::$log_directory = false;
		} else {
			self::$log_directory = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . self::LOG_DIRECTORY_NAME );
		}

		return self::$log_directory;

	}

	/**
	 * Create the log directory and the files that block direct web access to it.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function ensure_log_directory_protected() {

		$dir = self::get_log_directory();

		if ( false === $dir || ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Deny direct access to Debug Log Manager log files.\n"
				. "<IfModule mod_authz_core.c>\n"
				. "\tRequire all denied\n"
				. "</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n"
				. "\tOrder deny,allow\n"
				. "\tDeny from all\n"
				. "</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n"
				. "\t<system.webServer>\n"
				. "\t\t<security>\n"
				. "\t\t\t<requestFiltering>\n"
				. "\t\t\t\t<fileExtensions allowUnlisted=\"true\">\n"
				. "\t\t\t\t\t<add fileExtension=\".log\" allowed=\"false\" />\n"
				. "\t\t\t\t\t<add fileExtension=\".tmp\" allowed=\"false\" />\n"
				. "\t\t\t\t</fileExtensions>\n"
				. "\t\t\t</requestFiltering>\n"
				. "\t\t</security>\n"
				. "\t</system.webServer>\n"
				. "</configuration>\n",
		);

		$ok = true;

		foreach ( $files as $file_name => $content ) {
			$file_path = $dir . '/' . $file_name;

			if ( ! file_exists( $file_path ) && false === file_put_contents( $file_path, $content, LOCK_EX ) ) {
				$ok = false;
			}
		}

		return $ok;

	}

	/**
	 * Generate a random hex token.
	 *
	 * @since 2.6.0
	 * @return string 32 characters.
	 */
	public static function generate_random_token() {

		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Exception $e ) {
			return wp_generate_password( 32, false, false );
		}

	}

	/**
	 * Generate a new log file path with an unguessable name.
	 *
	 * @since 2.6.0
	 * @return string|false
	 */
	public static function generate_log_file_path() {

		$dir = self::get_log_directory();

		if ( false === $dir ) {
			return false;
		}

		$home_url = is_multisite() ? get_home_url( get_main_site_id() ) : home_url();
		$host     = wp_parse_url( $home_url, PHP_URL_HOST );
		$prefix   = is_string( $host ) ? preg_replace( '/[^a-zA-Z0-9]/', '', $host ) : '';

		if ( ! is_string( $prefix ) || '' === $prefix ) {
			$prefix = 'site';
		}

		return $dir . '/' . $prefix . '_' . self::generate_random_token() . '_debug.log';

	}

	/**
	 * Whether a log file name lacks the 32-character random token used since 2.6.0.
	 *
	 * @since 2.6.0
	 * @param string $path Log file path.
	 * @return bool
	 */
	public static function is_legacy_log_file_name( $path ) {

		return ! preg_match( '/_[A-Za-z0-9]{32}_debug\.log$/', basename( (string) $path ) );

	}

	/**
	 * Whether a path is a .log file directly inside the log directory.
	 *
	 * The file itself does not have to exist yet. Its directory must.
	 *
	 * @since 2.6.0
	 * @param mixed $path Path to check.
	 * @return bool
	 */
	public static function is_valid_log_file_path( $path ) {

		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
			return false;
		}

		$normalized = wp_normalize_path( $path );

		if ( preg_match( '#(^|/)\.\.(/|$)#', $normalized ) ) {
			return false;
		}

		if ( '.log' !== strtolower( substr( $normalized, -4 ) ) ) {
			return false;
		}

		if ( is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
			return false;
		}

		$dir = self::get_log_directory();

		if ( false === $dir ) {
			return false;
		}

		$real_dir    = realpath( $dir );
		$real_parent = realpath( dirname( $path ) );

		if ( false === $real_dir || false === $real_parent ) {
			return false;
		}

		return ( wp_normalize_path( $real_parent ) === wp_normalize_path( $real_dir ) );

	}

	/**
	 * Get the stored log file path if it is valid.
	 *
	 * @since 2.6.0
	 * @return string|false
	 */
	public static function get_log_file_path() {

		$path = self::get_dlm_option( 'debug_log_manager_file_path' );

		return self::is_valid_log_file_path( $path ) ? $path : false;

	}

	/**
	 * Create an empty log file if it does not exist yet.
	 *
	 * @since 2.6.0
	 * @param string $path Log file path.
	 * @return bool True if the path is a regular file afterwards.
	 */
	public static function create_log_file( $path ) {

		if ( ! self::is_valid_log_file_path( $path ) ) {
			return false;
		}

		if ( ! file_exists( $path ) ) {
			if ( false === file_put_contents( $path, '', LOCK_EX ) ) {
				return false;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- permissions are best effort.
			@chmod( $path, 0640 );
		}

		return ( is_file( $path ) && ! is_link( $path ) );

	}

	/**
	 * Get a path for display, relative to the WordPress root when possible.
	 *
	 * @since 2.6.0
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function get_display_path( $path ) {

		$path    = wp_normalize_path( (string) $path );
		$abspath = wp_normalize_path( ABSPATH );

		if ( 0 === strpos( $path, $abspath ) ) {
			return '/' . substr( $path, strlen( $abspath ) );
		}

		return $path;

	}

	/**
	 * Make sure a valid log file exists and the option points to it.
	 *
	 * Runs in the main site context. When the stored path is missing or not
	 * valid (e.g. the site was moved), a new file is created. If logging is
	 * enabled, WP_DEBUG_LOG is pointed at the new file.
	 *
	 * @since 2.6.0
	 * @return string|false The valid log file path.
	 */
	public function ensure_valid_log_file_path() {

		self::ensure_log_directory_protected();

		$current = get_option( 'debug_log_manager_file_path' );

		if ( self::is_valid_log_file_path( $current ) ) {
			return self::create_log_file( $current ) ? $current : false;
		}

		$new_path = self::generate_log_file_path();

		if ( false === $new_path || ! self::create_log_file( $new_path ) ) {
			return false;
		}

		if ( self::is_logging_enabled() ) {
			try {
				$this->set_wp_debug_log_constant( $new_path );
			} catch ( \Exception $e ) {
				wp_delete_file( $new_path );
				return false;
			}
		}

		update_option( 'debug_log_manager_file_path', $new_path, false );

		return $new_path;

	}

	/**
	 * Rename a log file that uses the weak pre-2.6.0 naming to a random name.
	 *
	 * @since 2.6.0
	 * @param string $old_path Current log file path.
	 * @return string|false The new path, or false if the file was left in place.
	 */
	public function migrate_log_file_name( $old_path ) {

		if ( ! self::is_valid_log_file_path( $old_path ) || ! is_file( $old_path ) ) {
			return false;
		}

		$new_path = self::generate_log_file_path();

		if ( false === $new_path || ! self::is_valid_log_file_path( $new_path ) ) {
			return false;
		}

		if ( ! rename( $old_path, $new_path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- permissions are best effort.
		@chmod( $new_path, 0640 );

		// Follow the file whenever WP_DEBUG_LOG points at it, even if DLM reports
		// logging as disabled: 2.5.4 left the constants in place on deactivation.
		if ( self::is_logging_enabled() || wp_normalize_path( $old_path ) === $this->get_configured_log_path() ) {
			try {
				$this->set_wp_debug_log_constant( $new_path );
			} catch ( \Exception $e ) {
				// Put the file back so the old WP_DEBUG_LOG value keeps working.
				rename( $new_path, $old_path );
				return false;
			}
		}

		update_option( 'debug_log_manager_file_path', $new_path, false );

		// Requests that started before wp-config.php changed still write to the
		// old path for a moment. PHP would recreate the file there with default
		// permissions, readable over HTTP at the old, guessable URL. Keep a file
		// the web server cannot read at that path to catch those lines, and move
		// them into the new log a few minutes later.
		$this->register_stray_log( $old_path, true );

		return $new_path;

	}

	/**
	 * Protect a log file that PHP may still write to and queue it to be merged
	 * into the live log.
	 *
	 * @since 2.6.0
	 * @param string $path   Log file inside the log directory.
	 * @param bool   $create Create the file if it does not exist, so PHP does
	 *                       not recreate it with default permissions.
	 */
	private function register_stray_log( $path, $create = false ) {

		clearstatcache();

		if ( is_link( $path ) || ! self::is_valid_log_file_path( $path ) ) {
			return;
		}

		if ( ! is_file( $path ) ) {
			if ( ! $create ) {
				return;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
			touch( $path );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- permissions are best effort.
		@chmod( $path, 0640 );

		$paths = self::get_stray_log_paths();

		if ( ! in_array( $path, $paths, true ) ) {
			$paths[] = $path;
		}

		update_option( self::STRAY_LOG_OPTION, $paths, false );

		if ( ! wp_next_scheduled( self::STRAY_LOG_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::STRAY_LOG_HOOK );
		}

	}

	/**
	 * Log files queued for merging. Accepts the single path stored by
	 * earlier 2.6.0 builds.
	 *
	 * @since 2.6.0
	 * @return string[]
	 */
	private static function get_stray_log_paths() {

		$value = get_option( self::STRAY_LOG_OPTION, array() );

		if ( is_string( $value ) && '' !== $value ) {
			$value = array( $value );
		}

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();

	}

	/**
	 * Move lines written to old log paths (the pre-2.6.0 name, or a file an
	 * older version left WP_DEBUG_LOG pointing at) into the live log, then
	 * delete the old files.
	 *
	 * @hooked dlm_merge_stray_log
	 * @since 2.6.0
	 * @param bool $force Merge even if an old file was written to just now.
	 */
	public function merge_stray_log( $force = false ) {

		$paths = self::get_stray_log_paths();

		if ( empty( $paths ) ) {
			delete_option( self::STRAY_LOG_OPTION );
			return;
		}

		clearstatcache();

		$live_path = self::get_log_file_path();
		$pending   = array();

		foreach ( $paths as $old_path ) {

			if ( ! self::is_valid_log_file_path( $old_path ) || is_link( $old_path ) || ! is_file( $old_path ) || $old_path === $live_path ) {
				continue;
			}

			// Still being written to: wp-config.php may not be read again yet
			// (e.g. a stale opcode cache). Check again later.
			if ( ! $force && ( time() - filemtime( $old_path ) ) < MINUTE_IN_SECONDS ) {
				$pending[] = $old_path;
				continue;
			}

			if ( $live_path && filesize( $old_path ) > 0 ) {
				// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed append.
				$source = fopen( $old_path, 'rb' );
				$target = fopen( $live_path, 'ab' );

				if ( $source && $target && flock( $target, LOCK_EX ) ) {
					stream_copy_to_stream( $source, $target );
					flock( $target, LOCK_UN );
				}

				if ( $source ) {
					fclose( $source );
				}

				if ( $target ) {
					fclose( $target );
				}
				// phpcs:enable
			}

			wp_delete_file( $old_path );

		}

		if ( empty( $pending ) ) {
			delete_option( self::STRAY_LOG_OPTION );
			return;
		}

		update_option( self::STRAY_LOG_OPTION, $pending, false );
		wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::STRAY_LOG_HOOK );

	}

	/* ----------------------------------------------------------------------
	 * Upgrade routine
	 * ------------------------------------------------------------------- */

	/**
	 * Run the upgrade routine once per plugin version.
	 *
	 * @hooked init
	 * @since 2.6.0
	 */
	public function maybe_upgrade() {

		if ( ! \Debug_Log_Manager::is_allowed_site() ) {
			return;
		}

		if ( DLM__VERSION === get_option( 'dlm_version' ) ) {
			return;
		}

		if ( ! self::acquire_lock( self::UPGRADE_LOCK_OPTION ) ) {
			return;
		}

		$this->run_upgrade();

		update_option( 'dlm_version', DLM__VERSION, false );

		self::release_lock( self::UPGRADE_LOCK_OPTION );

	}

	/**
	 * Protect the log directory, make sure the log path is valid and replace
	 * weak legacy file names. Safe to run more than once.
	 *
	 * @since 2.6.0
	 */
	public function run_upgrade() {

		$path = $this->ensure_valid_log_file_path();

		if ( false !== $path && self::is_legacy_log_file_name( $path ) ) {
			$this->migrate_log_file_name( $path );
		}

		$this->adopt_orphaned_log_path();
		$this->reconcile_logging_status();

	}

	/**
	 * Point WP_DEBUG_LOG back at the live log when it names another log file in
	 * the log directory. Up to 2.5.4, deactivation kept WP_DEBUG_LOG but deleted
	 * the stored path, and reactivation created a new log file, so PHP could be
	 * left writing to a file DLM no longer tracks or protects.
	 *
	 * Only a file with a pre-2.6 name is adopted. Since 2.6.0, deactivation
	 * removes the constants and keeps the stored path, so a current-format name
	 * in wp-config.php that the options do not match means the options are not
	 * this site's real ones (a database-only restore, or Plugin Check's runtime
	 * tables): rewriting the shared wp-config.php then would move the real log.
	 *
	 * @since 2.6.0
	 */
	private function adopt_orphaned_log_path() {

		$configured = $this->get_configured_log_path();
		$live_path  = self::get_log_file_path();

		if ( false === $configured || false === $live_path || wp_normalize_path( $live_path ) === $configured || ! self::is_valid_log_file_path( $configured ) || ! self::is_legacy_log_file_name( $configured ) ) {
			return;
		}

		try {
			$this->set_wp_debug_log_constant( $live_path );
		} catch ( \Exception $e ) {
			return;
		}

		$this->register_stray_log( $configured );

	}

	/**
	 * Report logging as enabled when wp-config.php shows it is. Up to 2.5.4,
	 * deactivation left the debug constants in place and reactivation then
	 * reported logging as disabled while PHP kept writing to the DLM log. With
	 * the real status shown, the switch can turn logging off cleanly.
	 *
	 * @since 2.6.0
	 */
	private function reconcile_logging_status() {

		if ( self::is_logging_enabled() ) {
			return;
		}

		$live_path = get_option( 'debug_log_manager_file_path' );

		if ( ! is_string( $live_path ) || '' === $live_path || wp_normalize_path( $live_path ) !== $this->get_configured_log_path() ) {
			return;
		}

		try {
			$wp_debug = strtolower( trim( (string) $this->wp_config->get_value( 'constant', 'WP_DEBUG' ) ) );
		} catch ( \Exception $e ) {
			return;
		}

		if ( ! in_array( $wp_debug, array( 'true', '1' ), true ) ) {
			return;
		}

		update_option(
			'debug_log_manager',
			array(
				'status' => 'enabled',
				'on'     => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);

	}

	/**
	 * The path WP_DEBUG_LOG is set to in wp-config.php.
	 *
	 * @since 2.6.0
	 * @return string|false Normalized path, or false if it is not a quoted path.
	 */
	private function get_configured_log_path() {

		try {
			if ( ! $this->wp_config->exists( 'constant', 'WP_DEBUG_LOG' ) ) {
				return false;
			}

			$raw_value = trim( (string) $this->wp_config->get_value( 'constant', 'WP_DEBUG_LOG' ) );
		} catch ( \Exception $e ) {
			return false;
		}

		if ( '' === $raw_value || ! in_array( $raw_value[0], array( "'", '"' ), true ) ) {
			return false;
		}

		$value = trim( $raw_value, "'\"" );

		return ( '' === $value ) ? false : wp_normalize_path( $value );

	}

	/**
	 * Take a lock stored as an option row. INSERT IGNORE makes this atomic,
	 * unlike add_option(), which overwrites an existing row.
	 *
	 * @since 2.6.0
	 * @param string $name Option name used as the lock.
	 * @param int    $ttl  Seconds after which a lock is treated as stale.
	 * @return bool
	 */
	private static function acquire_lock( $name, $ttl = 300 ) {

		global $wpdb;

		$now = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic insert is the point here.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) $now ) );

		if ( 1 === $inserted ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read the lock row directly, not from the options cache.
		$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		if ( $since > 0 && ( $now - $since ) < $ttl ) {
			return false;
		}

		self::release_lock( $name );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) $now ) );

		return ( 1 === $inserted );

	}

	/**
	 * Release a lock taken by acquire_lock().
	 *
	 * @since 2.6.0
	 * @param string $name Option name used as the lock.
	 */
	private static function release_lock( $name ) {

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );

	}

	/* ----------------------------------------------------------------------
	 * wp-config.php constants
	 * ------------------------------------------------------------------- */

	/**
	 * Point WP_DEBUG_LOG at a log file.
	 *
	 * @since 2.6.0
	 * @throws \Exception If wp-config.php cannot be updated.
	 * @param string $path Log file path.
	 */
	private function set_wp_debug_log_constant( $path ) {

		$this->wp_config->update( 'constant', 'WP_DEBUG_LOG', $path, array( 'add' => true, 'raw' => false, 'normalize' => false ) );

	}

	/**
	 * Add the debug constants DLM manages to wp-config.php.
	 *
	 * @since 2.6.0
	 * @throws \Exception If wp-config.php cannot be updated.
	 * @param string $log_file_path              Log file path.
	 * @param string $modify_script_debug_status enabled | disabled.
	 */
	private function add_debug_constants( $log_file_path, $modify_script_debug_status ) {

		$raw_options = array(
			'add'       => true, // Add the config if missing.
			'raw'       => true, // Display value in raw format without quotes.
			'normalize' => false, // Normalize config output using WP Coding Standards.
		);

		$this->wp_config->update( 'constant', 'WP_DEBUG', 'true', $raw_options );

		if ( 'enabled' === $modify_script_debug_status ) {
			$this->wp_config->update( 'constant', 'SCRIPT_DEBUG', 'true', $raw_options );
		}

		$this->set_wp_debug_log_constant( $log_file_path );
		$this->wp_config->update( 'constant', 'WP_DEBUG_DISPLAY', 'false', $raw_options );
		$this->wp_config->update( 'constant', 'DISALLOW_FILE_EDIT', 'false', $raw_options );

	}

	/**
	 * Remove the debug constants DLM manages from wp-config.php.
	 *
	 * @since 2.6.0
	 * @throws \Exception If wp-config.php cannot be updated.
	 * @param string $modify_script_debug_status enabled | disabled.
	 * @param bool   $keep_file_edit_lock        Keep DISALLOW_FILE_EDIT when it is set to true.
	 */
	public function remove_debug_constants( $modify_script_debug_status, $keep_file_edit_lock = false ) {

		$this->wp_config->remove( 'constant', 'WP_DEBUG' );

		if ( 'enabled' === $modify_script_debug_status ) {
			$this->wp_config->remove( 'constant', 'SCRIPT_DEBUG' );
		}

		$this->wp_config->remove( 'constant', 'WP_DEBUG_LOG' );
		$this->wp_config->remove( 'constant', 'WP_DEBUG_DISPLAY' );

		if ( $keep_file_edit_lock ) {
			// Only remove the value DLM sets when logging is enabled (false). A
			// true value means the editor was disabled on purpose: keep it.
			$value = $this->wp_config->get_value( 'constant', 'DISALLOW_FILE_EDIT' );

			if ( null !== $value && 'false' === strtolower( trim( $value ) ) ) {
				$this->wp_config->remove( 'constant', 'DISALLOW_FILE_EDIT' );
			}
		} else {
			$this->wp_config->remove( 'constant', 'DISALLOW_FILE_EDIT' );
		}

	}

	/**
	 * Copy entries from a debug.log that WP_DEBUG_LOG already points to into
	 * the DLM log file.
	 *
	 * @since 2.6.0
	 * @throws \Exception If wp-config.php cannot be read.
	 * @param string $dlm_log_file_path DLM log file path.
	 * @return bool Whether entries were copied.
	 */
	private function import_existing_debug_log( $dlm_log_file_path ) {

		if ( ! $this->wp_config->exists( 'constant', 'WP_DEBUG_LOG' ) ) {
			return false;
		}

		$raw_value = trim( (string) $this->wp_config->get_value( 'constant', 'WP_DEBUG_LOG' ) );
		$is_quoted = ( '' !== $raw_value && in_array( $raw_value[0], array( "'", '"' ), true ) );
		$value     = trim( $raw_value, "'\"" );
		$lowered   = strtolower( $value );

		if ( ! $is_quoted && in_array( $lowered, array( 'true', '1' ), true ) ) {
			// Default location.
			$source = WP_CONTENT_DIR . '/debug.log';
		} elseif ( $is_quoted && '' !== $value && ! in_array( $lowered, array( 'false', '0' ), true ) ) {
			// Custom path.
			$source = $value;
		} else {
			// false, or an expression we do not evaluate.
			return false;
		}

		return $this->copy_log_into( $source, $dlm_log_file_path );

	}

	/**
	 * Append the newest part of a log file to the DLM log, then delete the
	 * source if it is inside the WordPress install.
	 *
	 * @since 2.6.0
	 * @param string $source      Source log file.
	 * @param string $destination DLM log file.
	 * @return bool Whether entries were copied.
	 */
	private function copy_log_into( $source, $destination ) {

		if ( ! is_string( $source ) || '' === $source || is_link( $source ) || ! is_file( $source ) || ! is_readable( $source ) ) {
			return false;
		}

		if ( '.log' !== strtolower( substr( $source, -4 ) ) ) {
			return false;
		}

		$real_source      = realpath( $source );
		$real_destination = realpath( $destination );

		if ( false === $real_source || $real_source === $real_destination ) {
			return false;
		}

		// Stream the newest bytes, up to the size cap, so a huge file is never
		// loaded into memory.
		$log_trimmer = new Log_Trimmer();
		$max_bytes   = $log_trimmer->get_max_log_size_bytes();
		$size        = (int) filesize( $source );
		$offset      = max( 0, $size - $max_bytes );

		$in = fopen( $source, 'rb' );

		if ( false === $in ) {
			return false;
		}

		$out = fopen( $destination, 'ab' );

		if ( false === $out ) {
			fclose( $in );
			return false;
		}

		$copied = false;

		if ( flock( $out, LOCK_EX ) ) {
			if ( $offset > 0 && 0 === fseek( $in, $offset ) ) {
				fgets( $in ); // Skip the partial first line.
			}

			$copied = ( false !== stream_copy_to_stream( $in, $out ) );
			fflush( $out );
			flock( $out, LOCK_UN );
		}

		fclose( $in );
		fclose( $out );

		if ( ! $copied ) {
			return false;
		}

		// Only delete logs inside the WordPress install. A log kept outside the
		// web root was put there on purpose.
		$real_source     = wp_normalize_path( $real_source );
		$allowed_parents = array_filter( array( realpath( WP_CONTENT_DIR ), realpath( ABSPATH ) ) );

		foreach ( $allowed_parents as $parent ) {
			if ( 0 === strpos( $real_source, trailingslashit( wp_normalize_path( $parent ) ) ) ) {
				wp_delete_file( $source );
				break;
			}
		}

		return true;

	}

	/* ----------------------------------------------------------------------
	 * Status output
	 * ------------------------------------------------------------------- */

	/**
	 * Localize a log or option timestamp for display.
	 *
	 * @since 2.6.0
	 * @param string $timestamp Timestamp string.
	 * @param string $format    Date format.
	 * @return string
	 */
	private function localize_timestamp( $timestamp, $format ) {

		if ( ! is_string( $timestamp ) || '' === $timestamp ) {
			return '';
		}

		$time = strtotime( $timestamp );

		if ( false === $time ) {
			return $timestamp;
		}

		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( $format, $time );
		}

		return date_i18n( $format, $time );

	}

	/**
	 * Get status of WP_DEBUG
	 *
	 * @since 1.0.0
	 */
	public function get_status() {

		$value     = self::get_logging_info();
		$status    = $value['status'];
		$date_time = $this->localize_timestamp( $value['on'], 'M j, Y - H:i:s' );

		if ( 'enabled' === $status ) {
			$status_label = esc_html__( 'enabled', 'debug-log-manager' );
		} else {
			$status_label = esc_html__( 'disabled', 'debug-log-manager' );
		}

		return '<div id="debug-log-status" class="dlm-log-status"><strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . ucfirst( $status_label ) . ' ' . esc_html__( 'on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ) . '</div>';

	}

	/**
	 * Get log auto-refresh status
	 *
	 * @since 1.3.0
	 */
	public function get_autorefresh_status() {

		$autorefresh_status = get_option( 'debug_log_manager_autorefresh', 'disabled' );

		if ( 'enabled' === $autorefresh_status ) {
			$status_label = esc_html__( 'enabled', 'debug-log-manager' );
		} else {
			$status_label = esc_html__( 'disabled', 'debug-log-manager' );
		}

		return '<div id="debug-autorefresh-status" class="dlm-autorefresh-status"><strong>' . esc_html__( 'Auto-Refresh', 'debug-log-manager' ) . '</strong>: ' . ucfirst( $status_label ) . '</div>';

	}

	/* ----------------------------------------------------------------------
	 * Admin AJAX
	 * ------------------------------------------------------------------- */

	/**
	 * Verify an admin AJAX request: POST only, capability and nonce. Sends a
	 * JSON error and exits when the check fails.
	 *
	 * @since 2.6.0
	 * @param string $nonce_action Nonce action for this request.
	 */
	private function verify_admin_ajax_request( $nonce_action ) {

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' !== $method ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid request method.', 'debug-log-manager' ) ), 405 );
		}

		if ( ! \Debug_Log_Manager::current_user_can_manage() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to do this.', 'debug-log-manager' ) ), 403 );
		}

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Your session has expired. Please reload the page.', 'debug-log-manager' ) ), 403 );
		}

	}

	/**
	 * Get the log file size for display.
	 *
	 * @since 2.6.0
	 * @return string
	 */
	private function get_log_file_size() {

		$path = self::get_log_file_path();

		clearstatcache();

		if ( false === $path || ! is_file( $path ) ) {
			return size_format( 0 );
		}

		return size_format( (int) filesize( $path ) );

	}

	/**
	 * Enable / disable WP_DEBUG
	 *
	 * @since 1.0.0
	 */
	public function toggle_debugging() {

		$this->verify_admin_ajax_request( 'dlm_toggle_debugging' );

		$log_info                   = self::get_logging_info();
		$modify_script_debug_status = get_option( 'debug_log_manager_modify_script_debug', 'enabled' );
		$date_time                  = $this->localize_timestamp( gmdate( 'Y-m-d H:i:s' ), 'M j, Y - H:i:s' );
		$date_time_for_option       = gmdate( 'M j, Y H:i:s' ); // in UTC

		if ( 'enabled' !== $log_info['status'] ) {

			$log_file_path = $this->ensure_valid_log_file_path();

			if ( false === $log_file_path ) {
				wp_send_json_error( array( 'message' => esc_html__( 'The log file could not be created. Please check that the uploads directory is writable.', 'debug-log-manager' ) ), 500 );
			}

			try {
				// If WP_DEBUG_LOG is defined, copy entries of the existing debug.log file into the log file created by this plugin.
				$copy = $this->import_existing_debug_log( $log_file_path );

				$log_trimmer = new Log_Trimmer();
				$log_trimmer->maybe_trim_log( $log_file_path );

				// Write wp-config.php before saving the status, so the two never disagree.
				$this->add_debug_constants( $log_file_path, $modify_script_debug_status );
			} catch ( \Exception $e ) {
				try {
					$this->remove_debug_constants( $modify_script_debug_status, true );
				} catch ( \Exception $rollback_exception ) {
					// Nothing more we can do. The error below tells the user.
				}

				wp_send_json_error( array( 'message' => esc_html__( 'wp-config.php could not be updated, so error logging was not enabled. Please check that wp-config.php is writable.', 'debug-log-manager' ) ), 500 );
			}

			update_option(
				'debug_log_manager',
				array(
					'status' => 'enabled',
					'on'     => $date_time_for_option,
				),
				false
			);

			wp_send_json_success(
				array(
					'status'  => 'enabled',
					'copy'    => $copy,
					'message' => '<strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . esc_html__( 'Enabled on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ),
					'entries' => $this->format_entries_for_ajax( $this->get_processed_entries_array() ),
					'size'    => $this->get_log_file_size(),
				)
			);

		}

		try {
			$this->remove_debug_constants( $modify_script_debug_status );
		} catch ( \Exception $e ) {
			wp_send_json_error( array( 'message' => esc_html__( 'wp-config.php could not be updated, so error logging was not disabled. Please check that wp-config.php is writable.', 'debug-log-manager' ) ), 500 );
		}

		update_option(
			'debug_log_manager',
			array(
				'status' => 'disabled',
				'on'     => $date_time_for_option,
			),
			false
		);

		wp_send_json_success(
			array(
				'status'  => 'disabled',
				'copy'    => false,
				'message' => '<strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . esc_html__( 'Disabled on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ),
				'entries' => array(),
				'size'    => '',
			)
		);

	}

	/**
	 * Flip an enabled/disabled option.
	 *
	 * @since 2.6.0
	 * @param string $option_name Option name.
	 * @param string $default     Default value.
	 * @return string The new value.
	 */
	private function toggle_option_status( $option_name, $default ) {

		$new_status = ( 'enabled' === get_option( $option_name, $default ) ) ? 'disabled' : 'enabled';

		update_option( $option_name, $new_status, false );

		return $new_status;

	}

	/**
	 * Toggle auto-refresh of entries table
	 *
	 * @since 1.3.0
	 */
	public function toggle_autorefresh() {

		$this->verify_admin_ajax_request( 'dlm_toggle_autorefresh' );

		$status = $this->toggle_option_status( 'debug_log_manager_autorefresh', 'disabled' );
		$label  = ( 'enabled' === $status ) ? esc_html__( 'Enabled', 'debug-log-manager' ) : esc_html__( 'Disabled', 'debug-log-manager' );

		wp_send_json_success(
			array(
				'status'  => $status,
				'message' => '<strong>' . esc_html__( 'Auto-Refresh', 'debug-log-manager' ) . '</strong>: ' . $label,
			)
		);

	}

	/**
	 * Toggle JS error logging status
	 *
	 * @since 1.3.0
	 */
	public function toggle_js_error_logging() {

		$this->verify_admin_ajax_request( 'dlm_toggle_js_error_logging' );

		wp_send_json_success( array( 'status' => $this->toggle_option_status( 'debug_log_manager_js_error_logging', 'enabled' ) ) );

	}

	/**
	 * Toggle SCRIPT_DEBUG modification status
	 *
	 * @since 1.3.0
	 */
	public function toggle_script_debug_modification_status() {

		$this->verify_admin_ajax_request( 'dlm_toggle_script_debug_mod' );

		wp_send_json_success( array( 'status' => $this->toggle_option_status( 'debug_log_manager_modify_script_debug', 'enabled' ) ) );

	}

	/**
	 * Toggle processing non-UTC timezones status.
	 *
	 * Since 2.6.0 all timezones are always parsed and the setting is no longer
	 * shown. The handler is kept so older cached admin pages keep working.
	 *
	 * @since 1.3.0
	 */
	public function toggle_process_non_utc_timezones_status() {

		$this->verify_admin_ajax_request( 'dlm_toggle_process_non_utc_timezones' );

		wp_send_json_success( array( 'status' => $this->toggle_option_status( 'debug_log_manager_process_non_utc_timezones', 'enabled' ) ) );

	}

	/* ----------------------------------------------------------------------
	 * Log parsing
	 * ------------------------------------------------------------------- */

	/**
	 * Split raw log text into entries. A new entry starts only at a timestamp
	 * at the start of a line. Text without a timestamp of its own (stack
	 * traces, print_r() dumps) stays with the entry above it. Text before
	 * the first timestamp is kept as its own entry.
	 *
	 * @since 2.6.0
	 * @param string $log Raw log text.
	 * @return string[] Entries, oldest first.
	 */
	public function split_log_entries( $log ) {

		$entry_start = '/^' . self::TIMESTAMP_REGEX . '/';
		$entries     = array();
		$current     = null;

		foreach ( explode( "\n", $log ) as $line ) {
			$line = rtrim( $line, "\r" );

			if ( 1 === preg_match( $entry_start, $line ) ) {
				if ( null !== $current ) {
					$entries[] = $current;
				}
				$current = $line;
			} elseif ( null === $current ) {
				$current = $line;
			} else {
				$current .= "\n" . $line;
			}
		}

		if ( null !== $current ) {
			$entries[] = $current;
		}

		$non_empty = array();

		foreach ( $entries as $entry ) {
			$entry = rtrim( $entry );

			if ( '' !== trim( $entry ) ) {
				$non_empty[] = $entry;
			}
		}

		return $non_empty;

	}

	/**
	 * Classify a log message.
	 *
	 * JavaScript entries are matched by prefix only, so text inside a
	 * browser-submitted message cannot change the type.
	 *
	 * @since 2.6.0
	 * @param string $message Log message without the timestamp.
	 * @return array Type key, type label and the message without its type prefix.
	 */
	private function classify_message( $message ) {

		if ( 0 === strpos( $message, self::JS_LOG_PREFIX ) ) {
			return array( 'js', __( 'JavaScript', 'debug-log-manager' ), substr( $message, strlen( self::JS_LOG_PREFIX ) ) );
		}

		if ( 0 === strpos( $message, self::LEGACY_JS_LOG_PREFIX ) ) {
			return array( 'js', __( 'JavaScript', 'debug-log-manager' ), substr( $message, strlen( self::LEGACY_JS_LOG_PREFIX ) ) );
		}

		// A message that starts with a known prefix gets that type, whatever text
		// follows (a database error quoting a query that contains "PHP Fatal",
		// for example). Other formats fall back to a search of the whole text.
		$prefixes = array(
			'PHP Fatal'                => 'fatal',
			'PHP Warning'              => 'warning',
			'PHP Notice'               => 'notice',
			'PHP Deprecated'           => 'deprecated',
			'PHP Parse'                => 'parse',
			'WordPress database error' => 'database',
		);

		$kind    = '';
		$trimmed = ltrim( $message );

		foreach ( $prefixes as $prefix => $prefix_kind ) {
			if ( 0 === strpos( $trimmed, $prefix ) ) {
				$kind = $prefix_kind;
				break;
			}
		}

		if ( '' === $kind ) {
			if ( false !== strpos( $message, 'PHP Fatal' ) || false !== strpos( $message, 'FATAL' ) || false !== strpos( $message, 'E_ERROR' ) ) {
				$kind = 'fatal';
			} elseif ( false !== strpos( $message, 'PHP Warning' ) || false !== strpos( $message, 'E_WARNING' ) ) {
				$kind = 'warning';
			} elseif ( false !== strpos( $message, 'PHP Notice' ) || false !== strpos( $message, 'E_NOTICE' ) ) {
				$kind = 'notice';
			} elseif ( false !== strpos( $message, 'PHP Deprecated' ) ) {
				$kind = 'deprecated';
			} elseif ( false !== strpos( $message, 'PHP Parse' ) || false !== strpos( $message, 'E_PARSE' ) ) {
				$kind = 'parse';
			} elseif ( false !== strpos( $message, 'EXCEPTION:' ) ) {
				$kind = 'exception';
			} elseif ( false !== strpos( $message, 'WordPress database error' ) ) {
				$kind = 'database';
			}
		}

		switch ( $kind ) {
			case 'fatal':
				return array( 'fatal', __( 'PHP Fatal', 'debug-log-manager' ), str_replace( array( 'PHP Fatal error: ', 'PHP Fatal: ', 'FATAL ', 'E_ERROR: ' ), '', $message ) );
			case 'warning':
				return array( 'warning', __( 'PHP Warning', 'debug-log-manager' ), str_replace( array( 'PHP Warning: ', 'E_WARNING: ' ), '', $message ) );
			case 'notice':
				return array( 'notice', __( 'PHP Notice', 'debug-log-manager' ), str_replace( array( 'PHP Notice: ', 'E_NOTICE: ' ), '', $message ) );
			case 'deprecated':
				return array( 'deprecated', __( 'PHP Deprecated', 'debug-log-manager' ), str_replace( 'PHP Deprecated: ', '', $message ) );
			case 'parse':
				return array( 'parse', __( 'PHP Parse', 'debug-log-manager' ), str_replace( array( 'PHP Parse error: ', 'E_PARSE: ' ), '', $message ) );
			case 'exception':
				return array( 'exception', __( 'PHP Exception', 'debug-log-manager' ), str_replace( 'EXCEPTION: ', '', $message ) );
			case 'database':
				return array( 'database', __( 'Database', 'debug-log-manager' ), str_replace( 'WordPress database error ', '', $message ) );
		}

		return array( 'other', __( 'Other', 'debug-log-manager' ), $message );

	}

	/**
	 * Split a message into its text, stack trace, and the file and line PHP
	 * appended ("in /path/file.php on line 12" or "in /path/file.php:12").
	 *
	 * Works on raw (unescaped) text.
	 *
	 * @since 2.6.0
	 * @param string $details Message without the type prefix.
	 * @return array With message, stack_trace, file and line keys.
	 */
	private function extract_error_location( $details ) {

		$result = array(
			'message'     => $details,
			'stack_trace' => '',
			'file'        => '',
			'line'        => '',
		);

		$stack_position = strpos( $details, 'Stack trace:' );

		if ( false !== $stack_position ) {
			$result['message']     = substr( $details, 0, $stack_position );
			$result['stack_trace'] = substr( $details, $stack_position + strlen( 'Stack trace:' ) );
		}

		$message = $result['message'];

		if ( false === strpos( $message, ABSPATH ) ) {
			$result['message'] = trim( $message );
			return $result;
		}

		// PHP appends the location at the end, so use the last " in /".
		$in_position = strrpos( $message, ' in /' );

		if ( false !== $in_position ) {
			$location          = trim( substr( $message, $in_position + 4 ) );
			$result['message'] = substr( $message, 0, $in_position );

			if ( preg_match( '/^(.+?) on line (\d+)/s', $location, $matches ) ) {
				$result['file'] = $matches[1];
				$result['line'] = $matches[2];
			} elseif ( preg_match( '/^(.+):(\d+)$/s', $location, $matches ) ) {
				$result['file'] = $matches[1];
				$result['line'] = $matches[2];
			} else {
				$result['file'] = $location;
			}
		}

		$result['message'] = trim( $result['message'] );

		return $result;

	}

	/**
	 * Escape log text for HTML output.
	 *
	 * Log content is plain text, not HTML. One entity layer is decoded first,
	 * so text that was entity-encoded when it was written (e.g. "&lt;" from
	 * sanitize_text_field()) displays as "<". The result is then escaped in
	 * full, so the decode cannot produce markup. ENT_SUBSTITUTE keeps text
	 * with invalid UTF-8 instead of returning an empty string.
	 *
	 * @since 2.6.0
	 * @param string $text Raw log text.
	 * @return string
	 */
	private function escape_log_text( $text ) {

		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );

	}

	/**
	 * Get the plugins list once per request.
	 *
	 * @since 2.6.0
	 * @return array
	 */
	private function get_plugins_list() {

		if ( ! isset( $this->parse_context['plugins'] ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$this->parse_context['plugins'] = get_plugins();
		}

		return $this->parse_context['plugins'];

	}

	/**
	 * URL-encode each segment of a relative path.
	 *
	 * @since 2.6.0
	 * @param string $path Relative path.
	 * @return string
	 */
	private function encode_url_path( $path ) {

		return implode( '/', array_map( 'rawurlencode', explode( '/', ltrim( $path, '/' ) ) ) );

	}

	/**
	 * Build a source link (plugin or theme name).
	 *
	 * @since 2.6.0
	 * @param string $name Plugin or theme name.
	 * @param string $uri  Plugin or theme URI.
	 * @return string HTML.
	 */
	private function get_source_name_html( $name, $uri ) {

		if ( empty( $uri ) ) {
			return esc_html( $name );
		}

		return '<a href="' . esc_url( $uri ) . '" target="_blank" rel="noopener noreferrer" class="error-source-link">' . esc_html( $name ) . '<span class="dashicons dashicons-external offset-up"></span></a>';

	}

	/**
	 * Build the "source / file / line" HTML appended to an entry.
	 *
	 * @since 2.6.0
	 * @param string $file Absolute file path.
	 * @param string $line Line number.
	 * @return string HTML, or empty when the file is not in core, a theme or a plugin.
	 */
	private function get_error_source_html( $file, $line ) {

		$file      = wp_normalize_path( $file );
		$abspath   = wp_normalize_path( ABSPATH );
		$theme_dir = wp_normalize_path( get_theme_root() );
		$plugin_dir = wp_normalize_path( WP_PLUGIN_DIR );
		$line      = ( '' === $line ) ? '' : (string) absint( $line );

		$file_edit_allowed = ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT );
		$editor_admin_url  = is_multisite() ? 'network_admin_url' : 'admin_url';

		$source_html = '';
		$link_url    = '';

		if ( 0 === strpos( $file, $abspath . 'wp-admin/' ) || 0 === strpos( $file, $abspath . 'wp-includes/' ) ) {

			$relative_path = substr( $file, strlen( $abspath ) );
			$source_html   = esc_html__( 'WordPress core', 'debug-log-manager' );
			$link_url      = 'https://github.com/WordPress/wordpress-develop/blob/' . rawurlencode( $this->parse_context['wp_version'] ) . '/src/' . $this->encode_url_path( $relative_path ) . ( '' !== $line ? '#L' . $line : '' );

		} elseif ( 0 === strpos( $file, trailingslashit( $theme_dir ) ) ) {

			$relative_path = substr( $file, strlen( trailingslashit( $theme_dir ) ) ); // e.g. twentytwentyfive/functions.php
			$theme_slug    = strtok( $relative_path, '/' );
			$file_in_theme = (string) substr( $relative_path, strlen( $theme_slug ) + 1 );

			if ( ! isset( $this->parse_context['themes'][ $theme_slug ] ) ) {
				$theme = wp_get_theme( $theme_slug );
				$this->parse_context['themes'][ $theme_slug ] = $theme->exists()
					? array( 'name' => $theme->get( 'Name' ), 'uri' => $theme->get( 'ThemeURI' ) )
					: array( 'name' => $theme_slug, 'uri' => '' );
			}

			$theme_info  = $this->parse_context['themes'][ $theme_slug ];
			$source_html = esc_html__( 'Theme', 'debug-log-manager' ) . ': ' . $this->get_source_name_html( $theme_info['name'], $theme_info['uri'] );

			if ( $file_edit_allowed && '' !== $file_in_theme ) {
				$link_url = add_query_arg(
					array(
						'file'  => rawurlencode( $file_in_theme ),
						'theme' => rawurlencode( $theme_slug ),
					),
					call_user_func( $editor_admin_url, 'theme-editor.php' )
				);
			}

		} elseif ( 0 === strpos( $file, trailingslashit( $plugin_dir ) ) ) {

			$relative_path = substr( $file, strlen( trailingslashit( $plugin_dir ) ) ); // e.g. debug-log-manager/bootstrap.php
			$plugin_slug   = strtok( $relative_path, '/' );
			$plugin_file   = '';
			$plugin_name   = $plugin_slug;
			$plugin_uri    = '';

			foreach ( $this->get_plugins_list() as $plugin_path_file => $plugin_info ) {
				if ( 0 === strpos( $plugin_path_file, $plugin_slug . '/' ) || $plugin_path_file === $plugin_slug ) {
					$plugin_file = $plugin_path_file;
					$plugin_name = $plugin_info['Name'];
					$plugin_uri  = $plugin_info['PluginURI'];
					break;
				}
			}

			$source_html = esc_html__( 'Plugin', 'debug-log-manager' ) . ': ' . $this->get_source_name_html( $plugin_name, $plugin_uri );

			if ( $file_edit_allowed && '' !== $plugin_file ) {
				$link_url = add_query_arg(
					array(
						'file'   => rawurlencode( $relative_path ),
						'plugin' => rawurlencode( $plugin_file ),
					),
					call_user_func( $editor_admin_url, 'plugin-editor.php' )
				);
			}

		} else {
			return '';
		}

		$file_html = esc_html( self::get_display_path( $file ) );

		if ( '' !== $link_url ) {
			$file_html = '<a href="' . esc_url( $link_url ) . '" target="_blank" rel="noopener noreferrer" class="error-source-link">' . $file_html . '<span class="dashicons dashicons-visibility offset-down"></span></a>';
		}

		return $source_html . '<br />' . esc_html__( 'File', 'debug-log-manager' ) . ': ' . $file_html . '<br />' . esc_html__( 'Line', 'debug-log-manager' ) . ': ' . esc_html( $line );

	}

	/**
	 * Parse one raw log entry.
	 *
	 * @since 2.6.0
	 * @param string $raw_entry Raw entry text.
	 * @return array With timestamp, type and details (HTML) keys.
	 */
	private function parse_log_entry( $raw_entry ) {

		$timestamp = '';
		$message   = $raw_entry;

		if ( preg_match( '/^' . self::TIMESTAMP_REGEX . '\s?(.*)$/s', $raw_entry, $matches ) ) {
			$timestamp = $matches[1];
			$message   = $matches[2];
		}

		list( $type_key, $type_label, $details ) = $this->classify_message( trim( $message ) );

		$details = trim( $details );

		// Browser-submitted text is never parsed for file locations.
		if ( 'js' === $type_key ) {
			$location = array(
				'message'     => $details,
				'stack_trace' => '',
				'file'        => '',
				'line'        => '',
			);
		} else {
			$location = $this->extract_error_location( $details );
		}

		if ( 'other' === $type_key && '' === $location['stack_trace'] && $this->is_json_structure( $location['message'] ) ) {
			// For JSON in an error message, originally added via error_log( json_encode( $variable ) ).
			// Decoded JSON is log text, not trusted HTML.
			$details_html = '<pre>' . esc_html( print_r( json_decode( $location['message'], true ), true ) ) . '</pre>';
		} else {
			$details_html = $this->escape_log_text( $location['message'] );
		}

		if ( '' !== $location['stack_trace'] ) {
			$stack_html = $this->escape_log_text( str_replace( ABSPATH, '/', $location['stack_trace'] ) );

			if ( 'fatal' === $type_key ) {
				// Put each stack frame (#0, #1, ...) on its own line.
				$formatted = preg_replace( '/(^|\s)#(\d+)\s/', '$1<hr />#$2 ', $stack_html );

				if ( is_string( $formatted ) ) {
					$stack_html = $formatted;
				}
			}

			$details_html .= '<hr />Stack trace:' . $stack_html;
		}

		if ( '' !== $location['file'] ) {
			$source_html = $this->get_error_source_html( $location['file'], $location['line'] );

			if ( '' !== $source_html ) {
				$details_html = '<span class="error-details">' . $details_html . '</span><hr />' . $source_html;
			}
		}

		return array(
			'timestamp' => $timestamp,
			'type'      => $type_label,
			'details'   => trim( $details_html ),
		);

	}

	/**
	 * Get processed and de-duplicated log entries, newest first.
	 *
	 * @since 2.6.0
	 * @return array List of entries with type, details (HTML) and occurrences.
	 */
	public function get_processed_entries_array() {

		$debug_log_file_path = self::get_log_file_path();

		if ( false === $debug_log_file_path || ! is_file( $debug_log_file_path ) || ! is_readable( $debug_log_file_path ) ) {
			return array();
		}

		$log_trimmer = new Log_Trimmer();
		$log_trimmer->maybe_trim_log( $debug_log_file_path );

		// Read only the newest bounded chunk to avoid loading the entire log into memory.
		$log = $log_trimmer->read_tail_chunk( $debug_log_file_path );

		if ( false === $log || '' === $log ) {
			return array();
		}

		$raw_entries = $this->split_log_entries( $log );
		unset( $log );

		// Keep the newest 100k entries, newest first.
		$raw_entries = array_reverse( array_slice( $raw_entries, -100000 ) );

		$this->parse_context = array(
			'wp_version' => get_bloginfo( 'version' ),
			'themes'     => array(),
		);

		// Keyed by a hash of the details, so de-duplication is O(1) per entry.
		$errors_master_list = array();

		foreach ( $raw_entries as $raw_entry ) {
			$entry = $this->parse_log_entry( $raw_entry );
			$key   = md5( $entry['details'] );

			if ( isset( $errors_master_list[ $key ] ) ) {
				$errors_master_list[ $key ]['occurrences'][] = $entry['timestamp'];
			} else {
				$errors_master_list[ $key ] = array(
					'type'        => $entry['type'],
					'details'     => $entry['details'],
					'occurrences' => array( $entry['timestamp'] ),
				);
			}
		}

		$this->parse_context = array();

		return array_values( $errors_master_list );

	}

	/**
	 * Get the processed debug log data
	 *
	 * @return string $errors_master_list The processed error log entries, as JSON
	 * @since 1.2.0
	 */
	public function get_processed_entries() {

		$json = wp_json_encode( $this->get_processed_entries_array() );

		return ( false === $json ) ? '[]' : $json;

	}

	/**
	 * Get the "n occurrences logged" text.
	 *
	 * @since 2.6.0
	 * @param int $count Occurrence count.
	 * @return string Plain text.
	 */
	private function get_occurrence_text( $count ) {

		/* translators: %s: number of occurrences */
		return sprintf( _n( '%s occurrence logged', '%s occurrences logged', $count, 'debug-log-manager' ), number_format_i18n( $count ) );

	}

	/**
	 * Format entries as data table rows for AJAX responses.
	 *
	 * @since 2.6.0
	 * @param array $errors_master_list Processed entries.
	 * @return array
	 */
	private function format_entries_for_ajax( $errors_master_list ) {

		$entries = array();
		$n       = 1;

		foreach ( $errors_master_list as $error ) {
			$occurrence_count    = count( $error['occurrences'] );
			$localized_timestamp = $this->localize_timestamp( $error['occurrences'][0], 'M j, Y - H:i:s' ); // last occurrence

			$entries[] = array(
				$n,
				esc_html( $error['type'] ),
				wp_kses_post( $error['details'] ),
				esc_html( $localized_timestamp ) . '<br /><span class="dlm-faint">(' . esc_html( $this->get_occurrence_text( $occurrence_count ) ) . ')</span>',
			);

			$n++;
		}

		return $entries;

	}

	/**
	 * Get the latest entries for auto-refresh feature
	 *
	 * @since 1.0.0
	 */
	public function get_latest_entries() {

		$this->verify_admin_ajax_request( 'dlm_get_latest_entries' );

		wp_send_json_success(
			array(
				'entries' => $this->format_entries_for_ajax( $this->get_processed_entries_array() ),
				'size'    => $this->get_log_file_size(),
			)
		);

	}

	/**
	 * Get debug log in data table format
	 *
	 * @since 1.0.0
	 */
	public function get_entries_datatable() {

		$error_types  = self::get_error_types();
		$hidden_types = self::get_hidden_error_types();
		$shown_count  = count( $error_types ) - count( $hidden_types );

		if ( 0 === count( $hidden_types ) ) {
			$toggle_text = __( 'All Types', 'debug-log-manager' );
		} elseif ( 0 === $shown_count ) {
			$toggle_text = __( 'No Types', 'debug-log-manager' );
		} else {
			/* translators: 1: number of error types shown, 2: total number of error types */
			$toggle_text = sprintf( __( '%1$s of %2$s Types', 'debug-log-manager' ), number_format_i18n( $shown_count ), number_format_i18n( count( $error_types ) ) );
		}

		?>
		<div>
			<div id="errorTypeFilter" class="dlm-error-type-filter">
				<button type="button" class="button dlm-type-filter-toggle<?php echo empty( $hidden_types ) ? '' : ' dlm-type-filter-active'; ?>" aria-expanded="false" aria-controls="dlm-type-filter-panel" aria-haspopup="true">
					<span class="dlm-type-filter-text"><?php echo esc_html( $toggle_text ); ?></span>
				</button>
				<div id="dlm-type-filter-panel" class="dlm-type-filter-panel" role="group" aria-label="<?php esc_attr_e( 'Error types to show', 'debug-log-manager' ); ?>" hidden>
					<div class="dlm-type-filter-actions">
						<button type="button" class="button-link dlm-type-filter-all"><?php esc_html_e( 'Show all', 'debug-log-manager' ); ?></button>
						<button type="button" class="button-link dlm-type-filter-none"><?php esc_html_e( 'Hide all', 'debug-log-manager' ); ?></button>
					</div>
					<?php foreach ( $error_types as $type_key => $type_label ) : ?>
						<div class="dlm-type-filter-item">
							<label>
								<input type="checkbox" value="<?php echo esc_attr( $type_key ); ?>" data-label="<?php echo esc_attr( $type_label ); ?>" <?php checked( ! in_array( $type_key, $hidden_types, true ) ); ?> />
								<span class="dlm-type-filter-label"><?php echo esc_html( $type_label ); ?></span>
							</label>
							<button type="button" class="button-link dlm-type-filter-only" aria-label="<?php /* translators: %s: error type, e.g. PHP Notice */ echo esc_attr( sprintf( __( 'Show only %s', 'debug-log-manager' ), $type_label ) ); ?>"><?php esc_html_e( 'Only', 'debug-log-manager' ); ?></button>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<table id="debug-log" class="wp-list-table widefat striped">
			<thead>
				<tr>
					<th class="dlm-entry-no">#</th>
					<th class="dlm-entry-type"><?php esc_html_e( 'Type', 'debug-log-manager' ); ?></th>
					<th class="dlm-entry-details"><?php esc_html_e( 'Details', 'debug-log-manager' ); ?></th>
					<th class="dlm-entry-datetime"><?php esc_html_e( 'Last Occurrence', 'debug-log-manager' ); ?></th>
				</tr>
			</thead>
			<tbody>
		<?php

		$errors_master_list = $this->get_processed_entries_array();

		$n = 1;

		foreach ( $errors_master_list as $error ) {

			$localized_timestamp = $this->localize_timestamp( $error['occurrences'][0], 'M j, Y - H:i:s' ); // last occurrence
			$occurrence_count    = count( $error['occurrences'] );
			?>

			<tr>
				<td class="dlm-entry-no"><?php echo esc_html( $n ); ?></td>
				<td class="dlm-entry-type"><?php echo esc_html( $error['type'] ); ?></td>
				<td class="dlm-entry-details"><?php echo wp_kses( $error['details'], 'post' ); ?></td>
				<td class="dlm-entry-datetime"><?php echo esc_html( $localized_timestamp ); ?><br /><span class="dlm-faint">(<?php echo esc_html( $this->get_occurrence_text( $occurrence_count ) ); ?>)</span></td>
			</tr>

			<?php
			$n++;

		}

		?>
			</tbody>
		</table>
		<?php

	}

	/**
	 * Get entries for dashboard widget
	 *
	 * @since 1.8.0
	 */
	public function get_dashboard_widget_entries() {

		$errors_master_list = $this->get_processed_entries_array();

		$n = 1;
		$entries_to_show = 5;

		?>
		<style>

			#debug_log_manager_widget.postbox .inside {
				margin: 0;
				padding: 0;
			}

			.dlm-dashboard-widget-entry {
				padding: 12px;
				border-bottom: 1px solid #e6e7e7;
			    word-wrap:  break-word; /* All browsers since IE 5.5+ */
			    overflow-wrap: break-word; /* Renamed property in CSS3 draft spec */
			}

			.dlm-dashboard-widget-entry:nth-child(odd) {
				background-color: #f6f7f7;
			}

			.dlm-dashboard-widget-entry-message a.error-source-link {
			    color: #50575e;
			    text-decoration: none;
			}

			.dlm-dashboard-widget-entry-message a.error-source-link span {
			    position: relative;
			    margin-left: 2px;
			    color: #777;
			    font-size: 18px;
			    width: 18px;
			    height: 18px;
			    transition: .25s;
			    text-decoration: none;
			}

			.dlm-dashboard-widget-entry-message a.error-source-link span.offset-up {
			    top: -1px;
			}

			.dlm-dashboard-widget-entry-message a.error-source-link span.offset-down {
			    top: 1px;
			}

			.dlm-dashboard-widget-entry-message a.error-source-link:hover {
			    color: #2271b1;
			    text-decoration: underline;
			}

			#debug-log .dlm-entry-details a.error-source-link:hover span {
			    color: #2271b1;
			    text-decoration: none;
			}

			.dlm-dashboard-widget-entry-meta {
				display: flex;
			}

			.dlm-dashboard-widget-entry-type {
				margin-right: 4px;
				font-weight: 600;
			}

			.dlm-dashboard-widget-footer {
				display: flex;
				justify-content: space-between;
				align-items: center;
				width: 100%;
				box-sizing: border-box;
				padding: 12px;
				background-color: #f6f7f7;
			}

		</style>
		<div class="dlm-dashboard-widget-entries">
		<?php

		foreach ( $errors_master_list as $error ) {

			if ( $n > $entries_to_show ) {
				break;
			}

			$localized_timestamp = $this->localize_timestamp( $error['occurrences'][0], 'M j, Y, H:i:s' ); // last occurrence

			?>
				<div class="dlm-dashboard-widget-entry">
					<div class="dlm-dashboard-widget-entry-meta">
						<div class="dlm-dashboard-widget-entry-type">
							<?php echo esc_html( $error['type'] ); ?>
						</div>
						<div class="dlm-dashboard-widget-entry-datetime">
							| <?php echo esc_html( $localized_timestamp ); ?>
						</div>
					</div>
					<div class="dlm-dashboard-widget-entry-message">
						<?php echo wp_kses( $error['details'], 'post' ); ?>
					</div>
				</div>
			<?php

			$n++;

		}

		?>
		</div>
		<div class="dlm-dashboard-widget-footer">
			<div class="dlm-dashboard-widget-logging-status">
				<?php echo wp_kses_post( $this->get_status() ); ?>
			</div>
			<a href="<?php echo esc_url( \Debug_Log_Manager::get_page_url() ); ?>" class="button"><?php esc_html_e( 'Go to Debug Log Manager', 'debug-log-manager' ); ?></a>
		</div>
		<?php

	}

	/**
	 * Clear log file
	 *
	 * @since 1.0.0
	 */
	public function clear_log() {

		$this->verify_admin_ajax_request( 'dlm_clear_log' );

		$debug_log_file_path = self::get_log_file_path();

		if ( false === $debug_log_file_path || ! is_file( $debug_log_file_path ) || false === file_put_contents( $debug_log_file_path, '', LOCK_EX ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'The log file could not be cleared.', 'debug-log-manager' ) ), 500 );
		}

		wp_send_json_success( array( 'size' => $this->get_log_file_size() ) );

	}

	/**
	 * Disable WP core's plugin/theme editor
	 *
	 * @since 2.0.0
	 */
	public function disable_wp_file_editor() {

		$this->verify_admin_ajax_request( 'dlm_disable_wp_file_editor' );

		try {
			$this->wp_config->update( 'constant', 'DISALLOW_FILE_EDIT', 'true', array( 'add' => true, 'raw' => true, 'normalize' => false ) );
		} catch ( \Exception $e ) {
			wp_send_json_error( array( 'message' => esc_html__( 'wp-config.php could not be updated. Please check that wp-config.php is writable.', 'debug-log-manager' ) ), 500 );
		}

		wp_send_json_success(
			array(
				'status' => 'disabled', // Plugin/theme editor
			)
		);

	}

	/* ----------------------------------------------------------------------
	 * JavaScript error logging (public endpoint)
	 * ------------------------------------------------------------------- */

	/**
	 * Whether JS error logging is enabled.
	 *
	 * @since 2.5.1
	 * @return bool
	 */
	private function is_js_error_logging_enabled() {

		$js_error_logging_status = self::get_dlm_option( 'debug_log_manager_js_error_logging', 'enabled' );

		return ( self::is_logging_enabled() && 'enabled' === $js_error_logging_status );

	}

	/**
	 * Decode JSON unicode escapes and HTML entities until the string is stable.
	 *
	 * One pass is not enough. A unicode escape can decode into another unicode
	 * escape, which a later json_decode() would turn into markup. The cap stops
	 * a crafted value from looping.
	 *
	 * @since 2.5.3
	 * @param string $value Raw field value.
	 * @return string
	 */
	private function decode_encoded_markup( $value ) {

		$previous = '';
		$guard    = 0;

		while ( $value !== $previous && $guard < 5 ) {
			$previous = $value;
			$decoded  = preg_replace_callback(
				'/\\\\u([0-9a-fA-F]{4})/',
				array( $this, 'decode_json_unicode_escape' ),
				$value
			);

			if ( is_string( $decoded ) ) {
				$value = $decoded;
			}

			$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$guard++;
		}

		return $value;

	}

	/**
	 * Convert one JSON \uXXXX escape to a UTF-8 character.
	 *
	 * UTF-16 surrogate code points are left unchanged. They are not characters,
	 * and emitting them as UTF-8 would be invalid.
	 *
	 * @since 2.5.3
	 * @param array $matches Regex matches. Index 1 is the hexadecimal code point.
	 * @return string
	 */
	private function decode_json_unicode_escape( $matches ) {

		$codepoint = hexdec( $matches[1] );

		if ( $codepoint < 0x80 ) {
			return chr( $codepoint );
		}

		if ( $codepoint < 0x800 ) {
			return chr( 0xC0 | ( $codepoint >> 6 ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		if ( $codepoint >= 0xD800 && $codepoint <= 0xDFFF ) {
			return $matches[0];
		}

		if ( $codepoint < 0x10000 ) {
			return chr( 0xE0 | ( $codepoint >> 12 ) )
				. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		if ( $codepoint <= 0x10FFFF ) {
			return chr( 0xF0 | ( $codepoint >> 18 ) )
				. chr( 0x80 | ( ( $codepoint >> 12 ) & 0x3F ) )
				. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		return '';

	}

	/**
	 * Sanitize a field before writing to debug.log.
	 *
	 * @since 2.5.1
	 * @param mixed $value      Raw value. Non-scalar values become an empty string.
	 * @param int   $max_length Maximum allowed length.
	 * @return string
	 */
	private function sanitize_log_field( $value, $max_length = 500 ) {

		if ( is_bool( $value ) ) {
			$value = $value ? 'true' : 'false';
		} elseif ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = (string) $value;

		// Decode escapes before the tag check. sanitize_text_field() strips tags
		// only when a literal "<" is already present.
		$value = $this->decode_encoded_markup( $value );

		$filtered = sanitize_text_field( $value );
		$filtered = wp_strip_all_tags( $filtered );

		// strip_tags() skips "<" followed by whitespace, but wp_kses() reads
		// "< a ...>" as a tag. Remove anything kses would parse as a tag, using
		// the same pattern as wp_kses_split2(). Repeat until stable, so removing
		// one tag cannot join the pieces around it into a new one.
		for ( $pass = 0; $pass < 5; $pass++ ) {
			$stripped = preg_replace( '%<\s*/?\s*[a-zA-Z0-9-]+[^>]*>?%', '', $filtered );

			if ( ! is_string( $stripped ) || $stripped === $filtered ) {
				break;
			}

			$filtered = $stripped;
		}

		// Strip ASCII control characters and DEL.
		$stripped = preg_replace( '/[\x00-\x1F\x7F]/u', '', $filtered );
		$filtered = is_string( $stripped ) ? $stripped : '';

		// Strip Unicode line and paragraph separators.
		$stripped = preg_replace( '/[\x{2028}\x{2029}]/u', '', $filtered );
		$filtered = is_string( $stripped ) ? $stripped : '';

		// Collapse whitespace.
		$stripped = preg_replace( '/\s+/u', ' ', $filtered );
		$filtered = is_string( $stripped ) ? trim( $stripped ) : '';

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $filtered, 0, $max_length );
		}

		return substr( $filtered, 0, $max_length );

	}

	/**
	 * Remove the query string and fragment from a URL or path. They can hold
	 * tokens that must not end up in the log.
	 *
	 * @since 2.6.0
	 * @param string $url URL or path.
	 * @return string
	 */
	private function strip_url_query( $url ) {

		return substr( $url, 0, strcspn( $url, '?#' ) );

	}

	/**
	 * Validate Origin or Referer matches this site.
	 *
	 * @since 2.5.1
	 * @return bool
	 */
	private function validate_request_origin() {

		/**
		 * Skip same-site Origin/Referer validation for JS error logging.
		 *
		 * @since 2.5.1
		 * @param bool $skip Whether to skip validation.
		 */
		if ( apply_filters( 'dlm_js_error_log_skip_origin_check', false ) ) {
			return true;
		}

		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( empty( $site_host ) ) {
			return false;
		}

		$request_host = '';

		if ( ! empty( $_SERVER['HTTP_ORIGIN'] ) ) {
			$request_host = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ), PHP_URL_HOST );
		} elseif ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			$request_host = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), PHP_URL_HOST );
		} else {
			return false;
		}

		if ( empty( $request_host ) ) {
			return false;
		}

		return ( strtolower( $request_host ) === strtolower( $site_host ) );

	}

	/**
	 * Get the rate-limit key for the current client.
	 *
	 * Uses REMOTE_ADDR only. Headers such as X-Forwarded-For are set by the
	 * client and are not trusted. IPv6 clients are grouped by /64, because a
	 * single client usually controls a whole /64.
	 *
	 * @since 2.6.0
	 * @return string
	 */
	private function get_js_error_client_key() {

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filter the client IP used to rate-limit JS error logging.
		 *
		 * Sites behind a trusted reverse proxy or CDN can return the real
		 * visitor IP here. Only trust headers your proxy sets.
		 *
		 * @since 2.6.0
		 * @param string $ip Client IP from REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'debug_log_manager_js_error_log_client_ip', $ip );

		$bucket = $ip;

		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );

			if ( is_string( $packed ) && 16 === strlen( $packed ) ) {
				if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
					// IPv4-mapped address: use the IPv4 part.
					$bucket = inet_ntop( substr( $packed, 12 ) );
				} else {
					$bucket = bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
				}
			}
		}

		return substr( md5( (string) $bucket ), 0, 12 );

	}

	/**
	 * Check rate limit for JS error logging.
	 *
	 * All state lives in one non-autoloaded option, so request floods (with
	 * rotating IPs or user agents) cannot add rows to wp_options. The site-wide
	 * limit is checked first, then the per-client limit. Windows are fixed, not
	 * sliding. Lost increments under concurrency are acceptable.
	 *
	 * @since 2.5.1
	 * @return bool True if within limit, false if exceeded.
	 */
	private function check_js_error_rate_limit() {

		$now   = time();
		$state = get_option( self::JS_LOG_RATE_OPTION );

		if ( ! is_array( $state )
			|| ! isset( $state['window'], $state['total'], $state['clients'] )
			|| ! is_array( $state['clients'] )
			|| ( $now - (int) $state['window'] ) >= self::JS_LOG_RATE_WINDOW
			|| (int) $state['window'] > $now
		) {
			$state = array(
				'window'  => $now,
				'total'   => 0,
				'clients' => array(),
			);
		}

		if ( (int) $state['total'] >= self::JS_LOG_GLOBAL_RATE_LIMIT ) {
			return false;
		}

		$key = $this->get_js_error_client_key();

		if ( isset( $state['clients'][ $key ] ) ) {
			if ( (int) $state['clients'][ $key ] >= self::JS_LOG_RATE_LIMIT ) {
				return false;
			}
			$state['clients'][ $key ] = (int) $state['clients'][ $key ] + 1;
		} else {
			if ( count( $state['clients'] ) >= self::JS_LOG_RATE_MAX_CLIENTS ) {
				return false;
			}
			$state['clients'][ $key ] = 1;
		}

		$state['total'] = (int) $state['total'] + 1;

		update_option( self::JS_LOG_RATE_OPTION, $state, false );

		return true;

	}

	/**
	 * End a JS error logging request with an HTTP status.
	 *
	 * @since 2.6.0
	 * @param int $status HTTP status code.
	 */
	private function end_js_error_request( $status = 200 ) {

		// Before WP 5.1 the AJAX die handler ignores the response code, so set it here too.
		if ( ! headers_sent() ) {
			status_header( (int) $status );
		}

		wp_die( '', '', array( 'response' => (int) $status ) );

	}

	/**
	 * Log javascript errors
	 *
	 * @since 1.4.0
	 */
	public function log_js_errors() {

		if ( ! $this->is_js_error_logging_enabled() ) {
			$this->end_js_error_request( 403 );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' !== $method ) {
			$this->end_js_error_request( 405 );
		}

		// Check the declared size first, then the bytes actually read.
		if ( isset( $_SERVER['CONTENT_LENGTH'] ) && (int) $_SERVER['CONTENT_LENGTH'] > self::JS_LOG_MAX_BODY_BYTES ) {
			$this->end_js_error_request( 413 );
		}

		// Since we are using XHR for the js error logging, JSON data comes in via php://input.
		$raw_body = file_get_contents( 'php://input', false, null, 0, self::JS_LOG_MAX_BODY_BYTES + 1 );

		if ( ! is_string( $raw_body ) || '' === $raw_body ) {
			$this->end_js_error_request( 400 );
		}

		if ( strlen( $raw_body ) > self::JS_LOG_MAX_BODY_BYTES ) {
			$this->end_js_error_request( 413 );
		}

		// Rate-limit before doing any more work on the request.
		if ( ! $this->check_js_error_rate_limit() ) {
			$this->end_js_error_request( 429 );
		}

		$request = json_decode( $raw_body, true, 4 );
		unset( $raw_body );

		if ( ! is_array( $request ) ) {
			$this->end_js_error_request( 400 );
		}

		// Verify the nonce.
		// Source: https://plugins.svn.wordpress.org/lh-javascript-error-log/trunk/lh-javascript-error-log.php
		if ( ! isset( $request['nonce'] ) || ! is_string( $request['nonce'] ) || ! wp_verify_nonce( $request['nonce'], DLM__SLUG ) ) {
			$this->end_js_error_request( 403 );
		}

		$request_type = ( isset( $request['type'] ) && is_string( $request['type'] ) ) ? sanitize_text_field( $request['type'] ) : '';

		if ( 'wp-admin' === $request_type ) {
			if ( ! \Debug_Log_Manager::current_user_can_manage() ) {
				$this->end_js_error_request( 403 );
			}
		} elseif ( ! $this->validate_request_origin() ) {
			// All other requests, logged in or not, must come from this site.
			$this->end_js_error_request( 403 );
		}

		// Every field must be present and scalar. Arrays and objects would
		// otherwise trigger PHP warnings straight into the log.
		foreach ( array( 'message', 'script', 'lineNo', 'columnNo' ) as $field ) {
			if ( ! isset( $request[ $field ] ) || ! is_scalar( $request[ $field ] ) ) {
				$this->end_js_error_request( 400 );
			}
		}

		if ( isset( $request['pageUrl'] ) && ! is_scalar( $request['pageUrl'] ) ) {
			$this->end_js_error_request( 400 );
		}

		$message       = $this->sanitize_log_field( $request['message'] );
		$script        = $this->strip_url_query( $this->sanitize_log_field( $request['script'] ) );
		$line_number   = is_numeric( $request['lineNo'] ) ? (string) absint( $request['lineNo'] ) : '0';
		$column_number = is_numeric( $request['columnNo'] ) ? (string) absint( $request['columnNo'] ) : '0';
		$page_url      = isset( $request['pageUrl'] ) ? $this->strip_url_query( $this->sanitize_log_field( $request['pageUrl'] ) ) : '';

		if ( '' !== $page_url && '/' !== $page_url[0] ) {
			$page_url = '';
		}

		error_log( self::JS_LOG_PREFIX . $message . ' in ' . $script . ' on line ' . $line_number . ' column ' . $column_number . ' at ' . get_site_url() . $page_url );

		$this->end_js_error_request( 200 );

	}

	/**
	 * Check if a string is valid JSON
	 *
	 * @link https://stackoverflow.com/a/6041773
	 * @since 2.1.0
	 */
	public function is_json( $string ) {

		json_decode( $string );
		return json_last_error() === JSON_ERROR_NONE;

	}

	/**
	 * Check if a string is a JSON object or array.
	 *
	 * @since 2.6.0
	 * @param string $string String to check.
	 * @return bool
	 */
	private function is_json_structure( $string ) {

		$string = trim( $string );

		if ( '' === $string || ! in_array( $string[0], array( '{', '[' ), true ) ) {
			return false;
		}

		return $this->is_json( $string );

	}

}
