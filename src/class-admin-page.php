<?php
/**
 * Content Link Health admin experience.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders Tools → Content Link Health and owns scan AJAX actions.
 */
final class Admin_Page {
	private const PAGE_SLUG = 'linkprobe';
	private const NONCE     = 'linkprobe_scan';
	private const PER_PAGE  = 50;

	/**
	 * Link repository.
	 *
	 * @var Link_Repository
	 */
	private Link_Repository $repository;

	/**
	 * Scan runner.
	 *
	 * @var Scan_Runner
	 */
	private Scan_Runner $runner;

	/**
	 * Optional Pro add-on information card.
	 *
	 * @var Pro_Notice
	 */
	private Pro_Notice $pro_notice;

	/**
	 * Admin page hook suffix.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Link_Repository $repository Repository.
	 * @param Scan_Runner     $runner     Scan runner.
	 * @param Pro_Notice      $pro_notice Pro add-on information card.
	 */
	public function __construct( Link_Repository $repository, Scan_Runner $runner, Pro_Notice $pro_notice ) {
		$this->repository = $repository;
		$this->runner     = $runner;
		$this->pro_notice = $pro_notice;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_linkprobe_start_scan', array( $this, 'ajax_start_scan' ) );
		add_action( 'wp_ajax_linkprobe_process_batch', array( $this, 'ajax_process_batch' ) );
		add_action( 'wp_ajax_linkprobe_recheck', array( $this, 'ajax_recheck' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ADTODO_LINKPROBE_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Add Tools page.
	 *
	 * @return void
	 */
	public function add_page(): void {
		$hook = add_management_page(
			__( 'Content Link Health', 'upaccn-content-link-health-check' ),
			__( 'Content Link Health', 'upaccn-content-link-health-check' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		if ( is_string( $hook ) ) {
			$this->hook_suffix = $hook;
		}
	}

	/**
	 * Add direct Scan action to Plugins screen.
	 *
	 * @param array<int,string> $links Existing links.
	 * @return array<int,string>
	 */
	public function action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'tools.php?page=' . self::PAGE_SLUG ) ),
				esc_html__( 'Scan', 'upaccn-content-link-health-check' )
			)
		);

		return $links;
	}

	/**
	 * Enqueue page-only assets.
	 *
	 * @param string $hook_suffix Current hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'linkprobe-admin',
			plugins_url( 'assets/admin.css', ADTODO_LINKPROBE_FILE ),
			array(),
			ADTODO_LINKPROBE_VERSION
		);
		wp_enqueue_script(
			'linkprobe-admin',
			plugins_url( 'assets/admin.js', ADTODO_LINKPROBE_FILE ),
			array(),
			ADTODO_LINKPROBE_VERSION,
			true
		);

		wp_localize_script(
			'linkprobe-admin',
			'LinkProbeData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
					'starting' => __( 'Starting scan…', 'upaccn-content-link-health-check' ),
					'working'  => __( 'Scanning…', 'upaccn-content-link-health-check' ),
					'done'     => __( 'Scan complete. Refreshing results…', 'upaccn-content-link-health-check' ),
					'error'    => __( 'The scan request failed. You can safely start again.', 'upaccn-content-link-health-check' ),
				),
			)
		);
	}

	/**
	 * Render plugin page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'upaccn-content-link-health-check' ) );
		}

		$state   = $this->runner->current();
		$counts  = isset( $state['counts'] ) && is_array( $state['counts'] ) ? $state['counts'] : array();
		$filter  = $this->current_filter();
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination of an admin screen.
		$total   = $this->repository->count_results( $filter );
		$pages   = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged   = min( $paged, $pages );
		$results = $this->repository->results( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE, $filter );
		$running = $this->runner->is_running();
		?>
		<div class="wrap linkprobe-wrap">
			<div class="linkprobe-heading">
				<div>
					<h1><?php esc_html_e( 'Content Link Health', 'upaccn-content-link-health-check' ); ?></h1>
					<p class="description"><?php esc_html_e( 'Local, content-first link diagnostics. The plugin reports evidence; it never edits your posts or creates redirects.', 'upaccn-content-link-health-check' ); ?></p>
				</div>
				<div class="linkprobe-actions">
					<?php if ( $running ) : ?>
						<button type="button" class="button" id="linkprobe-resume-scan"><?php esc_html_e( 'Resume scan', 'upaccn-content-link-health-check' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button button-primary" id="linkprobe-start-scan"><?php esc_html_e( 'Start fresh scan', 'upaccn-content-link-health-check' ); ?></button>
				</div>
			</div>

			<div class="linkprobe-progress" id="linkprobe-progress" aria-live="polite">
				<?php echo esc_html( $this->state_label( $state ) ); ?>
			</div>

			<div class="linkprobe-metrics">
				<?php $this->metric( __( 'URLs', 'upaccn-content-link-health-check' ), $this->count( $counts, 'all' ) ); ?>
				<?php $this->metric( __( 'Broken', 'upaccn-content-link-health-check' ), $this->count( $counts, 'broken' ) ); ?>
				<?php $this->metric( __( 'Redirects', 'upaccn-content-link-health-check' ), $this->count( $counts, 'redirect' ) ); ?>
				<?php $this->metric( __( 'Retry first', 'upaccn-content-link-health-check' ), $this->count( $counts, 'retry' ) ); ?>
				<?php $this->metric( __( 'OK', 'upaccn-content-link-health-check' ), $this->count( $counts, 'ok' ) ); ?>
			</div>

			<div class="notice notice-info inline linkprobe-note"><p><?php esc_html_e( 'Only 404 and 410 are labeled Broken. Authentication failures, rate limits, server errors and network failures are labeled Retry first to reduce false positives.', 'upaccn-content-link-health-check' ); ?></p></div>

			<section class="linkprobe-panel">
				<h2><?php esc_html_e( 'Results', 'upaccn-content-link-health-check' ); ?></h2>
				<?php $this->render_filters( $filter, $counts ); ?>
				<?php if ( empty( $results ) ) : ?>
					<p><?php echo esc_html( $this->count( $counts, 'all' ) > 0 ? __( 'No URLs match this filter.', 'upaccn-content-link-health-check' ) : __( 'No checked URLs yet. Start a scan to discover links in published content.', 'upaccn-content-link-health-check' ) ); ?></p>
				<?php else : ?>
					<div class="linkprobe-table-scroll">
						<table class="widefat striped linkprobe-table">
							<thead><tr>
								<th><?php esc_html_e( 'Status', 'upaccn-content-link-health-check' ); ?></th>
								<th><?php esc_html_e( 'URL', 'upaccn-content-link-health-check' ); ?></th>
								<th><?php esc_html_e( 'Evidence', 'upaccn-content-link-health-check' ); ?></th>
								<th><?php esc_html_e( 'Used in', 'upaccn-content-link-health-check' ); ?></th>
								<th><?php esc_html_e( 'Action', 'upaccn-content-link-health-check' ); ?></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $results as $row ) : ?>
								<?php $this->result_row( $row ); ?>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<?php $this->render_pagination( $filter, $paged, $pages, $total ); ?>
				<?php endif; ?>
			</section>
			<?php $this->pro_notice->render(); ?>
		</div>
		<?php
	}

	/** AJAX: start scan. @return void */
	public function ajax_start_scan(): void {
		$this->authorize_ajax();
		wp_send_json_success( $this->runner->start() );
	}

	/** AJAX: process next batch. @return void */
	public function ajax_process_batch(): void {
		$this->authorize_ajax();
		wp_send_json_success( $this->runner->process() );
	}

	/** AJAX: recheck one URL. @return void */
	public function ajax_recheck(): void {
		$this->authorize_ajax();
		$link_id = isset( $_POST['link_id'] ) ? absint( wp_unslash( $_POST['link_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
		if ( $link_id < 1 || ! $this->runner->recheck( $link_id ) ) {
			wp_send_json_error( array( 'message' => __( 'The URL could not be rechecked.', 'upaccn-content-link-health-check' ) ), 404 );
		}
		wp_send_json_success( array( 'message' => __( 'Recheck complete.', 'upaccn-content-link-health-check' ) ) );
	}

	/**
	 * Check AJAX permissions.
	 *
	 * @return void
	 */
	private function authorize_ajax(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'upaccn-content-link-health-check' ) ), 403 );
		}
	}

	/**
	 * Requested result filter from the allow-list.
	 *
	 * @return string
	 */
	private function current_filter(): string {
		$filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'problems'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter of an admin screen.
		return array_key_exists( $filter, $this->filters() ) ? $filter : 'problems';
	}

	/**
	 * Filter labels.
	 *
	 * @return array<string,string>
	 */
	private function filters(): array {
		return array(
			'problems' => __( 'Needs attention', 'upaccn-content-link-health-check' ),
			'broken'   => __( 'Broken', 'upaccn-content-link-health-check' ),
			'redirect' => __( 'Redirects', 'upaccn-content-link-health-check' ),
			'retry'    => __( 'Retry first', 'upaccn-content-link-health-check' ),
			'unknown'  => __( 'Unknown', 'upaccn-content-link-health-check' ),
			'ok'       => __( 'OK', 'upaccn-content-link-health-check' ),
			'all'      => __( 'All checked', 'upaccn-content-link-health-check' ),
		);
	}

	/**
	 * Render status filter links.
	 *
	 * @param string              $current Current filter.
	 * @param array<string,mixed> $counts Count map.
	 * @return void
	 */
	private function render_filters( string $current, array $counts ): void {
		$problems = $this->count( $counts, 'broken' ) + $this->count( $counts, 'redirect' ) + $this->count( $counts, 'retry' ) + $this->count( $counts, 'unknown' );
		$checked  = $this->count( $counts, 'all' ) - $this->count( $counts, 'pending' );
		echo '<ul class="subsubsub linkprobe-filters">';
		$items = array();
		foreach ( $this->filters() as $key => $label ) {
			if ( 'problems' === $key ) {
				$number = $problems;
			} elseif ( 'all' === $key ) {
				$number = $checked;
			} else {
				$number = $this->count( $counts, $key );
			}
			$items[] = sprintf(
				'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url(
					add_query_arg(
						array(
							'page'   => self::PAGE_SLUG,
							'status' => $key,
						),
						admin_url( 'tools.php' )
					)
				),
				$key === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( max( 0, $number ) ) )
			);
		}
		echo implode( " |</li>\n", $items ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each item escaped above.
		echo '</ul><br class="clear" />';
	}

	/**
	 * Render pagination links.
	 *
	 * @param string $filter Current filter.
	 * @param int    $paged Current page.
	 * @param int    $pages Total pages.
	 * @param int    $total Total matching rows.
	 * @return void
	 */
	private function render_pagination( string $filter, int $paged, int $pages, int $total ): void {
		if ( $pages < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'      => add_query_arg(
					array(
						'page'   => self::PAGE_SLUG,
						'status' => $filter,
						'paged'  => '%#%',
					),
					admin_url( 'tools.php' )
				),
				'format'    => '',
				'current'   => $paged,
				'total'     => $pages,
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
			)
		);
		printf(
			'<div class="tablenav bottom"><div class="tablenav-pages"><span class="displaying-num">%1$s</span> %2$s</div></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of URLs. */
					_n( '%s URL', '%s URLs', $total, 'upaccn-content-link-health-check' ),
					number_format_i18n( $total )
				)
			),
			wp_kses_post( (string) $links )
		);
	}

	/**
	 * Render one metric.
	 *
	 * @param string $label Label.
	 * @param int    $value Value.
	 * @return void
	 */
	private function metric( string $label, int $value ): void {
		?>
		<div class="linkprobe-metric"><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( number_format_i18n( $value ) ); ?></strong></div>
		<?php
	}

	/**
	 * Render one result row.
	 *
	 * @param array<string,mixed> $row Row data.
	 * @return void
	 */
	private function result_row( array $row ): void {
		$link_id  = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
		$status   = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : 'unknown';
		$code     = isset( $row['http_code'] ) ? absint( $row['http_code'] ) : 0;
		$url      = isset( $row['url'] ) ? (string) $row['url'] : '';
		$message  = isset( $row['message'] ) ? (string) $row['message'] : '';
		$redirect = isset( $row['redirect_url'] ) ? (string) $row['redirect_url'] : '';
		$sources  = $this->repository->sources( $link_id );
		?>
		<tr>
			<td>
				<span class="linkprobe-status linkprobe-status--<?php echo esc_attr( sanitize_html_class( $status ) ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span>
				<?php if ( $code > 0 ) : ?>
					<div class="linkprobe-subtle">HTTP <?php echo esc_html( (string) $code ); ?></div>
				<?php endif; ?>
			</td>
			<td>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html( $url ); ?></code></a>
				<?php if ( '' !== $redirect ) : ?>
					<div class="linkprobe-subtle"><?php echo esc_html( sprintf( '→ %s', $redirect ) ); ?></div>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( $message ); ?></td>
			<td><?php $this->render_sources( $sources ); ?></td>
			<td><button type="button" class="button button-small linkprobe-recheck" data-link-id="<?php echo esc_attr( (string) $link_id ); ?>"><?php esc_html_e( 'Recheck', 'upaccn-content-link-health-check' ); ?></button></td>
		</tr>
		<?php
	}

	/**
	 * Render source post links.
	 *
	 * @param array<int,array<string,mixed>> $sources Source rows.
	 * @return void
	 */
	private function render_sources( array $sources ): void {
		if ( empty( $sources ) ) {
			echo '<span class="linkprobe-subtle">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup.
			return;
		}

		echo '<ul class="linkprobe-sources">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup.
		foreach ( array_slice( $sources, 0, 5 ) as $source ) {
			$post_id = isset( $source['post_id'] ) ? absint( $source['post_id'] ) : 0;
			$title   = get_the_title( $post_id );
			$title   = '' !== $title ? $title : sprintf( '#%d', $post_id );
			$url     = get_edit_post_link( $post_id, 'raw' );
			if ( is_string( $url ) ) {
				printf(
					'<li><a href="%1$s">%2$s</a></li>',
					esc_url( $url ),
					esc_html( $title )
				);
			}
		}
		if ( count( $sources ) > 5 ) {
			printf(
				'<li class="linkprobe-subtle">%s</li>',
				esc_html( sprintf( '+%d more', count( $sources ) - 5 ) )
			);
		}
		echo '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup.
	}

	/**
	 * Human scan-state label.
	 *
	 * @param array<string,mixed> $state State.
	 * @return string
	 */
	private function state_label( array $state ): string {
		$phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'idle';
		if ( 'done' === $phase ) {
			return __( 'Last scan completed.', 'upaccn-content-link-health-check' );
		}
		if ( 'discover' === $phase || 'check' === $phase ) {
			return __( 'A scan is in progress or was interrupted. Keep this page open, or click Resume scan to continue where it stopped.', 'upaccn-content-link-health-check' );
		}
		return __( 'Ready to scan published content.', 'upaccn-content-link-health-check' );
	}

	/**
	 * Read an integer count from a count map.
	 *
	 * @param array<string,mixed> $counts Counts map.
	 * @param string              $key Count key.
	 * @return int
	 */
	private function count( array $counts, string $key ): int {
		return isset( $counts[ $key ] ) ? absint( $counts[ $key ] ) : 0;
	}
}
