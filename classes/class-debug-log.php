<?php

namespace DLM\Classes;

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
	 * Max JS error log requests per rate-limit window.
	 *
	 * @since 2.5.1
	 */
	const JS_LOG_RATE_LIMIT = 30;

	/**
	 * JS error log rate-limit window in seconds.
	 *
	 * @since 2.5.1
	 */
	const JS_LOG_RATE_WINDOW = 60;

	// The wp_config object
	private $wp_config;

	/**
	 * Class constructor
	 */
	public function __construct() {

		$this->wp_config = new WP_Config_Transformer; // already in the DLM\Classes namespace, so, no need to repeat

	}

	/**
	 * Get status of WP_DEBUG
	 *
	 * @since 1.0.0
	 */
	public function get_status() {

    	// If non-existent, create an empty index to prevent directory browsing and download of the debug log file
    	$uploads_path = wp_upload_dir()['basedir'] . '/debug-log-manager';
        if ( ! is_file( $uploads_path . '/index.php' ) ) {
	        file_put_contents( $uploads_path . '/index.php', '<?php // Nothing to show here' );    	
        }

		$value 		= get_option( 'debug_log_manager' );
		$status 	= $value['status'];

		if ( function_exists( 'wp_date' ) ) {
			$date_time 	= wp_date( 'M j, Y - H:i:s', strtotime( $value['on'] ) );
		} else {
			$date_time 	= date_i18n( 'M j, Y - H:i:s', strtotime( $value['on'] ) );
		}

		if ( 'enabled' == $status ) {

			return '<div id="debug-log-status" class="dlm-log-status"><strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . ucfirst( esc_html__( 'enabled', 'debug-log-manager' ) ) . ' ' . esc_html__( 'on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ) . '</div>';

		} elseif ( 'disabled' == $status ) {

			return '<div id="debug-log-status" class="dlm-log-status"><strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . ucfirst( esc_html__( 'disabled', 'debug-log-manager' ) ) . ' ' . esc_html__( 'on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ) . '</div>';

		} else {}

	}

	/**
	 * Get log auto-refresh status
	 *
	 * @since 1.3.0
	 */
	public function get_autorefresh_status() {

		if ( false !== get_option( 'debug_log_manager_autorefresh' ) ) {

			$autorefresh_status = get_option( 'debug_log_manager_autorefresh' );

		} else {

			$autorefresh_status = 'disabled';
	        update_option( 'debug_log_manager_autorefresh', $autorefresh_status, false );

		}

		if ( 'enabled' == $autorefresh_status ) {

			return '<div id="debug-autorefresh-status" class="dlm-autorefresh-status"><strong>' . esc_html__( 'Auto-Refresh', 'debug-log-manager' ) . '</strong>: ' . ucfirst( esc_html__( 'enabled', 'debug-log-manager' ) ) . '</div>';

		} elseif ( 'disabled' == $autorefresh_status ) {

			return '<div id="debug-autorefresh-status" class="dlm-autorefresh-status"><strong>' . esc_html__( 'Auto-Refresh', 'debug-log-manager' ) . '</strong>: ' . ucfirst( esc_html__( 'disabled', 'debug-log-manager' ) ) . '</div>';

		}

	}

	/**
	 * Enable / disable WP_DEBUG
	 *
	 * @since 1.0.0
	 */
	public function toggle_debugging() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {
				
				$log_info 				= get_option( 'debug_log_manager' );
		        $dlm_debug_log_file_path 	= get_option( 'debug_log_manager_file_path' );
		        $modify_script_debug_status = get_option( 'debug_log_manager_modify_script_debug', 'enabled' );

				if ( function_exists( 'wp_date' ) ) {
					$date_time 	= wp_date( 'M j, Y - H:i:s' ); // Localized according to WP timezone settings
				} else {
					$date_time 	= date_i18n( 'M j, Y - H:i:s' );

				}
				$date_time_for_option 	= date( 'M j, Y H:i:s' ); // in UTC

				if ( 'disabled' == $log_info['status']  ) {

					$option_value = array(
						'status'	=> 'enabled',
						'on'		=> $date_time_for_option,
					);

					update_option( 'debug_log_manager', $option_value, false );

					// If WP_DEBUG_LOG is defined, copy content of existing debug.log file into the log file created by this plugin

					if ( $this->wp_config->exists( 'constant', 'WP_DEBUG_LOG' ) ) {

						$wp_debug_log_const = $this->wp_config->get_value( 'constant', 'WP_DEBUG_LOG' );

						if ( in_array( $wp_debug_log_const, array( 'true', 'false' ), true ) ) {
							$wp_debug_log_const = (bool) $wp_debug_log_const;
						}

						if ( is_bool( $wp_debug_log_const ) ) {
							// WP_DEBUG_LOG is true or false. Log file is in default location of /wp-content/debug.log. 

							if ( is_file( WP_CONTENT_DIR . '/debug.log' ) ) {
								// Copy existing debug log content to this plugin's debug log.
								$default_debug_log_content = file_get_contents( WP_CONTENT_DIR . '/debug.log' );
								file_put_contents( $dlm_debug_log_file_path, $default_debug_log_content );
								unlink( realpath( WP_CONTENT_DIR . '/debug.log' ) ); // delete existing debug log
							}

						} elseif ( is_string( $wp_debug_log_const ) ) {
							// WP_DEBUG_LOG is custom path to log file. Copy existing debug log content to this plugin's debug log.

							if ( is_file( $wp_debug_log_const ) && ( $wp_debug_log_const != $dlm_debug_log_file_path ) ) {
								$custom_debug_log_content = file_get_contents( $wp_debug_log_const );
								file_put_contents( $dlm_debug_log_file_path, $custom_debug_log_content );
								unlink( $wp_debug_log_const ); // delete existing debug log
							}

						}

						$copy = true; // existing debug.log file's entries are copied to this plugin's debug.log file

					} else {

						$copy = false; // existing debug.log file's entries are NOT copied to this plugin's debug.log file

					}

					$log_trimmer = new Log_Trimmer();
					$log_trimmer->maybe_trim_log( $dlm_debug_log_file_path );

					// Define Debug constants in wp-config.php

					$options = array(
						'add'       => true, // Add the config if missing.
						'raw'       => true, // Display value in raw format without quotes.
						'normalize' => false, // Normalize config output using WP Coding Standards.
					);

					$this->wp_config->update( 'constant', 'WP_DEBUG', 'true', $options );

					if ( 'enabled' == $modify_script_debug_status ) {
						$options = array(
							'add'       => true, // Add the config if missing.
							'raw'       => true, // Display value in raw format without quotes.
							'normalize' => false, // Normalize config output using WP Coding Standards.
						);

						$this->wp_config->update( 'constant', 'SCRIPT_DEBUG', 'true', $options );
					}

					$options = array(
						'add'       => true, // Add the config if missing.
						'raw'       => false, // Display value in raw format without quotes.
						'normalize' => false, // Normalize config output using WP Coding Standards.
					);

					$this->wp_config->update( 'constant', 'WP_DEBUG_LOG', get_option( 'debug_log_manager_file_path' ), $options );

					$options = array(
						'add'       => true, // Add the config if missing.
						'raw'       => true, // Display value in raw format without quotes.
						'normalize' => false, // Normalize config output using WP Coding Standards.
					);

					$this->wp_config->update( 'constant', 'WP_DEBUG_DISPLAY', 'false', $options );

					$options = array(
						'add'       => true, // Add the config if missing.
						'raw'       => true, // Display value in raw format without quotes.
						'normalize' => false, // Normalize config output using WP Coding Standards.
					);

					$this->wp_config->update( 'constant', 'DISALLOW_FILE_EDIT', 'false', $options );

					// Get the debug.log file size

					$log_file_path 		= get_option( 'debug_log_manager_file_path' );
					$log_file_shortpath = str_replace( sanitize_text_field( $_SERVER['DOCUMENT_ROOT'] ), "", $log_file_path );
					$file_size 			= size_format( (int) filesize( $log_file_path ) );

					// Prepare entries from the debug log for the data table

					$errors_master_list = json_decode( $this->get_processed_entries(), true );

					$n = 1;
					$entries = array();

					foreach ( $errors_master_list as $error ) {

						if ( function_exists( 'wp_date' ) ) {
							$localized_timestamp 	= wp_date( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) ); // last occurrence
						} else {
							$localized_timestamp 	= date_i18n( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) );
						}

						$occurrence_count 		= count( $error['occurrences'] );

						$entry = array( 
								$n, 
								$error['type'], 
								wp_kses_post( $error['details'] ), 
								$localized_timestamp . '<br /><span class="dlm-faint">(' . sprintf( _n( '%s occurrence logged', '%s occurrences logged', $occurrence_count, 'debug-log-manager' ), number_format_i18n( $occurrence_count ) ) . ')<span>',
						);

						$entries[] = $entry;

						$n++;

					}

					// Assemble data to return

					$data = array(
						'status'	=> 'enabled',
						'copy'		=> $copy,
						'message' 	=> '<strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . esc_html__( 'Enabled on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ),
						'entries'	=> $entries,
						'size'		=> $file_size,
					);

					echo json_encode( $data );

				} elseif ( 'enabled' == $log_info['status'] ) {

					$option_value = array(
						'status'	=> 'disabled',
						'on'		=> $date_time_for_option,
					);

					update_option( 'debug_log_manager', $option_value, false );

					// Remove Debug constants in wp-config.php

					$this->wp_config->remove( 'constant', 'WP_DEBUG' );
					if ( 'enabled' == $modify_script_debug_status ) {
						$this->wp_config->remove( 'constant', 'SCRIPT_DEBUG' );
					}
					$this->wp_config->remove( 'constant', 'WP_DEBUG_LOG' );
					$this->wp_config->remove( 'constant', 'WP_DEBUG_DISPLAY' );
					$this->wp_config->remove( 'constant', 'DISALLOW_FILE_EDIT' );

					// Assemble data to return

					$data = array(
						'status'	=> 'disabled',
						'copy'		=> false,
						'message' 	=> '<strong>' . esc_html__( 'Error Logging', 'debug-log-manager' ) . '</strong>: ' . esc_html__( 'Disabled on', 'debug-log-manager' ) . ' ' . esc_html( $date_time ),
						'entries'	=> '',
						'size'		=> '',
					);

					echo json_encode( $data );

				} else {}
			
			}
		}

	}

	/**
	 * Toggle auto-refresh of entries table
	 *
	 * @since 1.3.0
	 */
	public function toggle_autorefresh() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {
				
				$autorefresh_status = get_option( 'debug_log_manager_autorefresh' );

				if ( $autorefresh_status == 'disabled' ) {

			        update_option( 'debug_log_manager_autorefresh', 'enabled', false );

					$data = array(
						'status'	=> 'enabled',
						'message' 	=> '<strong>' . esc_html__( 'Auto-Refresh', 'debug-log-manager' ) . '</strong>: ' . esc_html__( 'Enabled', 'debug-log-manager' ),
					);

					echo json_encode( $data );

				} elseif ( $autorefresh_status == 'enabled' ) {

			        update_option( 'debug_log_manager_autorefresh', 'disabled', false );

					$data = array(
						'status'	=> 'disabled',
						'message' 	=> '<strong>' . esc_html__( 'Auto-Refresh', 'debug-log-manager' ) . '</strong>: ' . esc_html__( 'Disabled', 'debug-log-manager' ),
					);

					echo json_encode( $data );

				} else {}

			}
		}

	}

	/**
	 * Toggle JS error logging status
	 *
	 * @since 1.3.0
	 */
	public function toggle_js_error_logging() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {
				
				$js_error_logging_status = get_option( 'debug_log_manager_js_error_logging', 'enabled' );

				if ( $js_error_logging_status == 'disabled' ) {

			        update_option( 'debug_log_manager_js_error_logging', 'enabled', false );

					$data = array(
						'status'	=> 'enabled',
					);

					echo json_encode( $data );

				} elseif ( $js_error_logging_status == 'enabled' ) {

			        update_option( 'debug_log_manager_js_error_logging', 'disabled', false );

					$data = array(
						'status'	=> 'disabled',
					);

					echo json_encode( $data );

				} else {}

			}
		}

	}

	/**
	 * Toggle SCRIPT_DEBUG modification status
	 *
	 * @since 1.3.0
	 */
	public function toggle_script_debug_modification_status() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {
				
				$modify_script_debug_status = get_option( 'debug_log_manager_modify_script_debug', 'enabled' );

				if ( $modify_script_debug_status == 'disabled' ) {

			        update_option( 'debug_log_manager_modify_script_debug', 'enabled', false );

					$data = array(
						'status'	=> 'enabled',
					);

					echo json_encode( $data );

				} elseif ( $modify_script_debug_status == 'enabled' ) {

			        update_option( 'debug_log_manager_modify_script_debug', 'disabled', false );

					$data = array(
						'status'	=> 'disabled',
					);

					echo json_encode( $data );

				} else {}

			}
		}

	}
	
	/**
	 * Toggle processing non-UTC timezones status
	 *
	 * @since 1.3.0
	 */
	public function toggle_process_non_utc_timezones_status() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {
				
				$process_non_utc_timezones_status = get_option( 'debug_log_manager_process_non_utc_timezones', 'enabled' );

				if ( $process_non_utc_timezones_status == 'disabled' ) {

			        update_option( 'debug_log_manager_process_non_utc_timezones', 'enabled', false );

					$data = array(
						'status'	=> 'enabled',
					);

					echo json_encode( $data );

				} elseif ( $process_non_utc_timezones_status == 'enabled' ) {

			        update_option( 'debug_log_manager_process_non_utc_timezones', 'disabled', false );

					$data = array(
						'status'	=> 'disabled',
					);

					echo json_encode( $data );

				} else {}

			}
		}


	}
	/**
	 * Get the processed debug log data
	 *
	 * @return string $errors_master_list The processed error log entries
	 * @since 1.2.0
	 */
	public function get_processed_entries() {

		// Paths with no trailing slash (/)
		$wp_admin_path = ABSPATH . 'wp-admin';
		$wp_includes_path = ABSPATH . 'wp-includes';
		$theme_dir_path = get_theme_root();
		$wp_plugin_dir_path = WP_PLUGIN_DIR;
		
        $debug_log_file_path = get_option( 'debug_log_manager_file_path' );
		$process_non_utc_timezones_status = get_option( 'debug_log_manager_process_non_utc_timezones', 'enabled' );

		if ( empty( $debug_log_file_path ) || ! is_file( $debug_log_file_path ) || ! is_readable( $debug_log_file_path ) ) {
			return json_encode( array() );
		}

		$log_trimmer = new Log_Trimmer();
		$log_trimmer->maybe_trim_log( $debug_log_file_path );

        // Read only the newest bounded chunk to avoid loading the entire log into memory.
        $log = $log_trimmer->read_tail_chunk( $debug_log_file_path );

		if ( false === $log || '' === $log ) {
			return json_encode( array() );
		}

        // Ignore words between square brackets,
        // e.g. [DEBUG], [INFO], [WARNING], [ERROR] may come after timestamp [29-Nov-2023 01:30:03 UTC]
        // This regex will extract DEBUG, INFO, WARNING, ERROR
        // Prevents log entry with two bracket sets e.g. [timestamp] [someinfo] Details....
        // from being returned as "No error message specified"
		$log = preg_replace( "/\\[([a-zA-Z\\s\\-]+)\\]/", '$1', $log );

		$starts_with_opening_bracket = ( '[' === substr( $log, 0, 1 ) );

        $log 	= str_replace( "[\\", "^\\", $log ); // certain error message contains the '[\' string, which will make the following split via explode() to split lines at places in the message it's not supposed to. So, we temporarily replace those with '^\'

        // "[" plus optional whitespace plus a quote must not remain a split point.
        // explode() below splits on "[", and a space before the quote was used to
        // isolate a fake JSON entry. The "^" placeholder is restored to "[" later.
        $protected_log = preg_replace( '/\[\s*"/', '^"', $log );
        if ( is_string( $protected_log ) ) {
        	$log = $protected_log;
        }

        $log 	= str_replace( ":[", ":^", $log ); // certain error message contains the ':[' string, which will make the following split via explode() to split lines at places in the message it's not supposed to. So, we temporarily replace those with '^"'

        $log = str_replace( "[internal function]", "^internal function^", $log );

        // We are splitting the log file not using PHP_EOL to preserve the stack traces for PHP Fatal Errors among other things
        $lines 	= explode("[", $log);
		unset( $log );

		if ( ! $starts_with_opening_bracket ) {
			array_shift( $lines );
		}

        $prepended_lines = array();

        // Pluck out the last 100k entries, the newest entry is last
        // To pluck out the first 100000 entries, use array_slice( $lines, 0, 100000 )
        $lines 	= array_slice( $lines, -100000 );

        foreach ( $lines as $line ) {
        	if ( ! empty( $line ) ) {
        		$timezone_strings_to_replace = array(
        			'UTC]',
					'Abidjan]',
					'Accra]',
					'Addis_Ababa]',
					'Algiers]',
					'Asmara]',
					'Bamako]',
					'Bangui]',
					'Banjul]',
					'Bissau]',
					'Blantyre]',
					'Brazzaville]',
					'Bujumbura]',
					'Cairo]',
					'Casablanca]',
					'Ceuta]',
					'Conakry]',
					'Dakar]',
					'Dar_es_Salaam]',
					'Djibouti]',
					'Douala]',
					'El_Aaiun]',
					'Freetown]',
					'Gaborone]',
					'Harare]',
					'Johannesburg]',
					'Juba]',
					'Kampala]',
					'Khartoum]',
					'Kigali]',
					'Kinshasa]',
					'Lagos]',
					'Libreville]',
					'Lome]',
					'Luanda]',
					'Lubumbashi]',
					'Lusaka]',
					'Malabo]',
					'Maputo]',
					'Maseru]',
					'Mbabane]',
					'Mogadishu]',
					'Monrovia]',
					'Nairobi]',
					'Ndjamena]',
					'Niamey]',
					'Nouakchott]',
					'Ouagadougou]',
					'Porto-Novo]',
					'Sao_Tome]',
					'Tripoli]',
					'Tunis]',
					'Windhoek]',
					'Adak]',
					'Anchorage]',
					'Anguilla]',
					'Antigua]',
					'Araguaina]',
					'Argentina/Buenos_Aires]',
					'Argentina/Catamarca]',
					'Argentina/Cordoba]',
					'Argentina/Jujuy]',
					'Argentina/La_Rioja]',
					'Argentina/Mendoza]',
					'Argentina/Rio_Gallegos]',
					'Argentina/Salta]',
					'Argentina/San_Juan]',
					'Argentina/San_Luis]',
					'Argentina/Tucuman]',
					'Argentina/Ushuaia]',
					'Aruba]',
					'Asuncion]',
					'Atikokan]',
					'Bahia]',
					'Bahia_Banderas]',
					'Barbados]',
					'Belem]',
					'Belize]',
					'Blanc-Sablon]',
					'Boa_Vista]',
					'Bogota]',
					'Boise]',
					'Cambridge_Bay]',
					'Campo_Grande]',
					'Cancun]',
					'Caracas]',
					'Cayenne]',
					'Cayman]',
					'Chicago]',
					'Chihuahua]',
					'Ciudad_Juarez]',
					'Costa_Rica]',
					'Coyhaique]',
					'Creston]',
					'Cuiaba]',
					'Curacao]',
					'Danmarkshavn]',
					'Dawson]',
					'Dawson_Creek]',
					'Denver]',
					'Detroit]',
					'Dominica]',
					'Edmonton]',
					'Eirunepe]',
					'El_Salvador]',
					'Fort_Nelson]',
					'Fortaleza]',
					'Glace_Bay]',
					'Goose_Bay]',
					'Grand_Turk]',
					'Grenada]',
					'Guadeloupe]',
					'Guatemala]',
					'Guayaquil]',
					'Guyana]',
					'Halifax]',
					'Havana]',
					'Hermosillo]',
					'Indiana/Indianapolis]',
					'Indiana/Knox]',
					'Indiana/Marengo]',
					'Indiana/Petersburg]',
					'Indiana/Tell_City]',
					'Indiana/Vevay]',
					'Indiana/Vincennes]',
					'Indiana/Winamac]',
					'Inuvik]',
					'Iqaluit]',
					'Jamaica]',
					'Juneau]',
					'Kentucky/Louisville]',
					'Kentucky/Monticello]',
					'Kralendijk]',
					'La_Paz]',
					'Lima]',
					'Los_Angeles]',
					'Lower_Princes]',
					'Maceio]',
					'Managua]',
					'Manaus]',
					'Marigot]',
					'Martinique]',
					'Matamoros]',
					'Mazatlan]',
					'Menominee]',
					'Merida]',
					'Metlakatla]',
					'Mexico_City]',
					'Miquelon]',
					'Moncton]',
					'Monterrey]',
					'Montevideo]',
					'Montserrat]',
					'Nassau]',
					'New_York]',
					'Nome]',
					'Noronha]',
					'North_Dakota/Beulah]',
					'North_Dakota/Center]',
					'North_Dakota/New_Salem]',
					'Nuuk]',
					'Ojinaga]',
					'Panama]',
					'Paramaribo]',
					'Phoenix]',
					'Port-au-Prince]',
					'Port_of_Spain]',
					'Porto_Velho]',
					'Puerto_Rico]',
					'Punta_Arenas]',
					'Rankin_Inlet]',
					'Recife]',
					'Regina]',
					'Resolute]',
					'Rio_Branco]',
					'Santarem]',
					'Santiago]',
					'Santo_Domingo]',
					'Sao_Paulo]',
					'Scoresbysund]',
					'Sitka]',
					'St_Barthelemy]',
					'St_Johns]',
					'St_Kitts]',
					'St_Lucia]',
					'St_Thomas]',
					'St_Vincent]',
					'Swift_Current]',
					'Tegucigalpa]',
					'Thule]',
					'Tijuana]',
					'Toronto]',
					'Tortola]',
					'Vancouver]',
					'Whitehorse]',
					'Winnipeg]',
					'Yakutat]',
					'Casey]',
					'Davis]',
					'DumontDUrville]',
					'Macquarie]',
					'Mawson]',
					'McMurdo]',
					'Palmer]',
					'Rothera]',
					'Syowa]',
					'Troll]',
					'Vostok]',
					'Longyearbyen]',
					'Aden]',
					'Almaty]',
					'Amman]',
					'Anadyr]',
					'Aqtau]',
					'Aqtobe]',
					'Ashgabat]',
					'Atyrau]',
					'Baghdad]',
					'Bahrain]',
					'Baku]',
					'Bangkok]',
					'Barnaul]',
					'Beirut]',
					'Bishkek]',
					'Brunei]',
					'Chita]',
					'Colombo]',
					'Damascus]',
					'Dhaka]',
					'Dili]',
					'Dubai]',
					'Dushanbe]',
					'Famagusta]',
					'Gaza]',
					'Hebron]',
					'Ho_Chi_Minh]',
					'Hong_Kong]',
					'Hovd]',
					'Irkutsk]',
					'Jakarta]',
					'Jayapura]',
					'Jerusalem]',
					'Kabul]',
					'Kamchatka]',
					'Karachi]',
					'Kathmandu]',
					'Khandyga]',
					'Kolkata]',
					'Krasnoyarsk]',
					'Kuala_Lumpur]',
					'Kuching]',
					'Kuwait]',
					'Macau]',
					'Magadan]',
					'Makassar]',
					'Manila]',
					'Muscat]',
					'Nicosia]',
					'Novokuznetsk]',
					'Novosibirsk]',
					'Omsk]',
					'Oral]',
					'Phnom_Penh]',
					'Pontianak]',
					'Pyongyang]',
					'Qatar]',
					'Qostanay]',
					'Qyzylorda]',
					'Riyadh]',
					'Sakhalin]',
					'Samarkand]',
					'Seoul]',
					'Shanghai]',
					'Singapore]',
					'Srednekolymsk]',
					'Taipei]',
					'Tashkent]',
					'Tbilisi]',
					'Tehran]',
					'Thimphu]',
					'Tokyo]',
					'Tomsk]',
					'Ulaanbaatar]',
					'Urumqi]',
					'Ust-Nera]',
					'Vientiane]',
					'Vladivostok]',
					'Yakutsk]',
					'Yangon]',
					'Yekaterinburg]',
					'Yerevan]',
					'Atlantic/Azores]',
					'Atlantic/Bermuda]',
					'Atlantic/Canary]',
					'Atlantic/Cape_Verde]',
					'Atlantic/Faroe]',
					'Atlantic/Madeira]',
					'Atlantic/Reykjavik]',
					'Atlantic/South_Georgia]',
					'Atlantic/St_Helena]',
					'Atlantic/Stanley]',
					'Australia/Adelaide]',
					'Australia/Brisbane]',
					'Australia/Broken_Hill]',
					'Australia/Darwin]',
					'Australia/Eucla]',
					'Australia/Hobart]',
					'Australia/Lindeman]',
					'Australia/Lord_Howe]',
					'Australia/Melbourne]',
					'Australia/Perth]',
					'Australia/Sydney]',
					'Amsterdam]',
					'Andorra]',
					'Astrakhan]',
					'Athens]',
					'Belgrade]',
					'Berlin]',
					'Bratislava]',
					'Brussels]',
					'Bucharest]',
					'Budapest]',
					'Busingen]',
					'Chisinau]',
					'Copenhagen]',
					'Dublin]',
					'Gibraltar]',
					'Guernsey]',
					'Helsinki]',
					'Isle_of_Man]',
					'Istanbul]',
					'Jersey]',
					'Kaliningrad]',
					'Kirov]',
					'Kyiv]',
					'Lisbon]',
					'Ljubljana]',
					'London]',
					'Luxembourg]',
					'Madrid]',
					'Malta]',
					'Mariehamn]',
					'Minsk]',
					'Monaco]',
					'Moscow]',
					'Oslo]',
					'Paris]',
					'Podgorica]',
					'Prague]',
					'Riga]',
					'Rome]',
					'Samara]',
					'San_Marino]',
					'Sarajevo]',
					'Saratov]',
					'Simferopol]',
					'Skopje]',
					'Sofia]',
					'Stockholm]',
					'Tallinn]',
					'Tirane]',
					'Ulyanovsk]',
					'Vaduz]',
					'Vatican]',
					'Vienna]',
					'Vilnius]',
					'Volgograd]',
					'Warsaw]',
					'Zagreb]',
					'Zurich]',
					'Antananarivo]',
					'Chagos]',
					'Christmas]',
					'Cocos]',
					'Comoro]',
					'Kerguelen]',
					'Mahe]',
					'Maldives]',
					'Mauritius]',
					'Mayotte]',
					'Reunion]',
					'Apia]',
					'Auckland]',
					'Bougainville]',
					'Chatham]',
					'Chuuk]',
					'Easter]',
					'Efate]',
					'Fakaofo]',
					'Fiji]',
					'Funafuti]',
					'Galapagos]',
					'Gambier]',
					'Guadalcanal]',
					'Guam]',
					'Honolulu]',
					'Kanton]',
					'Kiritimati]',
					'Kosrae]',
					'Kwajalein]',
					'Majuro]',
					'Marquesas]',
					'Midway]',
					'Nauru]',
					'Niue]',
					'Norfolk]',
					'Noumea]',
					'Pago_Pago]',
					'Palau]',
					'Pitcairn]',
					'Pohnpei]',
					'Port_Moresby]',
					'Rarotonga]',
					'Saipan]',
					'Tahiti]',
					'Tarawa]',
					'Tongatapu]',
					'Wake]',
					'Wallis]',
        		);
        		$timezone_replacement_strings = array(
        			'UTC]@@@',
					'Abidjan]@@@',
					'Accra]@@@',
					'Addis_Ababa]@@@',
					'Algiers]@@@',
					'Asmara]@@@',
					'Bamako]@@@',
					'Bangui]@@@',
					'Banjul]@@@',
					'Bissau]@@@',
					'Blantyre]@@@',
					'Brazzaville]@@@',
					'Bujumbura]@@@',
					'Cairo]@@@',
					'Casablanca]@@@',
					'Ceuta]@@@',
					'Conakry]@@@',
					'Dakar]@@@',
					'Dar_es_Salaam]@@@',
					'Djibouti]@@@',
					'Douala]@@@',
					'El_Aaiun]@@@',
					'Freetown]@@@',
					'Gaborone]@@@',
					'Harare]@@@',
					'Johannesburg]@@@',
					'Juba]@@@',
					'Kampala]@@@',
					'Khartoum]@@@',
					'Kigali]@@@',
					'Kinshasa]@@@',
					'Lagos]@@@',
					'Libreville]@@@',
					'Lome]@@@',
					'Luanda]@@@',
					'Lubumbashi]@@@',
					'Lusaka]@@@',
					'Malabo]@@@',
					'Maputo]@@@',
					'Maseru]@@@',
					'Mbabane]@@@',
					'Mogadishu]@@@',
					'Monrovia]@@@',
					'Nairobi]@@@',
					'Ndjamena]@@@',
					'Niamey]@@@',
					'Nouakchott]@@@',
					'Ouagadougou]@@@',
					'Porto-Novo]@@@',
					'Sao_Tome]@@@',
					'Tripoli]@@@',
					'Tunis]@@@',
					'Windhoek]@@@',
					'Adak]@@@',
					'Anchorage]@@@',
					'Anguilla]@@@',
					'Antigua]@@@',
					'Araguaina]@@@',
					'Argentina/Buenos_Aires]@@@',
					'Argentina/Catamarca]@@@',
					'Argentina/Cordoba]@@@',
					'Argentina/Jujuy]@@@',
					'Argentina/La_Rioja]@@@',
					'Argentina/Mendoza]@@@',
					'Argentina/Rio_Gallegos]@@@',
					'Argentina/Salta]@@@',
					'Argentina/San_Juan]@@@',
					'Argentina/San_Luis]@@@',
					'Argentina/Tucuman]@@@',
					'Argentina/Ushuaia]@@@',
					'Aruba]@@@',
					'Asuncion]@@@',
					'Atikokan]@@@',
					'Bahia]@@@',
					'Bahia_Banderas]@@@',
					'Barbados]@@@',
					'Belem]@@@',
					'Belize]@@@',
					'Blanc-Sablon]@@@',
					'Boa_Vista]@@@',
					'Bogota]@@@',
					'Boise]@@@',
					'Cambridge_Bay]@@@',
					'Campo_Grande]@@@',
					'Cancun]@@@',
					'Caracas]@@@',
					'Cayenne]@@@',
					'Cayman]@@@',
					'Chicago]@@@',
					'Chihuahua]@@@',
					'Ciudad_Juarez]@@@',
					'Costa_Rica]@@@',
					'Coyhaique]@@@',
					'Creston]@@@',
					'Cuiaba]@@@',
					'Curacao]@@@',
					'Danmarkshavn]@@@',
					'Dawson]@@@',
					'Dawson_Creek]@@@',
					'Denver]@@@',
					'Detroit]@@@',
					'Dominica]@@@',
					'Edmonton]@@@',
					'Eirunepe]@@@',
					'El_Salvador]@@@',
					'Fort_Nelson]@@@',
					'Fortaleza]@@@',
					'Glace_Bay]@@@',
					'Goose_Bay]@@@',
					'Grand_Turk]@@@',
					'Grenada]@@@',
					'Guadeloupe]@@@',
					'Guatemala]@@@',
					'Guayaquil]@@@',
					'Guyana]@@@',
					'Halifax]@@@',
					'Havana]@@@',
					'Hermosillo]@@@',
					'Indiana/Indianapolis]@@@',
					'Indiana/Knox]@@@',
					'Indiana/Marengo]@@@',
					'Indiana/Petersburg]@@@',
					'Indiana/Tell_City]@@@',
					'Indiana/Vevay]@@@',
					'Indiana/Vincennes]@@@',
					'Indiana/Winamac]@@@',
					'Inuvik]@@@',
					'Iqaluit]@@@',
					'Jamaica]@@@',
					'Juneau]@@@',
					'Kentucky/Louisville]@@@',
					'Kentucky/Monticello]@@@',
					'Kralendijk]@@@',
					'La_Paz]@@@',
					'Lima]@@@',
					'Los_Angeles]@@@',
					'Lower_Princes]@@@',
					'Maceio]@@@',
					'Managua]@@@',
					'Manaus]@@@',
					'Marigot]@@@',
					'Martinique]@@@',
					'Matamoros]@@@',
					'Mazatlan]@@@',
					'Menominee]@@@',
					'Merida]@@@',
					'Metlakatla]@@@',
					'Mexico_City]@@@',
					'Miquelon]@@@',
					'Moncton]@@@',
					'Monterrey]@@@',
					'Montevideo]@@@',
					'Montserrat]@@@',
					'Nassau]@@@',
					'New_York]@@@',
					'Nome]@@@',
					'Noronha]@@@',
					'North_Dakota/Beulah]@@@',
					'North_Dakota/Center]@@@',
					'North_Dakota/New_Salem]@@@',
					'Nuuk]@@@',
					'Ojinaga]@@@',
					'Panama]@@@',
					'Paramaribo]@@@',
					'Phoenix]@@@',
					'Port-au-Prince]@@@',
					'Port_of_Spain]@@@',
					'Porto_Velho]@@@',
					'Puerto_Rico]@@@',
					'Punta_Arenas]@@@',
					'Rankin_Inlet]@@@',
					'Recife]@@@',
					'Regina]@@@',
					'Resolute]@@@',
					'Rio_Branco]@@@',
					'Santarem]@@@',
					'Santiago]@@@',
					'Santo_Domingo]@@@',
					'Sao_Paulo]@@@',
					'Scoresbysund]@@@',
					'Sitka]@@@',
					'St_Barthelemy]@@@',
					'St_Johns]@@@',
					'St_Kitts]@@@',
					'St_Lucia]@@@',
					'St_Thomas]@@@',
					'St_Vincent]@@@',
					'Swift_Current]@@@',
					'Tegucigalpa]@@@',
					'Thule]@@@',
					'Tijuana]@@@',
					'Toronto]@@@',
					'Tortola]@@@',
					'Vancouver]@@@',
					'Whitehorse]@@@',
					'Winnipeg]@@@',
					'Yakutat]@@@',
					'Casey]@@@',
					'Davis]@@@',
					'DumontDUrville]@@@',
					'Macquarie]@@@',
					'Mawson]@@@',
					'McMurdo]@@@',
					'Palmer]@@@',
					'Rothera]@@@',
					'Syowa]@@@',
					'Troll]@@@',
					'Vostok]@@@',
					'Longyearbyen]@@@',
					'Aden]@@@',
					'Almaty]@@@',
					'Amman]@@@',
					'Anadyr]@@@',
					'Aqtau]@@@',
					'Aqtobe]@@@',
					'Ashgabat]@@@',
					'Atyrau]@@@',
					'Baghdad]@@@',
					'Bahrain]@@@',
					'Baku]@@@',
					'Bangkok]@@@',
					'Barnaul]@@@',
					'Beirut]@@@',
					'Bishkek]@@@',
					'Brunei]@@@',
					'Chita]@@@',
					'Colombo]@@@',
					'Damascus]@@@',
					'Dhaka]@@@',
					'Dili]@@@',
					'Dubai]@@@',
					'Dushanbe]@@@',
					'Famagusta]@@@',
					'Gaza]@@@',
					'Hebron]@@@',
					'Ho_Chi_Minh]@@@',
					'Hong_Kong]@@@',
					'Hovd]@@@',
					'Irkutsk]@@@',
					'Jakarta]@@@',
					'Jayapura]@@@',
					'Jerusalem]@@@',
					'Kabul]@@@',
					'Kamchatka]@@@',
					'Karachi]@@@',
					'Kathmandu]@@@',
					'Khandyga]@@@',
					'Kolkata]@@@',
					'Krasnoyarsk]@@@',
					'Kuala_Lumpur]@@@',
					'Kuching]@@@',
					'Kuwait]@@@',
					'Macau]@@@',
					'Magadan]@@@',
					'Makassar]@@@',
					'Manila]@@@',
					'Muscat]@@@',
					'Nicosia]@@@',
					'Novokuznetsk]@@@',
					'Novosibirsk]@@@',
					'Omsk]@@@',
					'Oral]@@@',
					'Phnom_Penh]@@@',
					'Pontianak]@@@',
					'Pyongyang]@@@',
					'Qatar]@@@',
					'Qostanay]@@@',
					'Qyzylorda]@@@',
					'Riyadh]@@@',
					'Sakhalin]@@@',
					'Samarkand]@@@',
					'Seoul]@@@',
					'Shanghai]@@@',
					'Singapore]@@@',
					'Srednekolymsk]@@@',
					'Taipei]@@@',
					'Tashkent]@@@',
					'Tbilisi]@@@',
					'Tehran]@@@',
					'Thimphu]@@@',
					'Tokyo]@@@',
					'Tomsk]@@@',
					'Ulaanbaatar]@@@',
					'Urumqi]@@@',
					'Ust-Nera]@@@',
					'Vientiane]@@@',
					'Vladivostok]@@@',
					'Yakutsk]@@@',
					'Yangon]@@@',
					'Yekaterinburg]@@@',
					'Yerevan]@@@',
					'Atlantic/Azores]@@@',
					'Atlantic/Bermuda]@@@',
					'Atlantic/Canary]@@@',
					'Atlantic/Cape_Verde]@@@',
					'Atlantic/Faroe]@@@',
					'Atlantic/Madeira]@@@',
					'Atlantic/Reykjavik]@@@',
					'Atlantic/South_Georgia]@@@',
					'Atlantic/St_Helena]@@@',
					'Atlantic/Stanley]@@@',
					'Australia/Adelaide]@@@',
					'Australia/Brisbane]@@@',
					'Australia/Broken_Hill]@@@',
					'Australia/Darwin]@@@',
					'Australia/Eucla]@@@',
					'Australia/Hobart]@@@',
					'Australia/Lindeman]@@@',
					'Australia/Lord_Howe]@@@',
					'Australia/Melbourne]@@@',
					'Australia/Perth]@@@',
					'Australia/Sydney]@@@',
					'Amsterdam]@@@',
					'Andorra]@@@',
					'Astrakhan]@@@',
					'Athens]@@@',
					'Belgrade]@@@',
					'Berlin]@@@',
					'Bratislava]@@@',
					'Brussels]@@@',
					'Bucharest]@@@',
					'Budapest]@@@',
					'Busingen]@@@',
					'Chisinau]@@@',
					'Copenhagen]@@@',
					'Dublin]@@@',
					'Gibraltar]@@@',
					'Guernsey]@@@',
					'Helsinki]@@@',
					'Isle_of_Man]@@@',
					'Istanbul]@@@',
					'Jersey]@@@',
					'Kaliningrad]@@@',
					'Kirov]@@@',
					'Kyiv]@@@',
					'Lisbon]@@@',
					'Ljubljana]@@@',
					'London]@@@',
					'Luxembourg]@@@',
					'Madrid]@@@',
					'Malta]@@@',
					'Mariehamn]@@@',
					'Minsk]@@@',
					'Monaco]@@@',
					'Moscow]@@@',
					'Oslo]@@@',
					'Paris]@@@',
					'Podgorica]@@@',
					'Prague]@@@',
					'Riga]@@@',
					'Rome]@@@',
					'Samara]@@@',
					'San_Marino]@@@',
					'Sarajevo]@@@',
					'Saratov]@@@',
					'Simferopol]@@@',
					'Skopje]@@@',
					'Sofia]@@@',
					'Stockholm]@@@',
					'Tallinn]@@@',
					'Tirane]@@@',
					'Ulyanovsk]@@@',
					'Vaduz]@@@',
					'Vatican]@@@',
					'Vienna]@@@',
					'Vilnius]@@@',
					'Volgograd]@@@',
					'Warsaw]@@@',
					'Zagreb]@@@',
					'Zurich]@@@',
					'Antananarivo]@@@',
					'Chagos]@@@',
					'Christmas]@@@',
					'Cocos]@@@',
					'Comoro]@@@',
					'Kerguelen]@@@',
					'Mahe]@@@',
					'Maldives]@@@',
					'Mauritius]@@@',
					'Mayotte]@@@',
					'Reunion]@@@',
					'Apia]@@@',
					'Auckland]@@@',
					'Bougainville]@@@',
					'Chatham]@@@',
					'Chuuk]@@@',
					'Easter]@@@',
					'Efate]@@@',
					'Fakaofo]@@@',
					'Fiji]@@@',
					'Funafuti]@@@',
					'Galapagos]@@@',
					'Gambier]@@@',
					'Guadalcanal]@@@',
					'Guam]@@@',
					'Honolulu]@@@',
					'Kanton]@@@',
					'Kiritimati]@@@',
					'Kosrae]@@@',
					'Kwajalein]@@@',
					'Majuro]@@@',
					'Marquesas]@@@',
					'Midway]@@@',
					'Nauru]@@@',
					'Niue]@@@',
					'Norfolk]@@@',
					'Noumea]@@@',
					'Pago_Pago]@@@',
					'Palau]@@@',
					'Pitcairn]@@@',
					'Pohnpei]@@@',
					'Port_Moresby]@@@',
					'Rarotonga]@@@',
					'Saipan]@@@',
					'Tahiti]@@@',
					'Tarawa]@@@',
					'Tongatapu]@@@',
					'Wake]@@@',
					'Wallis]@@@',
        		);
				if ( 'enabled' == $process_non_utc_timezones_status ) {
	        		$line 		= str_replace( $timezone_strings_to_replace, $timezone_replacement_strings, $line ); // add '@@@' as marker/separator after time stamp
				} else {
	        		$line 		= str_replace( 'UTC]', 'UTC]@@@', $line ); // add '@@@' as marker/separator after time stamp
				}

        		$line 			= str_replace( "^\\", "[\\", $line ); // reverse the temporary replacement of '[\' with '^\'
        		$line 			= str_replace( "^\"", "[\"", $line ); // reverse the temporary replacement of '["' with '^"'
        		$line 			= str_replace( ":^", ":[", $line ); // reverse the temporary replacement of '[]' with '$#'
        		$line 			= str_replace( "^internal function^", "[internal function]", $line );

        		// Log content is plain text, not HTML. Escape it here, before any
        		// markup of our own is added, so nothing in the log can become a tag.
        		// wp_kses() would rebuild a tag written as "< a ...>" (whitespace
        		// after "<"). One entity layer is decoded first, so text that was
        		// entity-encoded when it was written (e.g. "&lt;" from
        		// sanitize_text_field()) displays as "<". The result is then escaped
        		// in full, so the decode cannot produce markup. ENT_HTML5 encodes "'"
        		// as "&apos;", which has no "#" for the stack trace split below to
        		// break apart. ENT_SUBSTITUTE keeps a line with invalid UTF-8
        		// instead of returning an empty string.
        		$line 			= html_entity_decode( $line, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        		$line 			= htmlspecialchars( $line, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );

        		$line 			= str_replace( "Stack trace:", "<hr />Stack trace:", $line ); // add line break for stack trace section
				if ( strpos( $line, 'PHP Fatal' ) !== false ) {
	        		$line 		= str_replace( "#", "<hr />#", $line ); // add line break on PHP Fatal error's stack trace lines
	        	}
        		$line 			= str_replace( "Argument <hr />#", "Argument #", $line ); // remove hr on certain error message
        		$line 			= str_replace( "parameter <hr />#", "parameter #", $line ); // remove hr on certain error message
        		$line 			= str_replace( "the <hr />#", "the #", $line ); // remove hr on certain error message
	        	$prepended_line 	= '[' . $line; // Put back the missing '[' after explode operation
	        	$prepended_lines[] 	= $prepended_line;
        	}
        }

        // Reverse the order of the entries, so the newest entry is first
        $latest_lines 	= array_reverse( $prepended_lines );

        // Will hold error details types
        $errors_master_list = array();

		foreach( $latest_lines as $line ) {
			// $line was escaped above. Do not run it through wp_kses here: kses
			// treats "< a" as a tag and would turn log text back into markup.

			if ( false !== strpos( $line, '@@@' ) ) {
				$line = explode("@@@ ", trim( $line ) ); // split the line using the '@@@' marker/separator defined earlier. '@@@' will be deleted by explode().
			}

			if ( is_array( $line ) && isset( $line[0] ) ) {
				$timestamp = str_replace( [ "[", "]" ], "", $line[0] );
			} else {
				$timestamp = '';
			}

			$wp_version = get_bloginfo( 'version' );

			// Initialize error-related variables
			$error = '';
			$error_source = '';
			$error_source_key = '';
			$error_file = '';
			$error_file_path = '';
			$error_file_line = '';
			$error_file_directory = '';
			$error_source_plugin_path_file = '';
			$error_source_plugin_name = '';
			$error_source_plugin_uri = '';
			$error_source_theme_dir = '';
			$error_source_theme_name = '';
			$error_source_theme_uri = '';

			if ( is_array( $line ) && isset( $line[1] ) ) {
				$error = $line[1];

				// Check if there is a file path to pluck out of the error line
				if ( false !== strpos( $error, ABSPATH ) ) {

					// Separata file path and error line from error message

					// Handling for PHP Fatal errors with stack trace included
					if ( false !== strpos( $error, 'Stack trace:' ) ) {
						$error_parts = explode( 'Stack trace:', $error );
						$error_message = str_replace( '<hr />', '', $error_parts[0] );
						if ( isset( $error_parts[1] ) ) {
							$error_stack_trace = ' ' . $error_parts[1];
						}

						$error_message_parts = explode( ' in /', $error_message );

						// Reconstruct the error details without error file path and line info
						$error = $error_message_parts[0] . '<hr />Stack trace:' . $error_stack_trace;
						// Shorten the file path in the error details
						$error = str_replace( ABSPATH, '/', $error );
						if ( isset( $error_message_parts[1] ) ) {
							$error_file = '/' . $error_message_parts[1];
							$error_file_info = explode ( ':', $error_file );
							$error_file_path = $error_file_info[0];
							if ( array_key_exists('1', $error_file_info) ) {
								$error_file_line = $error_file_info[1];
							}
						}
					} else {
						$error_message_parts = explode( ' in /', $error );

						$error = $error_message_parts[0];
						if ( isset( $error_message_parts[1] ) ) {
							$error_file = '/' . $error_message_parts[1];

							$error_file_info = explode ( ' on line ', $error_file );
							$error_file_path = $error_file_info[0];
							if ( array_key_exists('1', $error_file_info) ) {
								$error_file_line = $error_file_info[1];
							}
						}
					}

					// Define whether source of error is WP Core, Theme, Plugin or Other

					if ( ( false !== strpos( $error_file_path, $wp_admin_path ) ) ||
						   ( false !== strpos( $error_file_path, $wp_includes_path ) ) ) {
						$error_source_key = 'core';
						$error_source = __( 'WordPress core', 'debug-log-manager' );
						$error_file_path_for_url = str_replace( ABSPATH, '', $error_file_path );
						$error_file_path = str_replace( array( $wp_admin_path, $wp_includes_path ), '', $error_file_path ); // e.g. /post.php
						$error_file_path_final = str_replace( ABSPATH, '/', $wp_admin_path ) . str_replace( array( $wp_admin_path, $wp_includes_path ), '/', $error_file_path ); // e.g. /post.php
					} elseif ( ( false !== strpos( $error_file_path, $theme_dir_path ) ) ) {
						$error_source_key = 'theme';
						$error_source = __( 'Theme', 'debug-log-manager' );
						$error_file_path = str_replace( $theme_dir_path, '', $error_file_path ); // e.g. /twentytwentyfive/functions.php
						$error_file_path_final = str_replace( ABSPATH, '/', $theme_dir_path ) . str_replace( $theme_dir_path, '', $error_file_path ); // e.g. /wp-content/themes/twentytwentyfive/functions.php
					} elseif ( ( false !== strpos( $error_file_path, $wp_plugin_dir_path ) ) ) {
						$error_source_key = 'plugin';
						$error_source = __( 'Plugin', 'debug-log-manager' );
						$error_file_path = str_replace( $wp_plugin_dir_path, '', $error_file_path ); // e.g. /debug-log-manager/bootstrap.php
						$error_file_path_final = str_replace( ABSPATH, '/', $wp_plugin_dir_path ) . str_replace( $wp_plugin_dir_path, '', $error_file_path ); // e.g. /wp-content/plugins/debug-log-manager/bootstrap.php
					} else {
						$error_source_key = '';
						$error_source = '';
						$error_file_path = '';
						$error_file_path_final = '';
					}

					// Get plugin/theme directory slug of error file when error source is plugin or theme.

					if ( in_array( $error_source_key, array( 'plugin', 'theme' ), true ) && ! empty( $error_file_path ) ) {
						$relative_path = ltrim( $error_file_path, '/' );
						$error_file_directory = strtok( $relative_path, '/' );
					}

					// Get plugin name.

					if ( 'plugin' === $error_source_key && ! empty( $error_file_directory ) ) {
						$plugins = get_plugins();
						foreach ( $plugins as $plugin_path_file => $plugin_info ) {
							if ( 0 === strpos( $plugin_path_file, $error_file_directory . '/' ) || $plugin_path_file === $error_file_directory . '.php' ) {
								$error_source_plugin_path_file = $plugin_path_file;
								$error_source_plugin_name = $plugin_info['Name'];
								$error_source_plugin_uri = $plugin_info['PluginURI'];
								break;
							}
						}
						if ( empty( $error_source_plugin_name ) ) {
							$error_source_plugin_name = $error_file_directory;
						}
					}

					// Get theme name.

					if ( 'theme' === $error_source_key && ! empty( $error_file_directory ) ) {
						$theme = wp_get_theme( $error_file_directory );
						if ( $theme->exists() ) {
							$error_source_theme_dir = $error_file_directory;
							$error_source_theme_name = $theme->get( 'Name' );
							$error_source_theme_uri = $theme->get( 'ThemeURI' );
						} else {
							$error_source_theme_dir = $error_file_directory;
							$error_source_theme_name = $error_file_directory;
						}
					}

				}

			} else {

				// $error = __( 'No error message specified...', 'debug-log-manager' );
				$error = $line; // Raw log entry
	
			}
			
			// Stopgap measure to prevent fatal error in strpos() beneath, which expects $error to be a string
			if ( is_array( $error ) ) {
				$error = maybe_serialize( $error );
			}
			
			if ( false !== strpos( $error, '[DLM JS]' ) ) {
				$error_type 	= __( 'JavaScript', 'debug-log-manager' );
				$error_details 	= str_replace( '[DLM JS] ', '', $error );
			} elseif ( false !== strpos( $error, 'JavaScript Error' ) ) {
				$error_type 	= __( 'JavaScript', 'debug-log-manager' );
				$error_details 	= str_replace( 'JavaScript Error: ', '', $error );
			} elseif ( ( false !== strpos( $error, 'PHP Fatal' ) ) 
				|| ( false !== strpos( $error, 'FATAL' ) ) 
				|| ( false !== strpos( $error, 'E_ERROR' ) ) ) 
			{
				$error_type 	= __( 'PHP Fatal', 'debug-log-manager' );
				$error_details 	= str_replace( "PHP Fatal error: ", "", $error );
				$error_details 	= str_replace( "PHP Fatal: ", "", $error_details );
				$error_details 	= str_replace( "FATAL ", "", $error_details );
				$error_details 	= str_replace( "E_ERROR: ", "", $error_details );
			} elseif ( ( false !== strpos( $error, 'PHP Warning' ) ) 
				|| ( false !== strpos( $error, 'E_WARNING' ) ) )
			{
				$error_type 	= __( 'PHP Warning', 'debug-log-manager' );
				$error_details 	= str_replace( "PHP Warning: ", "", $error );
				$error_details 	= str_replace( "E_WARNING: ", "", $error_details );
			} elseif ( ( false !== strpos( $error, 'PHP Notice' ) ) 
				|| ( false !== strpos( $error, 'E_NOTICE' ) ) )
			{
				$error_type 	= __( 'PHP Notice', 'debug-log-manager' );
				$error_details 	= str_replace( "PHP Notice: ", "", $error );
				$error_details 	= str_replace( "E_NOTICE: ", "", $error_details );
			} elseif ( false !== strpos( $error, 'PHP Deprecated' ) ) {
				$error_type 	= __( 'PHP Deprecated', 'debug-log-manager' );
				$error_details 	= str_replace( "PHP Deprecated: ", "", $error );
			} elseif ( ( false !== strpos( $error, 'PHP Parse' ) ) 
				|| ( false !== strpos( $error, 'E_PARSE' ) ) )
			{
				$error_type 	= __( 'PHP Parse', 'debug-log-manager' );
				$error_details 	= str_replace( "PHP Parse error: ", "", $error );
				$error_details 	= str_replace( "E_PARSE: ", "", $error_details );
			} elseif ( false !== strpos( $error, 'EXCEPTION:' ) ) {
				$error_type 	= __( 'PHP Exception', 'debug-log-manager' );
				$error_details 	= str_replace( "EXCEPTION: ", "", $error );
			} elseif ( false !== strpos( $error, 'WordPress database error' ) ) {
				$error_type 	= __( 'Database', 'debug-log-manager' );
				$error_details 	= str_replace( "WordPress database error ", "", $error );
			} else {
				$error_type 	= __( 'Other', 'debug-log-manager' );
				$error_details 	= $error;
				// The line is HTML-escaped at this point. Check the original text for JSON.
				$raw_error_details = htmlspecialchars_decode( $error_details, ENT_QUOTES | ENT_HTML5 );
				if ( $this->is_json( $raw_error_details ) ) {
					// For JSON string in error message, originally added via error_log( json_encode( $variable ) )
					// This will output said JSON string as well-formated array in the log entries table.
					// Escape the dump. Decoded JSON is log text, not trusted HTML.
					$error_details = '<pre>' . esc_html( print_r( json_decode( $raw_error_details, true ), true ) ) . '</pre>';
				}
			}

			// Append error source, file path and line number info to error details. If core plugin/theme editor is not disabled, link file path to the editor view.

			if ( ! empty( $error_source_key ) ) {
				// Plugin and theme header values are output as HTML below. Escape them too.
				$error_source             = esc_html( $error_source );
				$error_source_plugin_name = esc_html( $error_source_plugin_name );
				$error_source_theme_name  = esc_html( $error_source_theme_name );

				if ( 'core' === $error_source_key ) {
					$file_viewer_url = 'https://github.com/WordPress/wordpress-develop/blob/' . $wp_version . '/src/' . $error_file_path_for_url . '#L' . $error_file_line;
					$error_details = '<span class="error-details">' . $error_details . '</span><hr />' . $error_source . '<br />' . __( 'File', 'debug-log-manager' ) . ': <a href="' . esc_url( $file_viewer_url ) . '" target="_blank" class="error-source-link">' . $error_file_path_final . '<span class="dashicons dashicons-visibility offset-down"></span></a><br />' . __( 'Line', 'debug-log-manager' ) . ': ' . $error_file_line;
				} elseif ( 'theme' === $error_source_key ) {
					if ( ! empty( $error_source_theme_uri ) ) {
						$theme_source_name = '<a href="' . esc_url( $error_source_theme_uri ) . '" target="_blank" class="error-source-link">' . $error_source_theme_name . '<span class="dashicons dashicons-external offset-up"></span></a>';
					} else {
						$theme_source_name = $error_source_theme_name;
					}
					if ( ! defined( 'DISALLOW_FILE_EDIT' ) || ( false === constant( 'DISALLOW_FILE_EDIT' ) ) ) {
						if ( ! empty( $error_source_theme_dir ) ) {
							$file_viewer_url = get_admin_url() . 'theme-editor.php?file=' . urlencode( str_replace( '/' . $error_source_theme_dir . '/', '', $error_file_path ) ) . '&theme=' . $error_source_theme_dir;
							$file_line = __( 'File', 'debug-log-manager' ) . ': <a href="' . esc_url( $file_viewer_url ) . '" target="_blank" class="error-source-link">' . $error_file_path_final . '<span class="dashicons dashicons-visibility offset-down"></span></a>';
						} else {
							$file_line = __( 'File', 'debug-log-manager' ) . ': ' . $error_file_path_final;
						}
						$error_details = '<span class="error-details">' . $error_details . '</span><hr />' . $error_source . ': ' . $theme_source_name . '<br />' . $file_line . '<br />' . __( 'Line', 'debug-log-manager' ) . ': ' . $error_file_line;
					}
					if ( defined( 'DISALLOW_FILE_EDIT' ) && ( true === constant( 'DISALLOW_FILE_EDIT' ) ) ) {
						$error_details = '<span class="error-details">' . $error_details . '</span><hr />' . $error_source . ': ' . $theme_source_name . '<br />' . __( 'File', 'debug-log-manager' ) . ': ' . $error_file_path_final . '<br />' . __( 'Line', 'debug-log-manager' ) . ': ' . $error_file_line;
					}
				} elseif ( 'plugin' === $error_source_key ) {
					if ( ! empty( $error_source_plugin_uri ) ) {
						$plugin_source_name = '<a href="' . esc_url( $error_source_plugin_uri ) . '" target="_blank" class="error-source-link">' . $error_source_plugin_name . '<span class="dashicons dashicons-external offset-up"></span></a>';
					} else {
						$plugin_source_name = $error_source_plugin_name;
					}
					if ( ! defined( 'DISALLOW_FILE_EDIT' ) || ( false === constant( 'DISALLOW_FILE_EDIT' ) ) ) {
						if ( ! empty( $error_source_plugin_path_file ) ) {
							$file_viewer_url = get_admin_url() . 'plugin-editor.php?file=' . urlencode( substr( $error_file_path, 1 ) ) . '&plugin=' . urlencode( $error_source_plugin_path_file );
							$file_line = __( 'File', 'debug-log-manager' ) . ': <a href="' . esc_url( $file_viewer_url ) . '" target="_blank" class="error-source-link">' . $error_file_path_final . '<span class="dashicons dashicons-visibility offset-down"></span></a>';
						} else {
							$file_line = __( 'File', 'debug-log-manager' ) . ': ' . $error_file_path_final;
						}
						$error_details = '<span class="error-details">' . $error_details . '</span><hr />' . $error_source . ': ' . $plugin_source_name . '<br />' . $file_line . '<br />' . __( 'Line', 'debug-log-manager' ) . ': ' . $error_file_line;
					}
					if ( defined( 'DISALLOW_FILE_EDIT' ) && ( true === constant( 'DISALLOW_FILE_EDIT' ) ) ) {
						$error_details = '<span class="error-details">' . $error_details . '</span><hr />' . $error_source . ': ' . $plugin_source_name . '<br />' . __( 'File', 'debug-log-manager' ) . ': ' . $error_file_path_final . '<br />' . __( 'Line', 'debug-log-manager' ) . ': ' . $error_file_line;
					}
				}
			}

			// https://www.php.net/manual/en/function.array-search.php#120784
			if ( array_search( trim( $error_details ), array_column( $errors_master_list, 'details' ) ) === false ) {

				$errors_master_list[] = array(
					'type'			=> $error_type,
					'details'		=> trim( $error_details ),
					'occurrences'	=> array( $timestamp ),
				);

			} else {

				$error_position = array_search( trim( $error_details ), array_column( $errors_master_list, 'details' ) ); // integer

				array_push( $errors_master_list[$error_position]['occurrences'], $timestamp );

			}

		}

		return json_encode( $errors_master_list );

	}

	/**
	 * Get the latest entries for auto-refresh feature
	 *
	 * @since 1.0.0
	 */
	public function get_latest_entries() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {

			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {
				
				$errors_master_list = json_decode( $this->get_processed_entries(), true );

				$n = 1;
				$entries = array();

				foreach ( $errors_master_list as $error ) {

					if ( function_exists( 'wp_date' ) ) {
						$localized_timestamp 	= wp_date( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) ); // last occurrence
					} else {
						$localized_timestamp 	= date_i18n( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) );
					}

					$occurrence_count 		= count( $error['occurrences'] );

					$entry = array( 
							$n, 
							$error['type'], 
							wp_kses_post( $error['details'] ), 
							$localized_timestamp . '<br /><span class="dlm-faint">(' . sprintf( _n( '%s occurrence logged', '%s occurrences logged', $occurrence_count, 'debug-log-manager' ), number_format_i18n( $occurrence_count ) ) . ')<span>',
					);

					$entries[] = $entry;

					$n++;

				}

				$data = array(
					'entries'	=> $entries,
				);

			}

		} else {
			
			$data = array();
			
		}

		echo json_encode( $data );

	}

	/**
	 * Get debug log in data table format
	 *
	 * @since 1.0.0
	 */
	public function get_entries_datatable() {

		?>
		<div>
			<select id="errorTypeFilter" class="dlm-error-type-filter">
				<option value=""><?php esc_html_e( 'All Types', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'PHP Fatal', 'debug-log-manager' ); ?>"><?php esc_html_e( 'PHP Fatal', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'PHP Warning', 'debug-log-manager' ); ?>"><?php esc_html_e( 'PHP Warning', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'PHP Notice', 'debug-log-manager' ); ?>"><?php esc_html_e( 'PHP Notice', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'PHP Deprecated', 'debug-log-manager' ); ?>"><?php esc_html_e( 'PHP Deprecated', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'PHP Parse', 'debug-log-manager' ); ?>"><?php esc_html_e( 'PHP Parse', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'PHP Exception', 'debug-log-manager' ); ?>"><?php esc_html_e( 'PHP Exception', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'Database', 'debug-log-manager' ); ?>"><?php esc_html_e( 'Database', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'JavaScript', 'debug-log-manager' ); ?>"><?php esc_html_e( 'JavaScript', 'debug-log-manager' ); ?></option>
				<option value="<?php esc_attr_e( 'Other', 'debug-log-manager' ); ?>"><?php esc_html_e( 'Other', 'debug-log-manager' ); ?></option>				
			</select>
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

		$errors_master_list = json_decode( $this->get_processed_entries(), true );

		$n = 1;

		foreach ( $errors_master_list as $error ) {

			if ( function_exists( 'wp_date' ) ) {
				$localized_timestamp 	= wp_date( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) ); // last occurrence
			} else {
				$localized_timestamp 	= date_i18n( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) );
			}

			$occurrence_count 		= count( $error['occurrences'] );
			?>

			<tr>
				<td class="dlm-entry-no"><?php echo esc_html( $n ); ?></td>
				<td class="dlm-entry-type"><?php echo esc_html( $error['type'] ); ?></td>
				<td class="dlm-entry-details"><?php echo wp_kses( $error['details'], 'post' ); ?></td>
				<td class="dlm-entry-datetime"><?php echo esc_html( $localized_timestamp ); ?><br /><span class="dlm-faint">(<?php printf( esc_html( _n( '%s occurrence logged', '%s occurrences logged', $occurrence_count, 'debug-log-manager' ) ), esc_html( number_format_i18n( $occurrence_count ) ) ); ?>)<span></td>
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

		$errors_master_list = json_decode( $this->get_processed_entries(), true );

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

			if ( $n <= $entries_to_show ) {

				if ( function_exists( 'wp_date' ) ) {
					$localized_timestamp 	= wp_date( 'M j, Y, H:i:s', strtotime( $error['occurrences'][0] ) ); // last occurrence
				} else {
					$localized_timestamp 	= date_i18n( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) );
				}

				$occurrence_count 		= count( $error['occurrences'] );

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

			}

			$n++;

		}

		?>
		</div>
		<div class="dlm-dashboard-widget-footer">
			<div class="dlm-dashboard-widget-logging-status">
				<?php echo wp_kses_post( $this->get_status() ); ?>
			</div>
			<a href="<?php echo esc_html( get_dashboard_url() ); ?>tools.php?page=debug-log-manager" class="button"><?php esc_html_e( 'Go to Debug Log Manager', 'debug-log-manager' ); ?></a>
		</div>
		<?php

	}

	/**
	 * Clear log file
	 *
	 * @since 1.0.0
	 */
	public function clear_log() {
		
		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {
			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {

		        $debug_log_file_path = get_option( 'debug_log_manager_file_path' );

				file_put_contents( $debug_log_file_path, '' );

				echo true;
				
			}

		}

	}

	/**
	 * Disable WP core's plugin/theme editor
	 *
	 * @since 2.0.0
	 */
	public function disable_wp_file_editor() {

		if ( isset( $_REQUEST ) && current_user_can( 'manage_options' ) ) {			
			if ( wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), 'dlm-app' . get_current_user_id() ) ) {

				$options = array(
					'add'       => true, // Add the config if missing.
					'raw'       => true, // Display value in raw format without quotes.
					'normalize' => false, // Normalize config output using WP Coding Standards.
				);

				$this->wp_config->update( 'constant', 'DISALLOW_FILE_EDIT', 'true', $options );

				// Prepare entries from the debug log for the data table

				$errors_master_list = json_decode( $this->get_processed_entries(), true );

				$n = 1;
				$entries = array();

				foreach ( $errors_master_list as $error ) {

					if ( function_exists( 'wp_date' ) ) {
						$localized_timestamp 	= wp_date( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) ); // last occurrence
					} else {
						$localized_timestamp 	= date_i18n( 'M j, Y - H:i:s', strtotime( $error['occurrences'][0] ) );
					}

					$occurrence_count 		= count( $error['occurrences'] );

					$entry = array( 
							$n, 
							$error['type'], 
							wp_kses_post( $error['details'] ), 
							$localized_timestamp . '<br /><span class="dlm-faint">(' . sprintf( _n( '%s occurrence logged', '%s occurrences logged', $occurrence_count, 'debug-log-manager' ), number_format_i18n( $occurrence_count ) ) . ')<span>',
					);

					$entries[] = $entry;

					$n++;

				}

				// Assemble data to return

				$data = array(
					'status'	=> 'disabled', // Plugin/theme editor
					'entries'	=> $entries, // To parse data table with unlinked plugin/theme file paths
				);

				echo json_encode( $data );
								
			}
		}

	}

	/**
	 * Whether JS error logging is enabled.
	 *
	 * @since 2.5.1
	 * @return bool
	 */
	private function is_js_error_logging_enabled() {

		$default_value = array(
			'status' => 'disabled',
			'on'     => date( 'Y-m-d H:i:s' ),
		);

		$log_info                  = get_option( 'debug_log_manager', $default_value );
		$js_error_logging_status   = get_option( 'debug_log_manager_js_error_logging', 'enabled' );

		return ( 'enabled' === $log_info['status'] && 'enabled' === $js_error_logging_status );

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
	 * @param mixed $value      Raw value.
	 * @param int   $max_length Maximum allowed length.
	 * @return string
	 */
	private function sanitize_log_field( $value, $max_length = 500 ) {

		if ( ! is_string( $value ) ) {
			$value = (string) $value;
		}

		// Decode escapes before the tag check. sanitize_text_field() strips tags
		// only when a literal "<" is already present.
		$value = $this->decode_encoded_markup( $value );

		$filtered = sanitize_text_field( $value );
		$filtered = wp_strip_all_tags( $filtered );

		// strip_tags() skips "<" followed by whitespace, but wp_kses() reads
		// "< a ...>" as a tag. Remove anything kses would parse as a tag, using
		// the same pattern as wp_kses_split2().
		$stripped = preg_replace( '%<\s*/?\s*[a-zA-Z0-9-]+[^>]*>?%', '', $filtered );
		if ( is_string( $stripped ) ) {
			$filtered = $stripped;
		}

		// Strip ASCII control characters and DEL.
		$filtered = preg_replace( '/[\x00-\x1F\x7F]/u', '', $filtered );

		// Strip Unicode line and paragraph separators.
		$filtered = preg_replace( '/[\x{2028}\x{2029}]/u', '', $filtered );

		// Collapse whitespace.
		$filtered = preg_replace( '/\s+/u', ' ', $filtered );
		$filtered = trim( $filtered );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $filtered, 0, $max_length );
		}

		return substr( $filtered, 0, $max_length );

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
	 * Check rate limit for JS error logging.
	 *
	 * @since 2.5.1
	 * @return bool True if within limit, false if exceeded.
	 */
	private function check_js_error_rate_limit() {

		$ip = '';
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}

		$ua = '';
		if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$ua = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
		}

		$key   = 'dlm_js_log_' . md5( $ip . $ua );
		$count = (int) get_transient( $key );

		if ( $count >= self::JS_LOG_RATE_LIMIT ) {
			return false;
		}

		set_transient( $key, $count + 1, self::JS_LOG_RATE_WINDOW );

		return true;

	}

	/**
	 * Log javascript errors
	 *
	 * @since 1.4.0
	 */
	public function log_js_errors() {

		if ( ! $this->is_js_error_logging_enabled() ) {
			wp_die();
		}

		// Since we are using XHR for the js error logging, JSON data comes in via php://input.
		$request = json_decode( file_get_contents( 'php://input' ), true );

		if ( ! is_array( $request ) ) {
			wp_die();
		}

		// Verify error content and nonce and then log the JS error.
		// Source: https://plugins.svn.wordpress.org/lh-javascript-error-log/trunk/lh-javascript-error-log.php
		if ( ! isset( $request['message'], $request['script'], $request['lineNo'], $request['columnNo'] ) || empty( $request['nonce'] ) || ! wp_verify_nonce( $request['nonce'], DLM__SLUG ) ) {
			wp_die();
		}

		$request_type = isset( $request['type'] ) ? sanitize_text_field( $request['type'] ) : '';

		if ( 'wp-admin' === $request_type ) {
			if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
				wp_die();
			}
		} elseif ( ! is_user_logged_in() ) {
			if ( ! $this->validate_request_origin() ) {
				wp_die();
			}
		}

		if ( ! $this->check_js_error_rate_limit() ) {
			wp_die( '', '', 429 );
		}

		$message       = $this->sanitize_log_field( $request['message'] );
		$script        = $this->sanitize_log_field( $request['script'] );
		$line_number   = $this->sanitize_log_field( $request['lineNo'], 20 );
		$column_number = $this->sanitize_log_field( $request['columnNo'], 20 );
		$page_url      = isset( $request['pageUrl'] ) ? $this->sanitize_log_field( $request['pageUrl'] ) : '';

		error_log( self::JS_LOG_PREFIX . $message . ' in ' . $script . ' on line ' . $line_number . ' column ' . $column_number . ' at ' . get_site_url() . $page_url );

		wp_die();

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

}
