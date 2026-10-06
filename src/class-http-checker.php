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
 */
final class HTTP_Checker {
	/**
	 * Check a URL.
	 *
	 * @param string $url URL to check.
	 * @param int    $retry_count Existing retry count.
	 * @return array<string,mixed>
	 */
	public function check( string $url, int $retry_count = 0 ): array {
		$args = array(
			'timeout'     => 5,
			'redirection' => 0,
			'user-agent'  => 'ContentLinkHealth/' . ADTODO_LINKPROBE_VERSION . '; ' . home_url( '/' ),
		);

		$response = wp_safe_remote_head( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $this->retry_result( $response->get_error_message(), $retry_count );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 403, 405 ), true ) ) {
			$args['limit_response_size'] = 65536;
			$args['headers']             = array( 'Range' => 'bytes=0-65535' );
			$response                    = wp_safe_remote_get( $url, $args );
			if ( is_wp_error( $response ) ) {
				return $this->retry_result( $response->get_error_message(), $retry_count );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
		}

		$location = wp_remote_retrieve_header( $response, 'location' );
		$location = is_string( $location ) ? $location : '';

		if ( $code >= 200 && $code < 300 ) {
			return $this->result( 'ok', $code, '', __( 'The URL responded successfully.', 'upaccn-content-link-health-check' ), $retry_count );
		}

		if ( $code >= 300 && $code < 400 ) {
			return $this->result( 'redirect', $code, $location, __( 'The URL redirects. Review the source content if you want a direct link.', 'upaccn-content-link-health-check' ), $retry_count );
		}

		if ( in_array( $code, array( 404, 410 ), true ) ) {
			return $this->result( 'broken', $code, '', __( 'The server reports that this resource is not available.', 'upaccn-content-link-health-check' ), $retry_count );
		}

		if ( in_array( $code, array( 401, 403, 408, 425, 429 ), true ) || $code >= 500 ) {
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
			'redirect_url' => $redirect_url,
			'message'      => $message,
			'retry_count'  => $retry_count,
		);
	}
}
