<?php
/**
 * Runs when the plugin is deleted. Removes all settings and the log directory.
 *
 * Deactivation always runs before uninstall, so the debug constants have
 * already been removed from wp-config.php.
 *
 * @since 2.6.0
 */

// If uninstall is not called from WordPress, abort.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete Debug Log Manager options from the current site.
 *
 * @since 2.6.0
 */
function debug_log_manager_uninstall_delete_options() {

	$option_names = array(
		'debug_log_manager',
		'debug_log_manager_autorefresh',
		'debug_log_manager_file_path',
		'debug_log_manager_js_error_logging',
		'debug_log_manager_modify_script_debug',
		'debug_log_manager_process_non_utc_timezones',
		'dlm_version',
		'dlm_js_log_rate',
		'dlm_upgrade_lock',
		'dlm_stray_log_path',
	);

	foreach ( $option_names as $option_name ) {
		delete_option( $option_name );
	}

}

/**
 * Delete the log directory in the current site's uploads directory. Only
 * files Debug Log Manager creates are deleted. Symlinks are never followed.
 *
 * @since 2.6.0
 */
function debug_log_manager_uninstall_delete_log_directory() {

	$upload_dir = wp_upload_dir( null, false );

	if ( empty( $upload_dir['basedir'] ) ) {
		return;
	}

	$dir = trailingslashit( $upload_dir['basedir'] ) . 'debug-log-manager';

	if ( is_link( $dir ) || ! is_dir( $dir ) ) {
		return;
	}

	$file_names = scandir( $dir );

	if ( ! is_array( $file_names ) ) {
		return;
	}

	foreach ( $file_names as $file_name ) {
		if ( '.' === $file_name || '..' === $file_name ) {
			continue;
		}

		$file_path = $dir . '/' . $file_name;

		if ( is_link( $file_path ) || ! is_file( $file_path ) ) {
			continue;
		}

		if ( in_array( $file_name, array( 'index.php', '.htaccess', 'web.config' ), true ) || preg_match( '/\.(log|tmp)$/i', $file_name ) ) {
			wp_delete_file( $file_path );
		}
	}

	// Removed only when empty.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	@rmdir( $dir );

}

/**
 * Run the uninstall.
 *
 * @since 2.6.0
 */
function debug_log_manager_uninstall() {

	// User meta is shared by every site in a network, so delete it once.
	delete_metadata( 'user', 0, 'dlm_hidden_error_types', '', true );

	if ( ! is_multisite() ) {
		debug_log_manager_uninstall_delete_options();
		debug_log_manager_uninstall_delete_log_directory();
		return;
	}

	// Since 2.6.0 DLM data lives on the main site. Earlier versions could also
	// leave options on other sites, so clean up every site.
	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $site_ids as $site_id ) {
		switch_to_blog( $site_id );
		debug_log_manager_uninstall_delete_options();
		debug_log_manager_uninstall_delete_log_directory();
		restore_current_blog();
	}

}

debug_log_manager_uninstall();
