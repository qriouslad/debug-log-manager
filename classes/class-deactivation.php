<?php

namespace DLM\Classes;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin Deactivation
 *
 * @since 1.0.0
 */
class Deactivation {

	/**
	 * Code that runs on plugin deactivation
	 *
	 * Turns error logging off so WP_DEBUG_LOG does not keep writing to a log
	 * that the trimmer cron no longer trims. Settings and the log file path
	 * are kept, so reactivation reuses the same log file. uninstall.php
	 * removes them.
	 *
	 * @since 1.0.0
	 */
	public function deactivate() {

		// On Multisite, DLM settings and the log file live on the main site.
		$switched = false;

		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$switched = true;
		}

		if ( Debug_Log::is_logging_enabled() ) {

			$debug_log = new Debug_Log();

			try {
				// Keep DISALLOW_FILE_EDIT if it is true: deactivating must never re-enable the file editor.
				$debug_log->remove_debug_constants( get_option( 'debug_log_manager_modify_script_debug', 'enabled' ), true );
			} catch ( \Exception $e ) {
				// wp-config.php could not be updated. Deactivation must still complete.
			}

			update_option(
				'debug_log_manager',
				array(
					'status' => 'disabled',
					'on'     => gmdate( 'Y-m-d H:i:s' ),
				),
				false
			);

		}

		delete_option( Debug_Log::JS_LOG_RATE_OPTION );

		wp_clear_scheduled_hook( 'dlm_trim_debug_log' );

		// Do not leave lines caught at the pre-2.6.0 log path behind.
		( new Debug_Log() )->merge_stray_log( true );
		wp_clear_scheduled_hook( Debug_Log::STRAY_LOG_HOOK );

		if ( $switched ) {
			restore_current_blog();
		}

	}

}
