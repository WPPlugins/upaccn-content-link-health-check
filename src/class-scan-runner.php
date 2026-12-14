<?php
/**
 * Incremental scan orchestration.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Processes discovery and HTTP checks in short browser-driven batches.
 */
final class Scan_Runner {
	private const STATE_OPTION = 'linkprobe_scan_state';

	/**
	 * Link repository.
	 *
	 * @var Link_Repository
	 */
	private Link_Repository $repository;

	/**
	 * Content scanner.
	 *
	 * @var Content_Scanner
	 */
	private Content_Scanner $scanner;

	/**
	 * HTTP checker.
	 *
	 * @var HTTP_Checker
	 */
	private HTTP_Checker $checker;

	/**
	 * URLs the site owner ignores.
	 *
	 * @var Ignore_List
	 */
	private Ignore_List $ignored;

	/**
	 * Constructor.
	 *
	 * @param Link_Repository  $repository Repository.
	 * @param Content_Scanner  $scanner Content scanner.
	 * @param HTTP_Checker     $checker HTTP checker.
	 * @param Ignore_List|null $ignored Ignored URLs (since 2.0.0).
	 */
	public function __construct( Link_Repository $repository, Content_Scanner $scanner, HTTP_Checker $checker, ?Ignore_List $ignored = null ) {
		$this->repository = $repository;
		$this->scanner    = $scanner;
		$this->checker    = $checker;
		$this->ignored    = $ignored ?? new Ignore_List();
	}

	/**
	 * Start a fresh scan.
	 *
	 * @return array<string,mixed>
	 */
	public function start(): array {
		$this->repository->reset();
		$state = array(
			'phase'       => 'discover',
			'page'        => 1,
			'posts_seen'  => 0,
			'links_found' => 0,
			'started_at'  => time(),
		);
		update_option( self::STATE_OPTION, $state, false );
		return $this->snapshot( $state );
	}

	/**
	 * Process one bounded batch.
	 *
	 * @return array<string,mixed>
	 */
	public function process(): array {
		$state = $this->state();

		if ( 'discover' === $state['phase'] ) {
			$state = $this->discover_batch( $state );
		} elseif ( 'check' === $state['phase'] ) {
			$state = $this->check_batch( $state );
		}

		update_option( self::STATE_OPTION, $state, false );
		return $this->snapshot( $state );
	}

	/**
	 * Recheck one stored URL immediately.
	 *
	 * @param int $link_id Link ID.
	 * @return bool
	 */
	public function recheck( int $link_id ): bool {
		$row = $this->repository->find( $link_id );
		if ( null === $row || empty( $row['url'] ) ) {
			return false;
		}

		$this->repository->save_result( $link_id, $this->check_url( (string) $row['url'], isset( $row['retry_count'] ) ? absint( $row['retry_count'] ) : 0 ) );
		return true;
	}

	/**
	 * Ignore one stored URL in this and every later scan.
	 *
	 * @since 2.0.0
	 * @param int $link_id Link ID.
	 * @return bool
	 */
	public function ignore( int $link_id ): bool {
		$row = $this->repository->find( $link_id );
		if ( null === $row || empty( $row['url'] ) || ! $this->ignored->add( (string) $row['url'] ) ) {
			return false;
		}
		$this->repository->save_result( $link_id, $this->ignored_result() );
		return true;
	}

	/**
	 * Stop ignoring one stored URL and check it again now.
	 *
	 * @since 2.0.0
	 * @param int $link_id Link ID.
	 * @return bool
	 */
	public function restore( int $link_id ): bool {
		$row = $this->repository->find( $link_id );
		if ( null === $row || empty( $row['url'] ) ) {
			return false;
		}
		$this->ignored->remove( (string) $row['url'] );
		return $this->recheck( $link_id );
	}

	/**
	 * Check a URL unless the site owner ignores it.
	 *
	 * @param string $url URL.
	 * @param int    $retry_count Existing retry count.
	 * @return array<string,mixed>
	 */
	private function check_url( string $url, int $retry_count ): array {
		if ( $this->ignored->has( $url ) ) {
			return $this->ignored_result();
		}
		return $this->checker->check( $url, $retry_count );
	}

	/**
	 * Result stored for an ignored URL.
	 *
	 * @return array<string,mixed>
	 */
	private function ignored_result(): array {
		return array(
			'status'       => 'ignored',
			'http_code'    => 0,
			'redirect_url' => '',
			'message'      => __( 'You chose to ignore this URL. It is not checked until you stop ignoring it.', 'upaccn-content-link-health-check' ),
			'retry_count'  => 0,
		);
	}

	/**
	 * Whether a scan is currently in progress.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public function is_running(): bool {
		$state = $this->state();
		return in_array( $state['phase'], array( 'discover', 'check' ), true );
	}

	/**
	 * Current state for UI rendering.
	 *
	 * @return array<string,mixed>
	 */
	public function current(): array {
		return $this->snapshot( $this->state() );
	}

	/**
	 * Discover one page of posts.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function discover_batch( array $state ): array {
		$post_types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$query      = new \WP_Query(
			array(
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'fields'                 => 'ids',
				'posts_per_page'         => 20,
				'paged'                  => absint( $state['page'] ),
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$post_ids = is_array( $query->posts ) ? $query->posts : array();
		if ( empty( $post_ids ) ) {
			// Every public URL is now stored: forget ignored URLs that are no longer in published content.
			$this->ignored->prune( $this->repository );
			$state['phase'] = 'check';
			return $state;
		}

		foreach ( $post_ids as $post_id ) {
			$state['links_found'] = absint( $state['links_found'] ) + $this->scanner->discover_post( absint( $post_id ) );
			$state['posts_seen']  = absint( $state['posts_seen'] ) + 1;
		}

		$state['page'] = absint( $state['page'] ) + 1;
		return $state;
	}

	/**
	 * Check a small URL batch.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function check_batch( array $state ): array {
		$rows = $this->repository->pending( 3 );
		if ( empty( $rows ) ) {
			$state['phase']       = 'done';
			$state['finished_at'] = time();
			$state['counts']      = $this->repository->counts();

			/**
			 * Fires once when a full scan has checked every discovered URL.
			 *
			 * Stable extension point for add-ons (history, alerts, exports).
			 *
			 * @since 1.0.0
			 *
			 * @param array<string,mixed> $state Final scan state including counts.
			 */
			do_action( 'linkprobe_scan_completed', $state );
			return $state;
		}

		foreach ( $rows as $row ) {
			$link_id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			$url     = isset( $row['url'] ) ? (string) $row['url'] : '';
			if ( $link_id < 1 || '' === $url ) {
				continue;
			}

			$this->repository->save_result( $link_id, $this->check_url( $url, isset( $row['retry_count'] ) ? absint( $row['retry_count'] ) : 0 ) );
		}

		return $state;
	}

	/**
	 * Read state with safe defaults.
	 *
	 * @return array<string,mixed>
	 */
	private function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $state ) || empty( $state['phase'] ) ) {
			return array(
				'phase'       => 'idle',
				'page'        => 1,
				'posts_seen'  => 0,
				'links_found' => 0,
			);
		}

		return $state;
	}

	/**
	 * Add current counts to a state payload.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function snapshot( array $state ): array {
		$state['counts'] = $this->repository->counts();
		return $state;
	}
}
