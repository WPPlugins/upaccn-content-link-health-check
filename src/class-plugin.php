<?php
/**
 * Main plugin service.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin coordinator.
 */
final class Plugin {
	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Get the plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register plugin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$repository = new Link_Repository();
		$scanner    = new Content_Scanner( new URL_Normalizer(), $repository );
		$checker    = new HTTP_Checker();
		$runner     = new Scan_Runner( $repository, $scanner, $checker );
		$admin      = new Admin_Page( $repository, $runner );

		$admin->register();
	}

	/**
	 * Prevent direct construction.
	 */
	private function __construct() {}
}
