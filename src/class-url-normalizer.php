<?php
/**
 * URL normalization.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts content href values into safe HTTP(S) URLs.
 */
final class URL_Normalizer {
	/**
	 * Normalize a raw href.
	 *
	 * @param string $raw_url Raw href value.
	 * @param string $base_url Source document URL used to resolve relative hrefs.
	 * @return string|null
	 */
	public function normalize( string $raw_url, string $base_url ): ?string {
		$raw_url = trim( html_entity_decode( $raw_url, ENT_QUOTES, 'UTF-8' ) );

		if ( '' === $raw_url || '#' === $raw_url[0] ) {
			return null;
		}

		if ( preg_match( '#^(mailto|tel|javascript|data):#i', $raw_url ) ) {
			return null;
		}

		$raw_url = preg_replace( '/#.*$/', '', $raw_url );
		if ( ! is_string( $raw_url ) || '' === $raw_url ) {
			return null;
		}

		if ( ! preg_match( '#^https?://#i', $raw_url ) ) {
			$raw_url = \WP_Http::make_absolute_url( $raw_url, $base_url );
			if ( '' === $raw_url ) {
				return null;
			}
		}

		$scheme = wp_parse_url( $raw_url, PHP_URL_SCHEME );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return null;
		}

		$validated = wp_http_validate_url( $raw_url );
		return is_string( $validated ) ? esc_url_raw( $validated ) : null;
	}
}
