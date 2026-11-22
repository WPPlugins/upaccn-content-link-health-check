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
	 * Link repository.
	 *
	 * @var Link_Repository|null
	 */
	private ?Link_Repository $repository = null;

	/**
	 * Scan runner.
	 *
	 * @var Scan_Runner|null
	 */
	private ?Scan_Runner $runner = null;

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
		$pro_notice = new Pro_Notice();
		$admin      = new Admin_Page( $repository, $runner, $pro_notice );

		$admin->register();
		$pro_notice->register();

		$this->repository = $repository;
		$this->runner     = $runner;

		/**
		 * Fires after the free plugin has registered its services.
		 *
		 * @since 1.0.0
		 *
		 * @param Plugin $plugin Plugin instance; use repository() and runner().
		 */
		do_action( 'linkprobe_loaded', $this );
	}

	/**
	 * Link repository used by the admin screen (add-on API).
	 *
	 * @since 1.0.0
	 * @return Link_Repository|null
	 */
	public function repository(): ?Link_Repository {
		return $this->repository;
	}

	/**
	 * Scan runner used by the admin screen (add-on API).
	 *
	 * @since 1.0.0
	 * @return Scan_Runner|null
	 */
	public function runner(): ?Scan_Runner {
		return $this->runner;
	}

	/**
	 * Prevent direct construction.
	 */
	private function __construct() {}
}
