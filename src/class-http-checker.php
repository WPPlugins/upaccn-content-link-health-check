<?php
/**
 * Retry-aware HTTP diagnostics.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks one URL without treating transient network evidence as a hard break.
 *
 * Redirects are followed one hop at a time through wp_safe_remote_head(), so
 * every hop is validated against private and local addresses, and the final
 * destination decides the result: a redirect that ends on a missing page is
 * reported as Broken, not as a harmless redirect.
 */
final class HTTP_Checker {
	/**
	 * Most redirect hops followed before giving up.
	 */
	public const MAX_HOPS = 5;

	/**
	 * Seconds one URL may spend on network requests, redirects included.
	 */
	private const TIME_BUDGET = 10.0;

	/**
	 * Check a URL.
	 *
	 * @param string $url URL to check.
	 * @param int    $retry_count Existing retry count.
	 * @return array<string,mixed>
	 */
	public function check( string $url, int $retry_count = 0 ): array {
		$started = microtime( true );
		$probe   = $this->probe( $url );
		if ( is_wp_error( $probe ) ) {
			return $this->retry_result( $probe->get_error_message(), $retry_count );
		}

		$code = $probe['code'];
		if ( $code < 300 || $code >= 400 ) {
			return $this->classify( $code, $retry_count );
		}

		$first_code = $code;
		$current    = $url;
		$location   = $probe['location'];
		$seen       = array( $url => true );
		$hops       = 0;

		while ( $code >= 300 && $code < 400 ) {
			if ( '' === $location ) {
				return $this->result( 'unknown', $first_code, '', __( 'The URL redirects but does not say where to. Open it in a browser to see where it goes.', 'upaccn-content-link-health-check' ), $retry_count );
			}

			$next = self::resolve_location( $location, $current );
			++$hops;

			if ( '' === $next ) {
				return $this->result( 'unknown', $first_code, '', __( 'The URL redirects to an address that cannot be read. Open it in a browser to see where it goes.', 'upaccn-content-link-health-check' ), $retry_count );
			}

			if ( isset( $seen[ $next ] ) ) {
				return $this->result( 'unknown', $first_code, $next, __( 'The URL redirects in a loop and never reaches a page. Visitors see an error.', 'upaccn-content-link-health-check' ), $retry_count );
			}

			if ( $hops > self::MAX_HOPS ) {
				return $this->result(
					'unknown',
					$first_code,
					$current,
					sprintf(
						/* translators: %d: maximum number of redirects followed. */
						__( 'The URL redirects more than %d times. Link straight to the final page instead.', 'upaccn-content-link-health-check' ),
						self::MAX_HOPS
					),
					$retry_count
				);
			}

			if ( microtime( true ) - $started > self::TIME_BUDGET ) {
				return $this->result( 'retry', $first_code, $next, __( 'The redirects took too long to follow. Recheck before treating it as broken.', 'upaccn-content-link-health-check' ), $retry_count + 1 );
			}

			$seen[ $next ] = true;
			$current       = $next;
			$probe         = $this->probe( $current );
			if ( is_wp_error( $probe ) ) {
				return $this->result(
					'retry',
					$first_code,
					$current,
					sprintf(
						/* translators: %s: network error message. */
						__( 'The URL redirects, but the destination could not be reached: %s Recheck before treating it as broken.', 'upaccn-content-link-health-check' ),
						$probe->get_error_message()
					),
					$retry_count + 1
				);
			}

			$code     = $probe['code'];
			$location = $probe['location'];
		}

		return $this->classify_redirect_destination( $first_code, $code, $current, $hops, $retry_count );
	}

	/**
	 * Classify a direct (non-redirect) response.
	 *
	 * @param int $code HTTP status code.
	 * @param int $retry_count Existing retry count.
	 * @return array<string,mixed>
	 */
	private function classify( int $code, int $retry_count ): array {
		if ( $code >= 200 && $code < 300 ) {
			return $this->result( 'ok', $code, '', __( 'The URL responded successfully.', 'upaccn-content-link-health-check' ), $retry_count );
		}

		if ( in_array( $code, array( 404, 410 ), true ) ) {
			return $this->result( 'broken', $code, '', __( 'The server reports that this page does not exist. Update or remove the link.', 'upaccn-content-link-health-check' ), $retry_count );
		}

		if ( $this->is_retry_code( $code ) ) {
			return $this->result(
				'retry',
				$code,
				'',
				__( 'This response can be caused by authentication, rate limiting, bot protection, or a temporary server problem. Recheck before treating it as broken.', 'upaccn-content-link-health-check' ),
				$retry_count + 1
			);
		}

		return $this->result( 'unknown', $code, '', __( 'The response is unusual and needs manual review.', 'upaccn-content-link-health-check' ), $retry_count );
	}

	/**
	 * Classify the page a redirect chain ends on.
	 *
	 * @param int    $first_code First redirect status code.
	 * @param int    $code Final status code.
	 * @param string $destination Final URL.
	 * @param int    $hops Redirects followed.
	 * @param int    $retry_count Existing retry count.
	 * @return array<string,mixed>
	 */
	private function classify_redirect_destination( int $first_code, int $code, string $destination, int $hops, int $retry_count ): array {
		if ( $code >= 200 && $code < 300 ) {
			return $this->result(
				'redirect',
				$first_code,
				$destination,
				1 === $hops
					? __( 'The URL redirects to a working page. Link to the destination directly to save visitors a hop.', 'upaccn-content-link-health-check' )
					: sprintf(
						/* translators: %d: number of redirects. */
						__( 'The URL redirects %d times before reaching a working page. Link to the destination directly.', 'upaccn-content-link-health-check' ),
						$hops
					),
				$retry_count
			);
		}

		if ( in_array( $code, array( 404, 410 ), true ) ) {
			return $this->result(
				'broken',
				$code,
				$destination,
				sprintf(
					/* translators: %d: HTTP status code of the destination. */
					__( 'The URL redirects to a page that does not exist (HTTP %d). Update or remove the link.', 'upaccn-content-link-health-check' ),
					$code
				),
				$retry_count
			);
		}

		if ( $this->is_retry_code( $code ) ) {
			return $this->result(
				'retry',
				$code,
				$destination,
				sprintf(
					/* translators: %d: HTTP status code of the destination. */
					__( 'The URL redirects to a page that answered HTTP %d, which is often temporary. Recheck before treating it as broken.', 'upaccn-content-link-health-check' ),
					$code
				),
				$retry_count + 1
			);
		}

		return $this->result( 'unknown', $code, $destination, __( 'The URL redirects to a page with an unusual response that needs manual review.', 'upaccn-content-link-health-check' ), $retry_count );
	}

	/**
	 * Absolute URL of a redirect target.
	 *
	 * A protocol-relative or absolute Location names its own host, so nothing of the
	 * current URL's path is kept; WP_Http::make_absolute_url() keeps the old path for
	 * a protocol-relative Location without one.
	 *
	 * @param string $location Location header value.
	 * @param string $current  URL that redirected.
	 * @return string
	 */
	private static function resolve_location( string $location, string $current ): string {
		if ( 0 === strpos( $location, '//' ) ) {
			$scheme = (string) wp_parse_url( $current, PHP_URL_SCHEME );
			return '' !== $scheme ? $scheme . ':' . $location : '';
		}
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $location ) ) {
			return $location;
		}
		return \WP_Http::make_absolute_url( $location, $current );
	}

	/**
	 * Request one URL without following redirects.
	 *
	 * HEAD comes first. Servers that refuse HEAD, or answer it with a missing
	 * page while GET works, get a small ranged GET so a working page is never
	 * reported as broken.
	 *
	 * @param string $url URL.
	 * @return array{code:int,location:string}|\WP_Error
	 */
	private function probe( string $url ) {
		$args = array(
			'timeout'     => 5,
			'redirection' => 0,
			'user-agent'  => 'ContentLinkHealth/' . ADTODO_LINKPROBE_VERSION . '; ' . home_url( '/' ),
		);

		$response = wp_safe_remote_head( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 403, 404, 405, 410, 501 ), true ) ) {
			$args['limit_response_size'] = 65536;
			$args['headers']             = array( 'Range' => 'bytes=0-65535' );
			$get                         = wp_safe_remote_get( $url, $args );
			// A GET that fails (for example a timeout) proves nothing about the page: retry later rather than trust the HEAD answer.
			if ( is_wp_error( $get ) ) {
				return $get;
			}
			$response = $get;
			$code     = (int) wp_remote_retrieve_response_code( $response );
		}

		$location = wp_remote_retrieve_header( $response, 'location' );

		return array(
			'code'     => $code,
			'location' => is_string( $location ) ? trim( $location ) : '',
		);
	}

	/**
	 * Whether a status code usually means "try again later".
	 *
	 * @param int $code HTTP status code.
	 * @return bool
	 */
	private function is_retry_code( int $code ): bool {
		return in_array( $code, array( 401, 403, 408, 425, 429 ), true ) || $code >= 500;
	}

	/**
	 * Create a retry result for a network error.
	 *
	 * @param string $message Error message.
	 * @param int    $retry_count Existing retry count.
	 * @return array<string,mixed>
	 */
	private function retry_result( string $message, int $retry_count ): array {
		return $this->result(
			'retry',
			0,
			'',
			sprintf(
				/* translators: %s: network error message. */
				__( 'Network check could not complete: %s Recheck before treating it as broken.', 'upaccn-content-link-health-check' ),
				$message
			),
			$retry_count + 1
		);
	}

	/**
	 * Normalize a result payload.
	 *
	 * @param string $status Status.
	 * @param int    $http_code HTTP status code.
	 * @param string $redirect_url Redirect target.
	 * @param string $message Explanation.
	 * @param int    $retry_count Retry count.
	 * @return array<string,mixed>
	 */
	private function result( string $status, int $http_code, string $redirect_url, string $message, int $retry_count ): array {
		return array(
			'status'       => $status,
			'http_code'    => $http_code,
			'redirect_url' => '' !== $redirect_url ? esc_url_raw( $redirect_url ) : '',
			'message'      => $message,
			'retry_count'  => $retry_count,
		);
	}
}
