<?php
/**
 * URLs the site owner chose to ignore.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps ignored URLs across fresh scans, which empty the result tables.
 *
 * @since 2.0.0
 */
final class Ignore_List {
	public const OPTION = 'linkprobe_ignored_urls';

	/**
	 * Most URLs kept, so the option stays small.
	 */
	public const MAX = 1000;

	/**
	 * Whether a URL is ignored.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public function has( string $url ): bool {
		return isset( $this->all()[ $this->key( $url ) ] );
	}

	/**
	 * Ignore a URL.
	 *
	 * @param string $url URL.
	 * @return bool False when the list is full.
	 */
	public function add( string $url ): bool {
		$urls = $this->all();
		$key  = $this->key( $url );
		if ( isset( $urls[ $key ] ) ) {
			return true;
		}
		if ( count( $urls ) >= self::MAX ) {
			return false;
		}
		$urls[ $key ] = $url;
		update_option( self::OPTION, $urls, false );
		return true;
	}

	/**
	 * Stop ignoring a URL.
	 *
	 * @param string $url URL.
	 * @return void
	 */
	public function remove( string $url ): void {
		$urls = $this->all();
		unset( $urls[ $this->key( $url ) ] );
		update_option( self::OPTION, $urls, false );
	}

	/**
	 * Ignored URLs keyed by hash.
	 *
	 * @return array<string,string>
	 */
	public function all(): array {
		$urls = get_option( self::OPTION, array() );
		if ( ! is_array( $urls ) ) {
			return array();
		}
		return array_filter( $urls, 'is_string' );
	}

	/**
	 * Forget the given URLs unless a stored link still comes from public content.
	 *
	 * Called when a post stops being public, so its URLs are not kept in the
	 * ignore list after its links were purged.
	 *
	 * @since 2.0.0
	 * @param string[]        $urls       Normalized URLs.
	 * @param Link_Repository $repository Link repository.
	 * @return void
	 */
	public function forget_unless_stored( array $urls, Link_Repository $repository ): void {
		$stored = $this->all();
		$drop   = array();
		foreach ( $urls as $url ) {
			$key = $this->key( (string) $url );
			if ( isset( $stored[ $key ] ) ) {
				$drop[] = $key;
			}
		}
		$this->drop( $drop, $repository );
	}

	/**
	 * Forget every ignored URL that a completed scan no longer found in published content.
	 *
	 * @since 2.0.0
	 * @param Link_Repository $repository Link repository holding a completed scan.
	 * @return void
	 */
	public function prune( Link_Repository $repository ): void {
		$this->drop( array_keys( $this->all() ), $repository );
	}

	/**
	 * Remove the given keys whose URL has no stored link.
	 *
	 * @param string[]        $keys       Keys to consider.
	 * @param Link_Repository $repository Link repository.
	 * @return void
	 */
	private function drop( array $keys, Link_Repository $repository ): void {
		if ( array() === $keys ) {
			return;
		}
		$keep = array_flip( $repository->existing_hashes( $keys ) );
		$urls = $this->all();
		$left = $urls;
		foreach ( $keys as $key ) {
			if ( ! isset( $keep[ $key ] ) ) {
				unset( $left[ $key ] );
			}
		}
		if ( count( $left ) !== count( $urls ) ) {
			update_option( self::OPTION, $left, false );
		}
	}

	/**
	 * Stable key for a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function key( string $url ): string {
		return hash( 'sha256', $url );
	}
}
