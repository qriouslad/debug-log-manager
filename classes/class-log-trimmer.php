<?php

namespace DLM\Classes;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trims the debug log file and returns bounded tail chunks based on PHP memory limit.
 *
 * @since 2.5.0
 */
class Log_Trimmer {

	/**
	 * Percentage of memory limit used as the log size cap.
	 *
	 * @var int
	 */
	const CAP_PERCENT = 75;

	/**
	 * Fallback base size in bytes when memory_limit is unlimited (-1).
	 *
	 * @var int
	 */
	const FALLBACK_BASE_BYTES = 67108864; // 64 MB.

	/**
	 * Maximum bytes to read when parsing log entries in the admin UI.
	 *
	 * @var int
	 */
	const MAX_PARSE_WINDOW_BYTES = 33554432; // 32 MB.

	/**
	 * Minimum bytes to read when parsing log entries in the admin UI.
	 *
	 * @var int
	 */
	const MIN_PARSE_WINDOW_BYTES = 4194304; // 4 MB.

	/**
	 * Returns the configured PHP memory limit in bytes.
	 *
	 * @since 2.5.2
	 *
	 * @return int
	 */
	private function get_memory_limit_bytes() {

		$memory_limit = ini_get( 'memory_limit' );

		if ( '-1' === $memory_limit ) {
			$limit_bytes = self::FALLBACK_BASE_BYTES;
		} else {
			$limit_bytes = wp_convert_hr_to_bytes( $memory_limit );
		}

		if ( $limit_bytes <= 0 ) {
			$limit_bytes = self::FALLBACK_BASE_BYTES;
		}

		return $limit_bytes;
	}

	/**
	 * Returns the maximum allowed debug log file size in bytes.
	 *
	 * @since 2.5.0
	 *
	 * @return int
	 */
	public function get_max_log_size_bytes() {

		$limit_bytes = $this->get_memory_limit_bytes();

		return (int) floor( $limit_bytes * ( self::CAP_PERCENT / 100 ) );
	}

	/**
	 * Returns the maximum bytes the parser should read into memory at once.
	 *
	 * @since 2.5.2
	 *
	 * @return int
	 */
	public function get_parse_window_bytes() {

		$limit_bytes        = $this->get_memory_limit_bytes();
		$parse_window_bytes = (int) floor( $limit_bytes / 8 );

		if ( $parse_window_bytes < self::MIN_PARSE_WINDOW_BYTES ) {
			$parse_window_bytes = self::MIN_PARSE_WINDOW_BYTES;
		}

		return (int) min( self::MAX_PARSE_WINDOW_BYTES, $parse_window_bytes );
	}

	/**
	 * Reads a bounded chunk from the end of the log file for parsing.
	 *
	 * @since 2.5.2
	 *
	 * @param string   $path      Full path to the log file.
	 * @param int|null $max_bytes Optional. Maximum bytes to read. Defaults to parse window size.
	 * @return string|false Tail chunk on success, false on failure.
	 */
	public function read_tail_chunk( $path, $max_bytes = null ) {

		if ( empty( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}

		if ( null === $max_bytes ) {
			$max_bytes = $this->get_parse_window_bytes();
		}

		$max_bytes = (int) $max_bytes;

		if ( $max_bytes <= 0 ) {
			return false;
		}

		return $this->get_tail_chunk( $path, $max_bytes );
	}

	/**
	 * Trims the log file if it exceeds the size cap.
	 *
	 * @since 2.5.0
	 *
	 * @param string|null $path Optional. Full path to the log file.
	 * @return bool True if trimmed, false if no trim was needed or trim failed.
	 */
	public function maybe_trim_log( $path = null ) {

		if ( null === $path ) {
			$path = Debug_Log::get_log_file_path();
		}

		if ( ! Debug_Log::is_valid_log_file_path( $path ) || ! is_file( $path ) ) {
			return false;
		}

		$max_bytes = $this->get_max_log_size_bytes();
		$file_size = (int) filesize( $path );

		if ( $file_size <= $max_bytes ) {
			return false;
		}

		return $this->trim_log_file( $path, $max_bytes );
	}

	/**
	 * Trims the log file by keeping only the newest entries up to max_bytes.
	 *
	 * The kept part is streamed into a temp file, so memory use stays small
	 * however large the cap is. Reading it into one string needed several times
	 * the cap, which is 75% of memory_limit, and ended in a fatal error.
	 *
	 * @since 2.5.0
	 *
	 * @param string $path      Full path to the log file.
	 * @param int    $max_bytes Maximum file size in bytes.
	 * @return bool True on success, false on failure.
	 */
	public function trim_log_file( $path, $max_bytes ) {

		if ( ! Debug_Log::is_valid_log_file_path( $path ) || ! is_file( $path ) ) {
			return false;
		}

		$max_bytes = (int) $max_bytes;
		$file_size = (int) filesize( $path );

		if ( $max_bytes <= 0 || $file_size <= $max_bytes ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed copy.
		$source = fopen( $path, 'rb' );

		if ( false === $source ) {
			return false;
		}

		$start = $this->find_entry_boundary_in_file( $source, $file_size - $max_bytes, $file_size );

		// The temp file holds the whole log. Give it an unguessable, hidden name
		// so it cannot be fetched over HTTP while the trim is running.
		$temp_path = dirname( $path ) . '/.dlm-trim-' . Debug_Log::generate_random_token() . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed copy.
		$target = fopen( $temp_path, 'xb' );

		if ( false === $target ) {
			fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$ok = false !== fwrite( $target, $this->get_trim_notice_line() );

		if ( $ok ) {
			$ok = 0 === fseek( $source, $start, SEEK_SET );
		}

		if ( $ok ) {
			$copied = stream_copy_to_stream( $source, $target );
			$ok     = false !== $copied && $copied > 0;
		}

		$ok = fclose( $target ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( ! $ok ) {
			wp_delete_file( $temp_path );
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- permissions are best effort.
		@chmod( $temp_path, 0640 );

		// Re-check right before the rename: the target must still be a regular file, not a symlink.
		if ( is_link( $path ) || ! rename( $temp_path, $path ) ) {
			wp_delete_file( $temp_path );
			return false;
		}

		return true;
	}

	/**
	 * Finds the first entry boundary at or after an offset, reading the file in
	 * small windows.
	 *
	 * @since 2.6.0
	 *
	 * @param resource $handle    Open handle of the log file.
	 * @param int      $offset    Offset to start looking from.
	 * @param int      $file_size Size of the file.
	 * @return int Offset where the kept content starts; $offset if no boundary is found.
	 */
	private function find_entry_boundary_in_file( $handle, $offset, $file_size ) {

		$window  = 1048576; // 1 MB.
		$overlap = 64;      // Longer than a newline plus a timestamp prefix.
		$pos     = $offset;

		while ( $pos < $file_size && 0 === fseek( $handle, $pos, SEEK_SET ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buffer = fread( $handle, $window + $overlap );

			if ( false === $buffer || '' === $buffer ) {
				break;
			}

			$boundary = $this->find_entry_boundary_offset( $buffer );

			if ( $boundary > 0 ) {
				return $pos + $boundary;
			}

			if ( strlen( $buffer ) <= $overlap ) {
				break;
			}

			$pos += $window;
		}

		return $offset;
	}

	/**
	 * Reads the newest portion of the log file up to the requested size.
	 *
	 * @since 2.5.2
	 *
	 * @param string $path      Full path to the log file.
	 * @param int    $max_bytes Maximum bytes to read.
	 * @return string|false
	 */
	private function get_tail_chunk( $path, $max_bytes ) {

		$file_size = (int) filesize( $path );

		if ( $file_size <= 0 ) {
			return '';
		}

		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return false;
		}

		$read_size = min( $max_bytes, $file_size );
		$offset    = $file_size - $read_size;

		if ( fseek( $handle, $offset, SEEK_SET ) !== 0 ) {
			fclose( $handle );
			return false;
		}

		$chunk = fread( $handle, $read_size );
		fclose( $handle );

		if ( false === $chunk || '' === $chunk ) {
			return $chunk;
		}

		if ( $offset > 0 ) {
			$boundary_offset = $this->find_entry_boundary_offset( $chunk );

			if ( $boundary_offset > 0 ) {
				$chunk = substr( $chunk, $boundary_offset );
			}
		}

		return $chunk;
	}

	/**
	 * Finds the byte offset of the first complete log entry in a tail chunk.
	 *
	 * @since 2.5.0
	 *
	 * @param string $chunk Tail portion of the log file.
	 * @return int Byte offset to start keeping content, or 0 if none found.
	 */
	private function find_entry_boundary_offset( $chunk ) {

		// Only a timestamp at the start of a line begins an entry. A date string
		// inside a message must not be treated as a boundary.
		if ( preg_match( '/\n(?=\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} )/', $chunk, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $matches[0][1] + 1;
		}

		return 0;
	}

	/**
	 * Returns a single-line notice to prepend when the log is trimmed.
	 *
	 * @since 2.5.0
	 *
	 * @return string
	 */
	private function get_trim_notice_line() {

		$timestamp = gmdate( 'd-M-Y H:i:s' ) . ' UTC';

		$message = __( 'Debug Log Manager: Older log entries were removed to stay within the size limit.', 'debug-log-manager' );

		return '[' . $timestamp . '] ' . $message . PHP_EOL;
	}

}
