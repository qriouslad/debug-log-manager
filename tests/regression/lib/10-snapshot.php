<?php
/**
 * Regression harness: snapshot, restore and state fingerprint.
 *
 * A snapshot holds wp-config.php, every file in uploads/debug-log-manager/,
 * every DLM option row (with autoload) and the trim cron state. It lives in
 * DLMR_ROOT/<name>/ with 0600 files, outside the webroot.
 */

function dlmr_option_rows() {
	global $wpdb;
	return $wpdb->get_results(
		"SELECT option_name, option_value, autoload FROM {$wpdb->options}
		WHERE option_name LIKE 'debug\\_log\\_manager%'
			OR option_name LIKE 'dlm\\_%'
			OR option_name LIKE '\\_transient\\_dlm%'
			OR option_name LIKE '\\_transient\\_timeout\\_dlm%'
		ORDER BY option_name",
		ARRAY_A
	);
}

function dlmr_dir_manifest( $dir ) {
	$files = array();
	if ( ! is_dir( $dir ) ) {
		return $files;
	}
	foreach ( scandir( $dir ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$path = $dir . '/' . $name;
		if ( is_link( $path ) || ! is_file( $path ) ) {
			$files[ $name ] = array( 'type' => is_link( $path ) ? 'link' : 'other' );
			continue;
		}
		$files[ $name ] = array(
			'type' => 'file',
			'perm' => substr( sprintf( '%o', fileperms( $path ) ), -4 ),
			'size' => filesize( $path ),
			'md5'  => md5_file( $path ),
		);
	}
	ksort( $files );
	return $files;
}

function dlmr_snapshot_take( $name, $overwrite = false ) {
	$dir = DLMR_ROOT . '/' . $name;
	if ( is_dir( $dir ) && ! $overwrite ) {
		throw new Exception( "Snapshot $name already exists." );
	}
	dlmr_mkdir( $dir . '/files' );
	foreach ( glob( $dir . '/files/{,.}*', GLOB_BRACE ) as $old ) {
		if ( is_file( $old ) ) {
			unlink( $old );
		}
	}

	copy( dlmr_config_path(), $dir . '/wp-config.php' );
	chmod( $dir . '/wp-config.php', 0600 );

	$log_dir  = dlmr_log_dir();
	$manifest = dlmr_dir_manifest( $log_dir );
	foreach ( $manifest as $file => $info ) {
		if ( 'file' === $info['type'] ) {
			copy( $log_dir . '/' . $file, $dir . '/files/' . $file );
			chmod( $dir . '/files/' . $file, 0600 );
		}
	}

	$meta = array(
		'taken_gmt'      => gmdate( 'c' ),
		'plugin_version' => dlmr_plugin_version(),
		'config_md5'     => md5_file( dlmr_config_path() ),
		'log_dir'        => $log_dir,
		'log_dir_exists' => is_dir( $log_dir ),
		'files'          => $manifest,
		'options'        => dlmr_option_rows(),
		'cron'           => (bool) wp_next_scheduled( 'dlm_trim_debug_log' ),
	);
	file_put_contents( $dir . '/meta.json', wp_json_encode( $meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	chmod( $dir . '/meta.json', 0600 );

	return $meta;
}

function dlmr_snapshot_meta( $name ) {
	$file = DLMR_ROOT . '/' . $name . '/meta.json';
	if ( ! is_file( $file ) ) {
		throw new Exception( "Snapshot $name not found." );
	}
	return json_decode( file_get_contents( $file ), true );
}

/**
 * Write wp-config.php only if the new contents parse.
 */
function dlmr_write_config( $contents ) {
	token_get_all( $contents, TOKEN_PARSE ); // Throws ParseError on invalid PHP.
	$path = dlmr_config_path();
	if ( false === file_put_contents( $path, $contents, LOCK_EX ) ) {
		throw new Exception( 'wp-config.php could not be written.' );
	}
	if ( function_exists( 'opcache_invalidate' ) ) {
		@opcache_invalidate( $path, true );
	}
}

/**
 * Restore a snapshot. The plugin code itself is not part of a snapshot.
 *
 * @param string $name     Snapshot name.
 */
function dlmr_snapshot_restore( $name ) {
	global $wpdb;
	$meta = dlmr_snapshot_meta( $name );
	$dir  = DLMR_ROOT . '/' . $name;

	// wp-config.php.
	$snap_config = file_get_contents( $dir . '/wp-config.php' );
	if ( md5( $snap_config ) !== md5_file( dlmr_config_path() ) ) {
		dlmr_write_config( $snap_config );
	}

	// Log directory: remove what the snapshot did not have, put back what it had.
	$log_dir = dlmr_log_dir();
	if ( $meta['log_dir_exists'] ) {
		dlmr_mkdir( $log_dir );
		chmod( $log_dir, 0755 );
	}
	foreach ( dlmr_dir_manifest( $log_dir ) as $file => $info ) {
		if ( ! isset( $meta['files'][ $file ] ) ) {
			unlink( $log_dir . '/' . $file );
		}
	}
	foreach ( $meta['files'] as $file => $info ) {
		if ( 'file' !== $info['type'] ) {
			continue;
		}
		$target = $log_dir . '/' . $file;
		if ( ! is_file( $target ) || md5_file( $target ) !== $info['md5'] ) {
			copy( $dir . '/files/' . $file, $target );
		}
		chmod( $target, octdec( $info['perm'] ) );
	}
	if ( ! $meta['log_dir_exists'] && is_dir( $log_dir ) && 2 === count( scandir( $log_dir ) ) ) {
		rmdir( $log_dir );
	}

	// Options.
	$names = array();
	foreach ( dlmr_option_rows() as $row ) {
		$names[] = $row['option_name'];
		$wpdb->delete( $wpdb->options, array( 'option_name' => $row['option_name'] ) );
	}
	foreach ( $meta['options'] as $row ) {
		$names[] = $row['option_name'];
		$wpdb->insert( $wpdb->options, $row );
	}
	dlmr_flush_option_cache( $names );

	// Cron.
	$scheduled = (bool) wp_next_scheduled( 'dlm_trim_debug_log' );
	if ( $meta['cron'] && ! $scheduled ) {
		wp_schedule_event( time() + 3600, 'hourly', 'dlm_trim_debug_log' );
	} elseif ( ! $meta['cron'] && $scheduled ) {
		wp_clear_scheduled_hook( 'dlm_trim_debug_log' );
	}

	clearstatcache();
	return dlmr_snapshot_verify( $name );
}

/**
 * Differences between the current state and a snapshot. Empty array = identical.
 */
/**
 * True if a file only grew since the snapshot: same mode, and its first
 * snapshot-size bytes are the snapshot content. The site keeps logging into
 * the live log, so that is not a restore failure.
 */
function dlmr_only_appended( $path, $then, $now ) {
	if ( 'file' !== $then['type'] || 'file' !== $now['type'] || $then['perm'] !== $now['perm'] || $now['size'] < $then['size'] ) {
		return false;
	}
	$fh  = fopen( $path, 'rb' );
	$ctx = hash_init( 'md5' );
	$left = $then['size'];
	while ( $left > 0 && ! feof( $fh ) ) {
		$chunk = fread( $fh, min( 1048576, $left ) );
		hash_update( $ctx, $chunk );
		$left -= strlen( $chunk );
	}
	fclose( $fh );
	return hash_final( $ctx ) === $then['md5'];
}

function dlmr_snapshot_verify( $name ) {
	$meta = dlmr_snapshot_meta( $name );
	$diff = array();

	if ( md5_file( dlmr_config_path() ) !== $meta['config_md5'] ) {
		$diff[] = 'wp-config.php differs';
	}

	$now = dlmr_dir_manifest( dlmr_log_dir() );
	foreach ( $meta['files'] as $file => $info ) {
		if ( ! isset( $now[ $file ] ) ) {
			$diff[] = "missing file $file";
		} elseif ( $now[ $file ] != $info && ! dlmr_only_appended( dlmr_log_dir() . '/' . $file, $info, $now[ $file ] ) ) {
			$diff[] = "file $file differs";
		}
	}
	foreach ( array_diff( array_keys( $now ), array_keys( $meta['files'] ) ) as $extra ) {
		$diff[] = "extra file $extra";
	}

	$rows = array();
	foreach ( dlmr_option_rows() as $row ) {
		$rows[ $row['option_name'] ] = $row;
	}
	foreach ( $meta['options'] as $row ) {
		if ( ! isset( $rows[ $row['option_name'] ] ) ) {
			$diff[] = 'missing option ' . $row['option_name'];
		} elseif ( $rows[ $row['option_name'] ] != $row ) {
			$diff[] = 'option ' . $row['option_name'] . ' differs';
		}
		unset( $rows[ $row['option_name'] ] );
	}
	foreach ( array_keys( $rows ) as $extra ) {
		$diff[] = "extra option $extra";
	}

	if ( (bool) wp_next_scheduled( 'dlm_trim_debug_log' ) !== $meta['cron'] ) {
		$diff[] = 'cron state differs';
	}

	return $diff;
}

/**
 * Key for a log directory listing: the live log and other log files are named
 * by kind only, so random log names never reach the results.
 */
function dlmr_log_dir_key( $name, $file_path = null ) {
	if ( $file_path && basename( $file_path ) === $name ) {
		return 'LIVE_LOG(' . dlmr_log_name_kind( $name ) . ')';
	}
	$kind = dlmr_log_name_kind( $name );
	return 0 === strpos( $kind, 'other:' ) ? $name : 'OTHER_LOG(' . $kind . ')';
}

/**
 * Version-neutral description of the current DLM state, for A/B comparison.
 */
function dlmr_state_fingerprint() {
	$status    = dlmr_db_option( 'debug_log_manager' );
	$file_path = dlmr_db_option( 'debug_log_manager_file_path' );
	$log_dir   = dlmr_log_dir();

	$files = array();
	foreach ( dlmr_dir_manifest( $log_dir ) as $name => $info ) {
		$key = dlmr_log_dir_key( $name, $file_path );
		if ( isset( $files[ $key ] ) ) {
			$n = 2;
			while ( isset( $files[ "$key#$n" ] ) ) {
				$n++;
			}
			$key = "$key#$n";
		}
		$files[ $key ] = 'file' === $info['type'] ? $info['perm'] : $info['type'];
	}
	ksort( $files );

	$options = array();
	foreach ( array( 'debug_log_manager_autorefresh', 'debug_log_manager_js_error_logging', 'debug_log_manager_modify_script_debug', 'debug_log_manager_process_non_utc_timezones' ) as $name ) {
		$options[ $name ] = dlmr_db_option( $name );
	}

	return array(
		'logging_status'   => is_array( $status ) && isset( $status['status'] ) ? $status['status'] : $status,
		'options'          => $options,
		'file_path'        => $file_path ? dlmr_log_name_kind( $file_path ) . ( dirname( $file_path ) === $log_dir ? '@logdir' : '@elsewhere' ) : $file_path,
		'live_log_exists'  => $file_path ? is_file( $file_path ) : false,
		'dlm_version_opt'  => null !== dlmr_db_option( 'dlm_version' ),
		'constants'        => dlmr_managed_constants(),
		'config_rest_md5'  => dlmr_config_rest_md5(),
		'log_dir_files'    => $files,
		'cron'             => (bool) wp_next_scheduled( 'dlm_trim_debug_log' ),
		'debug_log_in_wp_content' => is_file( WP_CONTENT_DIR . '/debug.log' ),
	);
}
