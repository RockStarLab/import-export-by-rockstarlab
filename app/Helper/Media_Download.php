<?php
/**
 * Download of a media URL found in an import file.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * One download path for every importer (posts, ACF fields, products, users).
 *
 * WordPress refuses URLs whose host points at this server or a private network ("A valid URL was
 * not provided."). On a development site images often live on another *.local / *.test /
 * *.localhost site, so only there the download is retried without that check. On any other site the
 * URL comes from someone else's file and the retry would let it reach internal hosts (SSRF).
 */
class Media_Download {

	/**
	 * Download a URL to a temporary file.
	 *
	 * @param string $url     URL.
	 * @param int    $timeout Timeout in seconds.
	 * @return string|\WP_Error Path to the temporary file, or the error.
	 */
	public static function fetch( $url, $timeout = 30 ) {
		if ( ! function_exists( 'download_url' ) ) { // Not loaded in WP-Cron, REST and front-end requests.
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$url = (string) $url;
		$tmp = download_url( $url, $timeout );
		if ( is_wp_error( $tmp ) && 'http_request_failed' === $tmp->get_error_code() && self::dev_host_allowed( $url ) ) {
			// The retry reaches the server, so its error (e.g. "Not Found") is the accurate one.
			$tmp = self::fetch_unrestricted( $url, $timeout );
		}
		return $tmp;
	}

	/**
	 * Whether a URL on a *.local / *.test / *.localhost host may skip the "unsafe URL" check:
	 * only on a local or development site, or when the filter allows it.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function dev_host_allowed( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || ! preg_match( '/\.(local|test|localhost)$/i', $host ) ) {
			return false;
		}
		/**
		 * Allow media downloads from *.local / *.test / *.localhost hosts on a site whose
		 * environment type is not local or development. Off by default.
		 *
		 * @param bool   $allow Whether to allow.
		 * @param string $url   URL.
		 */
		return in_array( wp_get_environment_type(), [ 'local', 'development' ], true ) || (bool) apply_filters( 'rsl_ie_allow_dev_hosts', false, $url );
	}

	/**
	 * Download without WordPress "unsafe URL" rejection and without following redirects.
	 *
	 * @param string $url     URL.
	 * @param int    $timeout Timeout in seconds.
	 * @return string|\WP_Error
	 */
	private static function fetch_unrestricted( $url, $timeout ) {
		$tmp = wp_tempnam( $url );
		if ( ! $tmp ) {
			return new \WP_Error( 'rsl_ie_temp_file_failed', __( 'Could not create a temporary file for download.', 'import-export-by-rockstarlab' ) );
		}
		$response = wp_remote_get(
			$url,
			[
				'timeout'            => absint( $timeout ),
				'stream'             => true,
				'filename'           => $tmp,
				'reject_unsafe_urls' => false,
				'redirection'        => 0,
			]
		);
		if ( is_wp_error( $response ) ) {
			wp_delete_file( $tmp );
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			wp_delete_file( $tmp );
			/* translators: %d: HTTP status code. */
			return new \WP_Error( 'rsl_ie_download_failed', sprintf( __( 'Download failed with HTTP %d', 'import-export-by-rockstarlab' ), $code ) );
		}
		return $tmp;
	}
}
