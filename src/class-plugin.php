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
		Installer::maybe_upgrade();

		$repository = new Link_Repository();
		$scanner    = new Content_Scanner( new URL_Normalizer(), $repository );
		$checker    = new HTTP_Checker();
		$ignored    = new Ignore_List();
		$runner     = new Scan_Runner( $repository, $scanner, $checker, $ignored );
		$pro_notice = new Pro_Notice();
		$handoff    = new Handoff_Builder( $repository );
		$admin      = new Admin_Page( $repository, $runner, $pro_notice, $handoff );

		$admin->register();
		$pro_notice->register();

		add_action(
			'save_post',
			static function ( $post_id, $post ) use ( $repository, $scanner, $ignored ): void {
				if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
					return;
				}
				// Only public posts are scanned. When a post gets a password, is made
				// private or stops being published, drop its stored links at once and
				// forget ignored URLs found only in it: both the URLs stored from its
				// earlier content and the URLs in the content just saved.
				if ( 'publish' === $post->post_status && '' === (string) $post->post_password ) {
					return;
				}
				$urls = array_merge( $repository->urls_for_post( (int) $post_id ), $scanner->urls_in_post( (int) $post_id ) );
				$repository->purge_protected( (int) $post_id );
				$ignored->forget_unless_stored( array_values( array_unique( $urls ) ), $repository );
			},
			10,
			2
		);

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
