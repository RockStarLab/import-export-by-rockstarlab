<?php
/**
 * Outgoing requests to user-entered addresses: own check of every IP of the host and a
 * connection pinned to the checked IP (no DNS rebinding between the check and the request).
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Same rules as the PRO HTTP POST destination (T-116). PRO keeps its own copy, so a PRO
 * version older or newer than this FREE version never depends on this class.
 */
class Safe_Remote {

	/**
	 * Addresses no request may go to outside local/development sites (CIDR). Checked by the
	 * plugin itself for every A and AAAA address of the host, so the result does not depend on
	 * the WordPress or PHP version or on the filter http_request_host_is_external.
	 */
	const BLOCKED_RANGES = [
		'0.0.0.0/8',          // "This" network.
		'10.0.0.0/8',         // Private.
		'100.64.0.0/10',      // Carrier-grade NAT (also cloud metadata such as 100.100.100.200).
		'127.0.0.0/8',        // Loopback.
		'169.254.0.0/16',     // Link-local, cloud metadata 169.254.169.254.
		'172.16.0.0/12',      // Private.
		'192.0.0.0/24',       // IETF protocol assignments.
		'192.0.2.0/24',       // Documentation.
		'192.88.99.0/24',     // 6to4 relay.
		'192.168.0.0/16',     // Private.
		'198.18.0.0/15',      // Benchmarking.
		'198.51.100.0/24',    // Documentation.
		'203.0.113.0/24',     // Documentation.
		'224.0.0.0/3',        // Multicast, reserved and broadcast.
		'::/127',             // Unspecified and loopback.
		'100::/64',           // Discard.
		'2001::/23',          // IETF protocol assignments, Teredo.
		'2001:db8::/32',      // Documentation.
		'2002::/16',          // 6to4 (carries an IPv4 address).
		'fc00::/7',           // Unique local.
		'fe80::/10',          // Link-local.
		'fec0::/10',          // Site-local (deprecated).
		'ff00::/8',           // Multicast.
	];

	/**
	 * Name resolver used instead of DNS (tests only).
	 *
	 * @var callable|null
	 */
	private static $resolver = null;

	/**
	 * Replace DNS in tests. Not for production code.
	 *
	 * @internal
	 * @param callable|null $resolver Gets a host, returns its IP addresses (string[]); null uses DNS.
	 */
	public static function testing( $resolver = null ) {
		self::$resolver = is_callable( $resolver ) ? $resolver : null;
	}

	/**
	 * Whether an IP address may receive a request: a valid IPv4 or IPv6 address outside
	 * BLOCKED_RANGES; an IPv4 address inside IPv6 (::ffff:a.b.c.d, ::a.b.c.d, 64:ff9b::a.b.c.d)
	 * is checked as IPv4.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		$bin = is_string( $ip ) && filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
		if ( false === $bin ) {
			return false;
		}
		if ( 16 === strlen( $bin ) ) {
			$prefix = substr( $bin, 0, 12 );
			if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix || "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix || ( str_repeat( "\0", 12 ) === $prefix && "\0\0\0\0" !== substr( $bin, 12 ) && "\0\0\0\1" !== substr( $bin, 12 ) ) ) {
				$bin = substr( $bin, 12 );
			}
		}
		foreach ( self::BLOCKED_RANGES as $range ) {
			list( $net, $bits ) = explode( '/', $range );
			$net = inet_pton( $net );
			if ( strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bytes = intdiv( (int) $bits, 8 );
			$rest  = (int) $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
				continue;
			}
			if ( 0 === $rest || ( ord( $bin[ $bytes ] ) >> ( 8 - $rest ) ) === ( ord( $net[ $bytes ] ) >> ( 8 - $rest ) ) ) {
				return false;
			}
		}
		return (bool) filter_var( inet_ntop( $bin ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * All A and AAAA addresses of a host (an IP literal is its own address).
	 *
	 * @param string $host Host name or IP.
	 * @return string[]
	 */
	private static function lookup( $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return [ $host ];
		}
		if ( self::$resolver ) {
			return array_values( array_filter( array_map( 'strval', (array) call_user_func( self::$resolver, $host ) ) ) );
		}
		$ips = gethostbynamel( $host );
		$ips = is_array( $ips ) ? $ips : [];
		if ( function_exists( 'dns_get_record' ) ) {
			// dns_get_record() warns when the DNS server does not answer; no AAAA is then the answer.
			set_error_handler( '__return_true' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored right below.
			$aaaa = dns_get_record( $host, DNS_AAAA );
			restore_error_handler();
			foreach ( is_array( $aaaa ) ? $aaaa : [] as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * Resolve a host and check every address it has.
	 *
	 * @param string $host Host name or IP.
	 * @return string[]|\WP_Error Public addresses, IPv4 first; rsl_ie_remote_not_found when the
	 *                            host has none, rsl_ie_remote_private when any address is not public.
	 */
	public static function resolve_public( $host ) {
		$host = strtolower( trim( (string) $host, '[]' ) );
		$ips  = '' === $host ? [] : self::lookup( $host );
		if ( ! $ips ) {
			return new \WP_Error( 'rsl_ie_remote_not_found', '' );
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return new \WP_Error( 'rsl_ie_remote_private', $ip );
			}
		}
		usort(
			$ips,
			static function ( $a, $b ) {
				return (int) (bool) filter_var( $a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) - (int) (bool) filter_var( $b, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
			}
		);
		return $ips;
	}

	/**
	 * Whether the host of an address is public: not localhost or a local name, not a numeric
	 * shorthand IP (2130706433, 0x7f000001, 127.1), and every A/AAAA address public.
	 *
	 * @param string $url Address.
	 * @return true|\WP_Error rsl_ie_remote_not_found or rsl_ie_remote_private.
	 */
	public static function check_host( $url ) {
		$host = strtolower( trim( (string) wp_parse_url( (string) $url, PHP_URL_HOST ), '[]' ) );
		if ( '' === $host ) {
			return new \WP_Error( 'rsl_ie_remote_not_found', '' );
		}
		if ( in_array( rtrim( $host, '.' ), [ 'localhost', 'localhost.localdomain' ], true ) || preg_match( '/\.(localhost|local|internal|lan|home\.arpa)\.?$/', $host ) ) {
			return new \WP_Error( 'rsl_ie_remote_private', $host );
		}
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) && preg_match( '/^(0x[0-9a-f]+|[0-9]+)(\.(0x[0-9a-f]+|[0-9]+))*$/i', $host ) ) {
			return new \WP_Error( 'rsl_ie_remote_private', $host );
		}
		$ips = self::resolve_public( $host );
		return is_wp_error( $ips ) ? $ips : true;
	}

	/**
	 * Resolve and check the host of an address once and choose the IP the request goes to.
	 *
	 * @param string $url Address.
	 * @return array|\WP_Error host, port, ip, scheme; rsl_ie_remote_no_curl without the cURL extension.
	 */
	public static function pin_target( $url ) {
		$parts  = wp_parse_url( (string) $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) );
		if ( '' === $host || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new \WP_Error( 'rsl_ie_remote_not_found', '' );
		}
		if ( ! function_exists( 'curl_init' ) ) {
			return new \WP_Error( 'rsl_ie_remote_no_curl', '' );
		}
		$checked = self::check_host( $url );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$ips = self::resolve_public( $host );
		if ( is_wp_error( $ips ) ) {
			return $ips;
		}
		return [
			'host'   => $host,
			'port'   => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
			'ip'     => $ips[0],
			'scheme' => $scheme,
		];
	}

	/**
	 * Point a cURL handle at the checked IP of a target and allow only the target's scheme.
	 *
	 * @param resource|\CurlHandle $handle cURL handle.
	 * @param array                $target From pin_target().
	 * @return bool Whether the options were set.
	 */
	public static function pin_handle( $handle, array $target ) {
		$ip = false !== strpos( $target['ip'], ':' ) ? '[' . $target['ip'] . ']' : $target['ip'];
		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Only the Requests cURL handle can be pinned.
		// An IP literal is not resolved by cURL; a host name goes to the checked IP only.
		$ok = filter_var( $target['host'], FILTER_VALIDATE_IP ) ? true : curl_setopt( $handle, CURLOPT_RESOLVE, [ $target['host'] . ':' . $target['port'] . ':' . $ip ] );
		if ( defined( 'CURLOPT_PROTOCOLS' ) ) {
			$proto = 'https' === $target['scheme'] ? CURLPROTO_HTTPS : CURLPROTO_HTTP;
			$ok    = curl_setopt( $handle, CURLOPT_PROTOCOLS, $proto ) && $ok;
			$ok    = curl_setopt( $handle, CURLOPT_REDIR_PROTOCOLS, $proto ) && $ok;
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt
		return $ok;
	}

	/**
	 * POST to a user-entered address: the host is resolved and checked now, and the request
	 * goes to the checked IP (CURLOPT_RESOLVE), so DNS cannot point it elsewhere in between.
	 * Redirects are not followed. A response from a transport other than cURL (not pinned) is refused.
	 *
	 * @param string $url  Address.
	 * @param array  $args Request arguments for wp_safe_remote_post().
	 * @return array|\WP_Error rsl_ie_remote_private, rsl_ie_remote_not_found, rsl_ie_remote_no_curl,
	 *                         rsl_ie_remote_pin or a transport error.
	 */
	public static function post( $url, array $args ) {
		$target = self::pin_target( $url );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$pinned = false;
		$hook   = static function ( $handle, $parsed_args, $hook_url ) use ( $target, &$pinned ) {
			if ( strtolower( trim( (string) wp_parse_url( (string) $hook_url, PHP_URL_HOST ), '[]' ) ) === $target['host'] ) {
				$pinned = self::pin_handle( $handle, $target );
			}
		};
		add_action( 'http_api_curl', $hook, PHP_INT_MAX, 3 );
		$response = wp_safe_remote_post( $url, array_merge( $args, [ 'redirection' => 0 ] ) );
		remove_action( 'http_api_curl', $hook, PHP_INT_MAX );
		if ( ! $pinned && ! is_wp_error( $response ) ) {
			// Answered by a transport other than cURL, which resolves the name on its own.
			return new \WP_Error( 'rsl_ie_remote_pin', '' );
		}
		return $response;
	}
}
