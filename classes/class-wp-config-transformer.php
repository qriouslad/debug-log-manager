<?php

namespace DLM\Classes;

use Exception;

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class with methods to manipulate wp-config.php
 *
 * @since 1.0.0
 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
 */
class WP_Config_Transformer {

	/**
	 * The wp-config.php source file
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $wp_config_src;

	/**
	 * The configs defined in wp-config.php
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $wp_configs;

	/**
	 * Get wp-config.php file path
	 *
	 * @since 1.0.0
	 * @param string $type One of path, location, writeability, status.
	 * @return string|false The path is false when wp-config.php cannot be found.
	 */
	public function wpconfig_file( $type = 'path' ) {

		// From wp-load.php

		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {

			/** The config file resides in ABSPATH */
			$file = ABSPATH . 'wp-config.php';
			$location = __( 'WordPress root directory', 'debug-log-manager' );


		} elseif ( @file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! @file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {

			/** The config file resides one level above ABSPATH but is not part of another installation */
			$file = dirname( ABSPATH ) . '/wp-config.php';
			$location = __( 'parent directory of WordPress root', 'debug-log-manager' );

		} else {

			$file = false;
			$location = __( 'not in WordPress root or its parent directory', 'debug-log-manager' );

		}

		if ( false === $file || ! is_writable( $file ) ) {
			$writeability = __( 'not writeable', 'debug-log-manager' );
        } else {
        	$writeability = __( 'writeable', 'debug-log-manager' );
        }

		if ( $type == 'path' ) {
	        return $file;
		} elseif ( $type == 'location' ) {
			return $location;
		} elseif ( $type == 'writeability' ) {
			return $writeability;
		} elseif ( $type == 'status' ) {
			// Show the file name only. The full server path is not needed here.
			$file_name = ( false === $file ) ? __( 'not found', 'debug-log-manager' ) : basename( $file );
        	return '<div class="dlm-wpconfig-status" style="display: none;">' . esc_html( sprintf( 'The wp-config.php file is located in %1$s (%2$s) and is %3$s.', $location, $file_name, $writeability ) ) . '</div>';
		}

		return false;

	}

	/**
	 * Get the wp-config.php path, checked for the requested access.
	 *
	 * @since 2.6.0
	 * @throws Exception If the file cannot be found or accessed.
	 *
	 * @param string $access read or write.
	 * @return string
	 */
	private function get_config_path( $access = 'read' ) {

		$path = $this->wpconfig_file( 'path' );

		if ( ! is_string( $path ) || '' === $path ) {
			throw new Exception( 'Unable to locate the wp-config.php file.' );
		}

		if ( ! is_readable( $path ) ) {
			throw new Exception( 'The wp-config.php file is not readable.' );
		}

		if ( 'write' === $access && ! is_writable( $path ) ) {
			throw new Exception( 'The wp-config.php file is not writable.' );
		}

		return $path;

	}

	/**
	 * Read the wp-config.php source.
	 *
	 * @since 2.6.0
	 * @throws Exception If the file cannot be read or is empty.
	 *
	 * @return string
	 */
	private function read_config_source() {

		$src = file_get_contents( $this->get_config_path( 'read' ) );

		if ( ! is_string( $src ) || ! trim( $src ) ) {
			throw new Exception( 'Config file is empty.' );
		}

		return $src;

	}

	/**
	 * Validate a config type and name.
	 *
	 * @since 2.6.0
	 * @throws Exception If the type or name is invalid.
	 *
	 * @param string $type Config type (constant or variable).
	 * @param string $name Config name.
	 */
	private function validate_config( $type, $name ) {

		if ( ! in_array( $type, array( 'constant', 'variable' ), true ) ) {
			throw new Exception( 'Invalid config type.' );
		}

		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
			throw new Exception( 'Invalid config name.' );
		}

	}

	/**
	 * Get configs in wp-config.php
	 *
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function configs() {

		$src = $this->read_config_source();

		$configs             = array();
		$configs['constant'] = array();
		$configs['variable'] = array();

		// Quoted values are matched with escape handling, so a value that ends in
		// a backslash (e.g. 'C:\\logs\\') does not run past its closing quote.

		// Strip comments.
		foreach ( token_get_all( $src ) as $token ) {
			if ( in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$src = str_replace( $token[1], '', $src );
			}
		}

		preg_match_all( '/(?<=^|;|<\?php\s|<\?\s)(\h*define\s*\(\s*[\'"](\w*?)[\'"]\s*)(,\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|.*?)\s*)((?:,\s*(?:true|false)\s*)?\)\s*;)/ims', $src, $constants );
		preg_match_all( '/(?<=^|;|<\?php\s|<\?\s)(\h*\$(\w+)\s*=)(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|.*?)\s*;)/ims', $src, $variables );

		if ( ! empty( $constants[0] ) && ! empty( $constants[1] ) && ! empty( $constants[2] ) && ! empty( $constants[3] ) && ! empty( $constants[4] ) && ! empty( $constants[5] ) ) {
			foreach ( $constants[2] as $index => $name ) {
				$configs['constant'][ $name ] = array(
					'src'   => $constants[0][ $index ],
					'value' => $constants[4][ $index ],
					'parts' => array(
						$constants[1][ $index ],
						$constants[3][ $index ],
						$constants[5][ $index ],
					),
				);
			}
		}

		if ( ! empty( $variables[0] ) && ! empty( $variables[1] ) && ! empty( $variables[2] ) && ! empty( $variables[3] ) && ! empty( $variables[4] ) ) {
			// Remove duplicate(s), last definition wins.
			$variables[2] = array_reverse( array_unique( array_reverse( $variables[2], true ) ), true );
			foreach ( $variables[2] as $index => $name ) {
				$configs['variable'][ $name ] = array(
					'src'   => $variables[0][ $index ],
					'value' => $variables[4][ $index ],
					'parts' => array(
						$variables[1][ $index ],
						$variables[3][ $index ],
					),
				);
			}
		}

		$this->wp_configs = $configs;

		return $configs;
	}

	/**
	 * Checks if a config exists in the wp-config.php file.
	 *
	 * @throws Exception If the wp-config.php file is missing, unreadable or empty.
	 * @throws Exception If the requested config type or name is invalid.
	 *
	 * @param string $type Config type (constant or variable).
	 * @param string $name Config name.
	 *
	 * @return bool
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function exists( $type, $name ) {
		$this->validate_config( $type, $name );

		$wp_config_src = $this->read_config_source();

		// Normalize the newline to prevent an issue coming from OSX.
		$this->wp_config_src = str_replace( array( "\n\r", "\r" ), "\n", $wp_config_src );

		$this->wp_configs = $this->configs();

		return isset( $this->wp_configs[ $type ][ $name ] );
	}

	/**
	 * Get the value of a config in the wp-config.php file.
	 *
	 * @throws Exception If the wp-config.php file is missing, unreadable or empty.
	 * @throws Exception If the requested config type or name is invalid.
	 *
	 * @param string $type Config type (constant or variable).
	 * @param string $name Config name.
	 *
	 * @return string|null The raw source value, or null when the config is not defined.
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function get_value( $type, $name ) {
		$this->validate_config( $type, $name );

		$this->wp_config_src = $this->read_config_source();
		$this->wp_configs    = $this->configs();

		if ( ! isset( $this->wp_configs[ $type ][ $name ] ) ) {
			return null;
		}

		return $this->wp_configs[ $type ][ $name ]['value'];
	}

	/**
	 * Adds a config to the wp-config.php file.
	 *
	 * @throws Exception If the config value provided is not a string.
	 * @throws Exception If the config placement anchor could not be located.
	 *
	 * @param string $type    Config type (constant or variable).
	 * @param string $name    Config name.
	 * @param string $value   Config value.
	 * @param array  $options (optional) Array of special behavior options.
	 *
	 * @return bool
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function add( $type, $name, $value, array $options = array() ) {
		if ( ! is_string( $value ) ) {
			throw new Exception( 'Config value must be a string.' );
		}

		if ( $this->exists( $type, $name ) ) {
			return false;
		}

		if ( in_array( $value, array( 'true', 'false' ), true ) ) {
			$raw_input = true;
		} else {
			$raw_input = false;
		}

		// exists() above has loaded and normalized the source.
		$wp_config_src = $this->wp_config_src;

		$anchor = '';

		if ( false !== strpos( $wp_config_src, "Happy publishing" ) ) {
			$anchor = "/* That's all, stop editing! Happy publishing. */";
		} elseif ( false !== strpos( $wp_config_src, "Happy blogging" ) ) {
			$anchor = "/* That's all, stop editing! Happy blogging. */";
		}

		$defaults = array(
			'raw'       => $raw_input, // Display value in raw format without quotes.
			'anchor'    => $anchor, // Config placement anchor string.
			'separator' => PHP_EOL, // Separator between config definition and anchor string.
			'placement' => 'before', // Config placement direction (insert before or after).
		);

		list( $raw, $anchor, $separator, $placement ) = array_values( array_merge( $defaults, $options ) );

		$raw       = (bool) $raw;
		$anchor    = (string) $anchor;
		$separator = (string) $separator;
		$placement = (string) $placement;

		if ( 'EOF' === $anchor ) {
			$contents = $this->wp_config_src . $this->normalize( $type, $name, $this->format_value( $value, $raw ) );
		} else {
			if ( '' === $anchor || false === strpos( $this->wp_config_src, $anchor ) ) {
				throw new Exception( 'Unable to locate placement anchor.' );
			}

			$new_src  = $this->normalize( $type, $name, $this->format_value( $value, $raw ) );
			$new_src  = ( 'after' === $placement ) ? $anchor . $separator . $new_src : $new_src . $separator . $anchor;
			$contents = str_replace( $anchor, $new_src, $this->wp_config_src );
		}

		return $this->save( $contents );
	}

	/**
	 * Updates an existing config in the wp-config.php file.
	 *
	 * @throws Exception If the config value provided is not a string.
	 *
	 * @param string $type    Config type (constant or variable).
	 * @param string $name    Config name.
	 * @param string $value   Config value.
	 * @param array  $options (optional) Array of special behavior options.
	 *
	 * @return bool
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function update( $type, $name, $value, array $options = array() ) {
		if ( ! is_string( $value ) ) {
			throw new Exception( 'Config value must be a string.' );
		}

		$defaults = array(
			'add'       => true, // Add the config if missing.
			'raw'       => false, // Display value in raw format without quotes.
			'normalize' => false, // Normalize config output using WP Coding Standards.
		);

		$options = array_merge( $defaults, $options );

		$add       = (bool) $options['add'];
		$raw       = (bool) $options['raw'];
		$normalize = (bool) $options['normalize'];

		if ( ! $this->exists( $type, $name ) ) {
			return ( $add ) ? $this->add( $type, $name, $value ) : false;
		}

		$old_src   = $this->wp_configs[ $type ][ $name ]['src'];
		$old_value = $this->wp_configs[ $type ][ $name ]['value'];
		$new_value = $this->format_value( $value, $raw );

		if ( $normalize ) {
			$new_src = $this->normalize( $type, $name, $new_value );
		} else {
			$new_parts    = $this->wp_configs[ $type ][ $name ]['parts'];
			$new_parts[1] = str_replace( $old_value, $new_value, $new_parts[1] ); // Only edit the value part.
			$new_src      = implode( '', $new_parts );
		}

		$replacement = trim( $new_src );

		// Use a callback so "\" and "$" in the new value are never read as
		// regex backreferences. A plain replacement string collapses "\\" and
		// can leave an unclosed string literal in wp-config.php.
		$contents = preg_replace_callback(
			sprintf( '/(?<=^|;|<\?php\s|<\?\s)(\s*?)%s/m', preg_quote( trim( $old_src ), '/' ) ),
			function ( $matches ) use ( $replacement ) {
				return $matches[1] . $replacement;
			},
			$this->wp_config_src
		);

		if ( ! is_string( $contents ) ) {
			throw new Exception( 'Unable to update the config.' );
		}

		return $this->save( $contents );
	}

	/**
	 * Removes a config from the wp-config.php file.
	 *
	 * @param string $type Config type (constant or variable).
	 * @param string $name Config name.
	 *
	 * @return bool
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function remove( $type, $name ) {
		if ( ! $this->exists( $type, $name ) ) {
			return false;
		}

		// exists() above has loaded and normalized the source and parsed the configs.
		$pattern  = sprintf( '/(?<=^|;|<\?php\s|<\?\s)%s\s*(\S|$)/m', preg_quote( $this->wp_configs[$type][$name]['src'], '/' ) );
		$contents = preg_replace( $pattern, '$1', $this->wp_config_src );

		if ( ! is_string( $contents ) ) {
			throw new Exception( 'Unable to remove the config.' );
		}

		return $this->save( $contents );
	}

	/**
	 * Applies formatting to a config value.
	 *
	 * @throws Exception When a raw value is requested for an empty string.
	 *
	 * @param string $value Config value.
	 * @param bool   $raw   Display value in raw format without quotes.
	 *
	 * @return mixed
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function format_value( $value, $raw ) {
		if ( $raw && '' === trim( $value ) ) {
			throw new Exception( 'Raw value for empty string not supported.' );
		}

		return ( $raw ) ? $value : var_export( $value, true );
	}

	/**
	 * Normalizes the source output for a name/value pair.
	 *
	 * @throws Exception If the requested config type does not support normalization.
	 *
	 * @param string $type  Config type (constant or variable).
	 * @param string $name  Config name.
	 * @param mixed  $value Config value.
	 *
	 * @return string
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function normalize( $type, $name, $value ) {
		$this->validate_config( $type, $name );

		if ( 'constant' === $type ) {
			$placeholder = "define( '%s', %s );";
		} else {
			$placeholder = '$%s = %s;';
		}

		return sprintf( $placeholder, $name, $value );
	}

	/**
	 * Saves new contents to the wp-config.php file.
	 *
	 * @throws Exception If the config file content provided is empty.
	 * @throws Exception If the new content is not valid PHP.
	 * @throws Exception If there is a failure when saving the wp-config.php file.
	 *
	 * @param string $contents New config contents.
	 *
	 * @return bool
	 * @since 1.0.0
	 * @link https://plugins.svn.wordpress.org/debug-log-config-tool/tags/1.1/src/Classes/vendor/WPConfigTransformer.php
	 */
	public function save( $contents ) {
		if ( ! is_string( $contents ) || ! trim( $contents ) ) {
			throw new Exception( 'Cannot save the config file with empty contents.' );
		}

		if ( $contents === $this->wp_config_src ) {
			return false;
		}

		// Never write a wp-config.php that PHP cannot parse. A broken file takes
		// the whole site down.
		try {
			token_get_all( $contents, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			throw new Exception( 'The updated config file would not be valid PHP. No changes were saved.' );
		}

		$result = file_put_contents( $this->get_config_path( 'write' ), $contents, LOCK_EX );

		if ( false === $result ) {
			throw new Exception( 'Failed to update the config file.' );
		}

		$this->wp_config_src = $contents;

		return true;
	}

}
