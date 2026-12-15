<?php

namespace DLM\Classes;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin Activation
 *
 * @since 1.0.0
 */
class Activation {

	/**
	 * Code that runs on plugin activation
	 *
	 * @since 1.0.0
	 */
	public function activate() {

		// On Multisite, DLM settings and the log file live on the main site.
		$switched = false;

		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$switched = true;
		}

		// Create option to store logger status. Logging starts disabled:
		// deactivation removes the debug constants from wp-config.php. If an
		// older version left them in place, run_upgrade() reports it as enabled.

        $option_value = array(
            'status'    => 'disabled',
            'on'        => gmdate( 'Y-m-d H:i:s' ),
        );

        update_option( 'debug_log_manager', $option_value, false );

        // Keep settings from an earlier activation. add_option() does nothing if the option exists.
        add_option( 'debug_log_manager_autorefresh', 'disabled', '', 'no' ); // enabled | disabled
        add_option( 'debug_log_manager_js_error_logging', 'enabled', '', 'no' ); // enabled | disabled
        add_option( 'debug_log_manager_modify_script_debug', 'enabled', '', 'no' ); // enabled | disabled
        add_option( 'debug_log_manager_process_non_utc_timezones', 'enabled', '', 'no' ); // enabled | disabled

        // Protect the log directory and create the log file in it, for use in
        // the WP_DEBUG_LOG constant. An existing valid log file is reused.
        $debug_log = new Debug_Log();
        $debug_log->run_upgrade();
        update_option( 'dlm_version', DLM__VERSION, false );

        if ( ! wp_next_scheduled( 'dlm_trim_debug_log' ) ) {
            wp_schedule_event( time(), 'hourly', 'dlm_trim_debug_log' );
        }

		if ( $switched ) {
			restore_current_blog();
		}

	}

}
