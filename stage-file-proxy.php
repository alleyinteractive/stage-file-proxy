<?php
/*
	Plugin Name: Stage File Proxy
	Plugin URI: http://alleyinteractive.com/
	Description: Get only the files you need from your production environment. Don't ever run this in production!
	Version: 100
	Requires at least: 6.9
	Author: Austin Smith, Alley Interactive
	Author URI: http://www.alleyinteractive.com/
*/

/**
 * Stage File Proxy finds the URLs of missing uploads in the HTML of each page, then makes them work.
 *
 * The web server can serve uploads without loading PHP, so a request for a missing upload does not reach
 * WordPress. For this reason, the plugin reads the page HTML in the template enhancement output buffer,
 * which WordPress added in version 6.9. The plugin finds image URLs in the uploads directory whose files
 * do not exist on the local filesystem. Then it does one of these things, as set by the `sfp_mode` option:
 *
 * - `header`: Changes the URL to the same file on the remote site. This is the default.
 * - `download`: Downloads the file from the remote site into the local uploads directory. The web server
 *   then serves it at the original URL.
 * - `local`: Downloads the file as in `download` mode. If the download fails, changes the URL to an
 *   image from the `sfp_local_dir` directory of the theme. The default directory is `sfp-images`.
 *
 * The `sfp_url` option sets the URL of the remote uploads directory, such as
 * `https://example.com/wp-content/uploads/`.
 *
 * The plugin changes only the HTML of templates. It does not change CSS files, feeds, REST API responses
 * or admin screens.
 */

if ( sfp_is_supported_mode( sfp_get_mode() ) && 'production' !== wp_get_environment_type() ) {
	add_filter( 'wp_template_enhancement_output_buffer', 'sfp_filter_template_enhancement_output_buffer' );
}

/**
 * Filters the template enhancement output buffer prior to sending to the client, to make the URLs of
 * missing uploads work.
 *
 * @param string $filtered_output HTML template enhancement output buffer.
 * @return mixed The HTML with changed URLs, or the unchanged value if it is not a string.
 */
function sfp_filter_template_enhancement_output_buffer( $filtered_output ) {
	if ( is_string( $filtered_output ) && str_contains( $filtered_output, sfp_get_uploads_base_path() ) ) {
		$proc = new WP_HTML_Tag_Processor( $filtered_output );

		while ( $proc->next_tag() ) {
			$tag = $proc->get_tag();

			if ( 'STYLE' === $tag ) {
				$css     = $proc->get_modifiable_text();
				$new_css = sfp_rewrite_css_urls( $css );

				if ( $new_css !== $css ) {
					$proc->set_modifiable_text( $new_css );
				}

				continue;
			}

			$style = $proc->get_attribute( 'style' );

			if ( is_string( $style ) ) {
				$new_style = sfp_rewrite_css_urls( $style );

				if ( $new_style !== $style ) {
					$proc->set_attribute( 'style', $new_style );
				}
			}

			foreach ( sfp_get_url_attribute_names( $proc ) as $attribute_name ) {
				$url = $proc->get_attribute( $attribute_name );

				if ( is_string( $url ) ) {
					$new_url = sfp_rewrite_url( $url );

					if ( $new_url !== $url ) {
						$proc->set_attribute( $attribute_name, $new_url );
					}
				}
			}

			foreach ( sfp_get_srcset_attribute_names( $tag ) as $attribute_name ) {
				$srcset = $proc->get_attribute( $attribute_name );

				if ( is_string( $srcset ) ) {
					$new_srcset = sfp_rewrite_srcset( $srcset );

					if ( $new_srcset !== $srcset ) {
						$proc->set_attribute( $attribute_name, $new_srcset );
					}
				}
			}
		}

		$filtered_output = $proc->get_updated_html();
	}

	return $filtered_output;
}

/**
 * Get the names of the attributes of the current tag that can contain the URL of one image.
 *
 * @param WP_HTML_Tag_Processor $proc The processor, stopped at a tag.
 * @return string[] Attribute names.
 */
function sfp_get_url_attribute_names( WP_HTML_Tag_Processor $proc ): array {
	$names = [];

	switch ( $proc->get_tag() ) {
		case 'IMG':
		case 'SOURCE':
			$names = [ 'src', 'data-src' ];
			break;

		case 'VIDEO':
			$names = [ 'poster' ];
			break;

		case 'LINK':
			$rel = $proc->get_attribute( 'rel' );
			$as  = $proc->get_attribute( 'as' );

			if ( ( is_string( $rel ) && str_contains( strtolower( $rel ), 'icon' ) ) || ( is_string( $as ) && 'image' === strtolower( $as ) ) ) {
				$names = [ 'href' ];
			}
			break;
	}

	return $names;
}

/**
 * Get the names of the attributes of a tag that can contain a srcset.
 *
 * @param string $tag Uppercase tag name.
 * @return string[] Attribute names.
 */
function sfp_get_srcset_attribute_names( string $tag ): array {
	$names = [];

	switch ( $tag ) {
		case 'IMG':
		case 'SOURCE':
			$names = [ 'srcset', 'data-srcset' ];
			break;

		case 'LINK':
			$names = [ 'imagesrcset' ];
			break;
	}

	return $names;
}

/**
 * Change each image URL in a srcset attribute value.
 *
 * @param string $srcset The attribute value.
 * @return string The attribute value with changed URLs.
 */
function sfp_rewrite_srcset( string $srcset ): string {
	$candidates = [];

	foreach ( explode( ',', $srcset ) as $candidate ) {
		$candidate = trim( $candidate );

		if ( '' === $candidate ) {
			continue;
		}

		$parts = preg_split( '/\s+/', $candidate, 2 );
		$url   = sfp_rewrite_url( $parts[0] );

		if ( isset( $parts[1] ) ) {
			$url .= ' ' . $parts[1];
		}

		$candidates[] = $url;
	}

	return implode( ', ', $candidates );
}

/**
 * Change each `url()` in CSS.
 *
 * @param string $css CSS from a style element or style attribute.
 * @return string The CSS with changed URLs.
 */
function sfp_rewrite_css_urls( string $css ): string {
	$new_css = $css;

	if ( str_contains( $css, 'url(' ) ) {
		$new_css = preg_replace_callback(
			'/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
			static fn ( $matches ) => 'url(' . $matches[1] . sfp_rewrite_url( $matches[2] ) . $matches[1] . ')',
			$css,
		);

		if ( ! is_string( $new_css ) ) {
			$new_css = $css;
		}
	}

	return $new_css;
}

/**
 * Get the URL to use in place of a URL in the page, according to the mode.
 *
 * @param string $url A URL from the page.
 * @return string The URL to use. This is the same URL if it is not the URL of a missing upload, or if
 *                the plugin cannot make it work.
 */
function sfp_rewrite_url( string $url ): string {
	static $rewritten_urls = [];

	if ( ! isset( $rewritten_urls[ $url ] ) ) {
		$new_url       = $url;
		$relative_path = sfp_get_relative_path_of_missing_upload( $url );
		$mode          = sfp_get_mode();

		if ( '' !== $relative_path && 'header' === $mode && '' !== sfp_get_base_url() ) {
			$new_url = sfp_get_base_url() . $relative_path;
		}

		if ( '' !== $relative_path && ( 'download' === $mode || 'local' === $mode ) ) {
			$downloaded = sfp_download_file( $relative_path );

			if ( ! $downloaded && 'local' === $mode ) {
				$placeholder_url = sfp_get_local_placeholder_url( $relative_path );

				if ( '' !== $placeholder_url ) {
					$new_url = $placeholder_url;
				}
			}
		}

		$rewritten_urls[ $url ] = $new_url;
	}

	return $rewritten_urls[ $url ];
}

/**
 * Get the path of a URL relative to the uploads directory, if the URL is in the local uploads directory
 * and its file does not exist.
 *
 * @param string $url A URL from the page. It can be absolute, protocol-relative or root-relative.
 * @return string The path relative to the uploads directory, still URL-encoded, or an empty string.
 */
function sfp_get_relative_path_of_missing_upload( string $url ): string {
	$relative_path = '';
	$uploads       = wp_get_upload_dir();
	$uploads_host  = wp_parse_url( $uploads['baseurl'], PHP_URL_HOST );
	$base_path     = sfp_get_uploads_base_path();
	$url_parts     = wp_parse_url( $url );

	if (
		is_array( $url_parts )
		&& isset( $url_parts['path'] )
		&& is_string( $url_parts['path'] )
		&& str_starts_with( $url_parts['path'], $base_path )
		&& ( ! isset( $url_parts['host'] ) || ( is_string( $uploads_host ) && strtolower( $url_parts['host'] ) === strtolower( $uploads_host ) ) )
	) {
		$candidate = substr( $url_parts['path'], strlen( $base_path ) );
		$decoded   = rawurldecode( $candidate );

		if (
			'' !== $decoded
			&& ! str_ends_with( $decoded, '/' )
			&& ! str_contains( $decoded, "\0" )
			&& 0 === validate_file( $decoded )
			&& ! file_exists( $uploads['basedir'] . '/' . $decoded )
		) {
			$relative_path = $candidate;
		}
	}

	return $relative_path;
}

/**
 * Download a file from the remote uploads directory into the local uploads directory.
 *
 * @param string $relative_path The path relative to the uploads directory, URL-encoded.
 * @return bool Whether the file was downloaded and saved.
 */
function sfp_download_file( string $relative_path ): bool {
	$downloaded = false;
	$base_url   = sfp_get_base_url();

	if ( '' !== $base_url ) {
		/**
		 * Filter: sfp_http_remote_args
		 *
		 * Alter the args of the GET request.
		 *
		 * @param array $remote_http_request_args The request arguments.
		 */
		$remote_http_request_args = apply_filters( 'sfp_http_remote_args', [ 'timeout' => 30 ] );
		$response                 = wp_remote_get( $base_url . $relative_path, $remote_http_request_args );

		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$uploads = wp_get_upload_dir();
			$file    = $uploads['basedir'] . '/' . rawurldecode( $relative_path );

			if ( wp_mkdir_p( dirname( $file ) ) ) {
				$downloaded = false !== file_put_contents( $file, wp_remote_retrieve_body( $response ) );
			}
		}
	}

	return $downloaded;
}

/**
 * Get the URL of a local placeholder image for a missing upload.
 *
 * The same upload always gets the same placeholder. All sizes of one image also get the same placeholder,
 * because the size suffix, such as `-300x200`, is ignored when the placeholder is chosen.
 *
 * @param string $relative_path The path relative to the uploads directory, URL-encoded.
 * @return string The URL of the placeholder, or an empty string if the directory has no images.
 */
function sfp_get_local_placeholder_url( string $relative_path ): string {
	static $placeholder_files = null;

	$url       = '';
	$local_dir = get_option( 'sfp_local_dir' );

	if ( ! is_string( $local_dir ) || '' === $local_dir ) {
		$local_dir = 'sfp-images';
	}

	if ( null === $placeholder_files ) {
		$placeholder_files = [];
		$paths             = glob( get_template_directory() . '/' . $local_dir . '/*' );

		if ( is_array( $paths ) ) {
			foreach ( $paths as $path ) {
				if ( is_file( $path ) && preg_match( '/\.(avif|gif|jpe?g|png|webp)$/i', $path ) ) {
					$placeholder_files[] = basename( $path );
				}
			}
		}

		sort( $placeholder_files );
	}

	if ( [] !== $placeholder_files ) {
		$key  = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $relative_path );
		$file = $placeholder_files[ crc32( (string) $key ) % count( $placeholder_files ) ];
		$url  = get_template_directory_uri() . '/' . $local_dir . '/' . rawurlencode( $file );
	}

	return $url;
}

/**
 * Get the path part of the local uploads URL, with a trailing slash, such as `/wp-content/uploads/`.
 *
 * @return string The path.
 */
function sfp_get_uploads_base_path(): string {
	static $base_path = null;

	if ( null === $base_path ) {
		$uploads   = wp_get_upload_dir();
		$path      = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		$base_path = trailingslashit( is_string( $path ) ? $path : '' );
	}

	return $base_path;
}

/**
 * Whether the plugin supports a mode.
 *
 * @param string $mode The mode.
 * @return bool Whether the mode is supported.
 */
function sfp_is_supported_mode( string $mode ): bool {
	return in_array( $mode, [ 'download', 'header', 'local' ], true );
}

/**
 * Get the mode from the `sfp_mode` option. The default is `header`.
 *
 * @return string The mode.
 */
function sfp_get_mode(): string {
	static $mode = null;

	if ( null === $mode ) {
		$mode = get_option( 'sfp_mode' );

		if ( ! is_string( $mode ) || '' === $mode ) {
			$mode = 'header';
		}
	}

	return $mode;
}

/**
 * Get the base URL of the remote uploads directory from the `sfp_url` option, with a trailing slash.
 *
 * @return string The URL, or an empty string if the option is not set.
 */
function sfp_get_base_url(): string {
	static $url = null;

	if ( null === $url ) {
		$url = get_option( 'sfp_url' );

		if ( is_string( $url ) && '' !== $url ) {
			$url = trailingslashit( $url );
		} else {
			$url = '';
		}
	}

	return $url;
}
