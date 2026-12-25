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
	 * Remediation handoff builder.
	 *
	 * @var Handoff_Builder
	 */
	private Handoff_Builder $handoff;

	/**
	 * Admin page hook suffix.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Link_Repository      $repository Repository.
	 * @param Scan_Runner          $runner     Scan runner.
	 * @param Pro_Notice           $pro_notice Pro add-on information card.
	 * @param Handoff_Builder|null $handoff    Remediation handoff builder (since 2.1.0).
	 */
	public function __construct( Link_Repository $repository, Scan_Runner $runner, Pro_Notice $pro_notice, ?Handoff_Builder $handoff = null ) {
		$this->repository = $repository;
		$this->runner     = $runner;
		$this->pro_notice = $pro_notice;
		$this->handoff    = $handoff ?? new Handoff_Builder( $repository );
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
		add_action( 'wp_ajax_linkprobe_ignore', array( $this, 'ajax_ignore' ) );
		add_action( 'wp_ajax_linkprobe_handoff', array( $this, 'ajax_handoff' ) );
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

		$state   = $this->runner->current();
		$counts  = isset( $state['counts'] ) && is_array( $state['counts'] ) ? $state['counts'] : array();
		$checked = max( 0, $this->count( $counts, 'all' ) - $this->count( $counts, 'pending' ) );
		$handoff = ( ! $this->runner->is_running() && $checked > 0 ) ? $this->handoff->build( $state ) : null;

		wp_localize_script(
			'linkprobe-admin',
			'LinkProbeData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'handoff' => $handoff,
				'i18n'    => array(
					'starting'             => __( 'Starting scan…', 'upaccn-content-link-health-check' ),
					'working'              => __( 'Scanning…', 'upaccn-content-link-health-check' ),
					/* translators: %d: number of posts inspected so far. */
					'discovering'          => __( 'Finding links… %d posts read.', 'upaccn-content-link-health-check' ),
					/* translators: 1: URLs checked so far, 2: URLs found. */
					'checking'             => __( 'Checking links… %1$d of %2$d checked.', 'upaccn-content-link-health-check' ),
					'done'                 => __( 'Scan complete. Refreshing results…', 'upaccn-content-link-health-check' ),
					'error'                => __( 'The scan request failed. You can safely start again.', 'upaccn-content-link-health-check' ),
					'rowError'             => __( 'That did not work. Reload the page and try again.', 'upaccn-content-link-health-check' ),
					'handoffUpdating'      => __( 'Updating preview…', 'upaccn-content-link-health-check' ),
					'handoffUpdated'       => __( 'Preview updated.', 'upaccn-content-link-health-check' ),
					'handoffError'         => __( 'Could not update the preview. Reload the page and try again.', 'upaccn-content-link-health-check' ),
					'handoffCopied'        => __( 'Copied handoff summary to clipboard.', 'upaccn-content-link-health-check' ),
					'handoffCopyError'     => __( 'Copy failed. Select the preview text and copy it manually.', 'upaccn-content-link-health-check' ),
					'handoffPdfDownloaded' => __( 'Downloaded standalone PDF summary.', 'upaccn-content-link-health-check' ),
					'handoffPdfError'      => __( 'Could not generate the PDF file. Copy the plain text preview instead.', 'upaccn-content-link-health-check' ),
					'handoffModeSummary'   => __( 'Closed summary only (fixed labels and counts)', 'upaccn-content-link-health-check' ),
					/* translators: 1: opaque items shown, 2: total matching links. */
					'handoffModeItems'     => __( 'Opt-in checklist: %1$d of %2$d opaque items', 'upaccn-content-link-health-check' ),
					'handoffDomainsOn'     => __( 'Public external domains on', 'upaccn-content-link-health-check' ),
					'handoffAttrOn'        => __( 'Attribution footer on', 'upaccn-content-link-health-check' ),
					'handoffAttrOff'       => __( 'Attribution footer off', 'upaccn-content-link-health-check' ),
					'pdfHeading'           => __( 'Content Link Health Summary', 'upaccn-content-link-health-check' ),
					'pdfScope'             => __( 'Scope', 'upaccn-content-link-health-check' ),
					'pdfScanned'           => __( 'Scanned', 'upaccn-content-link-health-check' ),
					'pdfPrivacy'           => __( 'Privacy', 'upaccn-content-link-health-check' ),
					'pdfChecked'           => __( 'Checked', 'upaccn-content-link-health-check' ),
					'pdfBroken'            => __( 'Broken', 'upaccn-content-link-health-check' ),
					'pdfRedirects'         => __( 'Redirects', 'upaccn-content-link-health-check' ),
					'pdfRetry'             => __( 'Retry / Unknown', 'upaccn-content-link-health-check' ),
					'pdfOk'                => __( 'OK', 'upaccn-content-link-health-check' ),
					'pdfIgnored'           => __( 'Ignored', 'upaccn-content-link-health-check' ),
					'pdfBucketsHeading'    => __( 'Priority Breakdown (Aggregated)', 'upaccn-content-link-health-check' ),
					'pdfColStatus'         => __( 'Status', 'upaccn-content-link-health-check' ),
					'pdfColHttp'           => __( 'HTTP Code', 'upaccn-content-link-health-check' ),
					'pdfColLinks'          => __( 'Links', 'upaccn-content-link-health-check' ),
					'pdfColPostRefs'       => __( 'Post Refs', 'upaccn-content-link-health-check' ),
					'pdfColAction'         => __( 'Recommended Action', 'upaccn-content-link-health-check' ),
					'pdfItemsHeading'      => __( 'Admin-Only Item Checklist (Opt-In)', 'upaccn-content-link-health-check' ),
					'pdfColItemRef'        => __( 'Item Ref', 'upaccn-content-link-health-check' ),
					'pdfColExternalHost'   => __( 'External Domain', 'upaccn-content-link-health-check' ),
					'pdfColPublicPosts'    => __( 'Public Post IDs', 'upaccn-content-link-health-check' ),
					'pdfNoHttpCode'        => __( 'None', 'upaccn-content-link-health-check' ),
					'pdfEmptyAll'          => __( 'No broken links, redirects, or items requiring manual review were found in this scan.', 'upaccn-content-link-health-check' ),
					'pdfEmptyBroken'       => __( 'No broken links were found in this scan.', 'upaccn-content-link-health-check' ),
					/* translators: %d: number of additional public posts. */
					'pdfMoreSources'       => __( '+%d more', 'upaccn-content-link-health-check' ),
					/* translators: 1: rows shown, 2: total matching rows. */
					'pdfTruncated'         => __( 'Showing the first %1$d prioritized items out of %2$d matching links.', 'upaccn-content-link-health-check' ),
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
		$checked = max( 0, $this->count( $counts, 'all' ) - $this->count( $counts, 'pending' ) );
		$handoff = ( ! $running && $checked > 0 ) ? $this->handoff->build( $state ) : null;
		?>
		<div class="wrap linkprobe-wrap">
			<div class="linkprobe-heading">
				<div>
					<h1><?php esc_html_e( 'Content Link Health', 'upaccn-content-link-health-check' ); ?></h1>
					<p class="description"><?php esc_html_e( 'Finds broken links, redirects and missing images in your published content, and shows which post to edit.', 'upaccn-content-link-health-check' ); ?></p>
				</div>
				<div class="linkprobe-actions">
					<?php if ( null !== $handoff ) : ?>
						<button type="button" class="button" id="linkprobe-handoff-toggle" aria-expanded="false" aria-controls="linkprobe-handoff-details"><?php esc_html_e( 'Share handoff', 'upaccn-content-link-health-check' ); ?></button>
					<?php endif; ?>
					<?php if ( $running ) : ?>
						<button type="button" class="button" id="linkprobe-resume-scan"><?php esc_html_e( 'Resume scan', 'upaccn-content-link-health-check' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button button-primary" id="linkprobe-start-scan"><?php esc_html_e( 'Start fresh scan', 'upaccn-content-link-health-check' ); ?></button>
				</div>
			</div>

			<div class="linkprobe-progress" id="linkprobe-progress" aria-live="polite">
				<?php echo esc_html( $this->state_label( $state ) ); ?>
			</div>

			<?php $this->render_summary( $state, $counts, $running ); ?>

			<div class="linkprobe-metrics">
				<?php $this->metric( __( 'URLs', 'upaccn-content-link-health-check' ), $this->count( $counts, 'all' ) ); ?>
				<?php $this->metric( __( 'Broken', 'upaccn-content-link-health-check' ), $this->count( $counts, 'broken' ) ); ?>
				<?php $this->metric( __( 'Redirects', 'upaccn-content-link-health-check' ), $this->count( $counts, 'redirect' ) ); ?>
				<?php $this->metric( __( 'Retry first', 'upaccn-content-link-health-check' ), $this->count( $counts, 'retry' ) ); ?>
				<?php $this->metric( __( 'OK', 'upaccn-content-link-health-check' ), $this->count( $counts, 'ok' ) ); ?>
			</div>

			<p class="linkprobe-note"><?php esc_html_e( 'A link is Broken only when the page, or the page it redirects to, answers 404 or 410. Sign-in walls, rate limits, server errors and timeouts are listed as Retry first, because they are often temporary.', 'upaccn-content-link-health-check' ); ?></p>

			<?php
			if ( null !== $handoff ) {
				$this->render_handoff_panel( $handoff );
			}
			?>

			<section class="linkprobe-panel">
				<h2><?php esc_html_e( 'Results', 'upaccn-content-link-health-check' ); ?></h2>
				<?php $this->render_filters( $filter, $counts ); ?>
				<?php if ( empty( $results ) ) : ?>
					<p class="linkprobe-empty"><?php echo esc_html( $this->empty_message( $filter, $counts ) ); ?></p>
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

	/** AJAX: build a closed-schema remediation handoff preview. @return void */
	public function ajax_handoff(): void {
		$this->authorize_ajax();
		$options = array(
			'include_review'       => isset( $_POST['include_review'] ) && '1' === sanitize_key( wp_unslash( $_POST['include_review'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
			'include_items'        => isset( $_POST['include_items'] ) && '1' === sanitize_key( wp_unslash( $_POST['include_items'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
			'include_public_hosts' => isset( $_POST['include_public_hosts'] ) && '1' === sanitize_key( wp_unslash( $_POST['include_public_hosts'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
			'include_attribution'  => isset( $_POST['include_attribution'] ) && '1' === sanitize_key( wp_unslash( $_POST['include_attribution'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
		);
		wp_send_json_success( $this->handoff->build( $this->runner->current(), $options ) );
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

	/** AJAX: ignore a URL, or stop ignoring it. @return void */
	public function ajax_ignore(): void {
		$this->authorize_ajax();
		$link_id = isset( $_POST['link_id'] ) ? absint( wp_unslash( $_POST['link_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
		$mode    = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'ignore'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by authorize_ajax() immediately above.
		$done    = $link_id > 0 && ( 'restore' === $mode ? $this->runner->restore( $link_id ) : $this->runner->ignore( $link_id ) );
		if ( ! $done ) {
			wp_send_json_error( array( 'message' => __( 'The URL could not be updated.', 'upaccn-content-link-health-check' ) ), 400 );
		}
		wp_send_json_success( array( 'mode' => 'restore' === $mode ? 'restore' : 'ignore' ) );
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
			'ignored'  => __( 'Ignored', 'upaccn-content-link-health-check' ),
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
				<span class="linkprobe-status linkprobe-status--<?php echo esc_attr( sanitize_html_class( $status ) ); ?>"><?php echo esc_html( $this->status_label( $status ) ); ?></span>
				<?php if ( $code > 0 ) : ?>
					<div class="linkprobe-subtle">HTTP <?php echo esc_html( (string) $code ); ?></div>
				<?php endif; ?>
			</td>
			<td>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html( $url ); ?></code></a>
				<?php if ( '' !== $redirect ) : ?>
					<div class="linkprobe-subtle linkprobe-destination">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: URL the link ends up on. */
								__( 'Ends at %s', 'upaccn-content-link-health-check' ),
								$redirect
							)
						);
						?>
					</div>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( $message ); ?></td>
			<td><?php $this->render_sources( $sources ); ?></td>
			<td class="linkprobe-row-actions">
				<?php if ( 'ignored' === $status ) : ?>
					<button type="button" class="button button-small linkprobe-ignore" data-mode="restore" data-link-id="<?php echo esc_attr( (string) $link_id ); ?>"><?php esc_html_e( 'Stop ignoring', 'upaccn-content-link-health-check' ); ?></button>
				<?php else : ?>
					<button type="button" class="button button-small linkprobe-recheck" data-link-id="<?php echo esc_attr( (string) $link_id ); ?>"><?php esc_html_e( 'Recheck', 'upaccn-content-link-health-check' ); ?></button>
					<?php if ( 'ok' !== $status ) : ?>
						<button type="button" class="button-link linkprobe-ignore" data-mode="ignore" data-link-id="<?php echo esc_attr( (string) $link_id ); ?>"><?php esc_html_e( 'Ignore', 'upaccn-content-link-health-check' ); ?></button>
					<?php endif; ?>
				<?php endif; ?>
			</td>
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
				esc_html(
					sprintf(
						/* translators: %d: number of further posts. */
						__( '+%d more', 'upaccn-content-link-health-check' ),
						count( $sources ) - 5
					)
				)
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
			$finished = isset( $state['finished_at'] ) ? absint( $state['finished_at'] ) : 0;
			if ( $finished > 0 ) {
				return sprintf(
					/* translators: %s: time since the scan, e.g. "2 hours". */
					__( 'Last scan finished %s ago.', 'upaccn-content-link-health-check' ),
					human_time_diff( $finished )
				);
			}
			return __( 'Last scan completed.', 'upaccn-content-link-health-check' );
		}
		if ( 'discover' === $phase || 'check' === $phase ) {
			return __( 'A scan is in progress or was interrupted. Keep this page open, or click Resume scan to continue where it stopped.', 'upaccn-content-link-health-check' );
		}
		return __( 'Ready to scan published content.', 'upaccn-content-link-health-check' );
	}

	/**
	 * Render the one-line answer above the numbers.
	 *
	 * @param array<string,mixed> $state State.
	 * @param array<string,mixed> $counts Count map.
	 * @param bool                $running Whether a scan is in progress.
	 * @return void
	 */
	private function render_summary( array $state, array $counts, bool $running ): void {
		$all      = $this->count( $counts, 'all' );
		$broken   = $this->count( $counts, 'broken' );
		$problems = $this->count( $counts, 'redirect' ) + $this->count( $counts, 'retry' ) + $this->count( $counts, 'unknown' );
		$working  = $this->count( $counts, 'ok' );
		$ignored  = $this->count( $counts, 'ignored' );
		$unseen   = max( 0, $all - $working - $ignored - $broken - $problems );

		if ( $running || 0 === $all || 'done' !== ( $state['phase'] ?? '' ) ) {
			return;
		}

		if ( $broken > 0 ) {
			$class = 'broken';
			$text  = sprintf(
				/* translators: %s: number of broken links. */
				_n( '%s broken link needs fixing.', '%s broken links need fixing.', $broken, 'upaccn-content-link-health-check' ),
				number_format_i18n( $broken )
			);
			$hint = __( 'Open the post under Used in, then update or remove the link.', 'upaccn-content-link-health-check' );
		} elseif ( $problems > 0 ) {
			$class = 'review';
			$text  = __( 'No broken links found.', 'upaccn-content-link-health-check' );
			$hint  = sprintf(
				/* translators: %s: number of URLs. */
				_n( '%s link redirects or did not answer clearly. Worth a look when you have time.', '%s links redirect or did not answer clearly. Worth a look when you have time.', $problems, 'upaccn-content-link-health-check' ),
				number_format_i18n( $problems )
			);
		} elseif ( 0 === $working ) {
			$class = 'review';
			$text  = __( 'No links were checked.', 'upaccn-content-link-health-check' );
			$hint  = $this->unchecked_hint( $ignored, $unseen );
		} else {
			$class = 'ok';
			$text  = sprintf(
				/* translators: %s: number of URLs that were checked and work. */
				_n( 'The %s checked link works.', 'All %s checked links work.', $working, 'upaccn-content-link-health-check' ),
				number_format_i18n( $working )
			);
			if ( $working === $all ) {
				$text = sprintf(
					/* translators: %s: number of URLs. */
					_n( 'The %s link in your content works.', 'All %s links in your content work.', $all, 'upaccn-content-link-health-check' ),
					number_format_i18n( $all )
				);
			}
			$hint = $this->unchecked_hint( $ignored, $unseen );
		}
		?>
		<div class="linkprobe-summary linkprobe-summary--<?php echo esc_attr( $class ); ?>">
			<p class="linkprobe-summary-title"><?php echo esc_html( $text ); ?></p>
			<?php if ( '' !== $hint ) : ?>
				<p><?php echo esc_html( $hint ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Say which links the summary leaves out.
	 *
	 * @param int $ignored Links the site owner ignores.
	 * @param int $unseen  Links not checked yet.
	 * @return string
	 */
	private function unchecked_hint( int $ignored, int $unseen ): string {
		$parts = array();
		if ( $ignored > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of ignored URLs. */
				_n( '%s link is ignored and was not checked.', '%s links are ignored and were not checked.', $ignored, 'upaccn-content-link-health-check' ),
				number_format_i18n( $ignored )
			);
		}
		if ( $unseen > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of URLs. */
				_n( '%s link has not been checked yet.', '%s links have not been checked yet.', $unseen, 'upaccn-content-link-health-check' ),
				number_format_i18n( $unseen )
			);
		}
		return implode( ' ', $parts );
	}

	/**
	 * Message for an empty result list.
	 *
	 * @param string              $filter Current filter.
	 * @param array<string,mixed> $counts Count map.
	 * @return string
	 */
	private function empty_message( string $filter, array $counts ): string {
		if ( 0 === $this->count( $counts, 'all' ) ) {
			return __( 'No links checked yet. Start a scan to check the links and images in your published content.', 'upaccn-content-link-health-check' );
		}
		if ( 'problems' === $filter ) {
			if ( $this->count( $counts, 'ignored' ) > 0 ) {
				return __( 'Nothing needs attention. Every checked link answered normally; ignored links are not checked.', 'upaccn-content-link-health-check' );
			}
			return __( 'Nothing needs attention. Every link answered normally.', 'upaccn-content-link-health-check' );
		}
		if ( 'ignored' === $filter ) {
			return __( 'You are not ignoring any links. Use Ignore on a result you have already checked by hand.', 'upaccn-content-link-health-check' );
		}
		return __( 'No links match this filter.', 'upaccn-content-link-health-check' );
	}

	/**
	 * Translated status label.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	private function status_label( string $status ): string {
		$labels = array(
			'broken'   => __( 'Broken', 'upaccn-content-link-health-check' ),
			'redirect' => __( 'Redirect', 'upaccn-content-link-health-check' ),
			'retry'    => __( 'Retry first', 'upaccn-content-link-health-check' ),
			'unknown'  => __( 'Unknown', 'upaccn-content-link-health-check' ),
			'ok'       => __( 'OK', 'upaccn-content-link-health-check' ),
			'ignored'  => __( 'Ignored', 'upaccn-content-link-health-check' ),
			'pending'  => __( 'Waiting', 'upaccn-content-link-health-check' ),
		);
		return $labels[ $status ] ?? __( 'Unknown', 'upaccn-content-link-health-check' );
	}

	/**
	 * Render the collapsible remediation handoff panel with live preview before sharing.
	 *
	 * @param array<string,mixed> $handoff Built handoff payload.
	 * @return void
	 */
	private function render_handoff_panel( array $handoff ): void {
		$options  = isset( $handoff['options'] ) && is_array( $handoff['options'] ) ? $handoff['options'] : Handoff_Builder::default_options();
		$items_on = ! empty( $options['include_items'] );
		$hosts_on = ! empty( $options['include_public_hosts'] );
		$attr_on  = ! empty( $options['include_attribution'] );
		$meta     = array(
			__( 'Closed summary only (fixed labels and counts)', 'upaccn-content-link-health-check' ),
			$attr_on
				? __( 'Attribution footer on', 'upaccn-content-link-health-check' )
				: __( 'Attribution footer off', 'upaccn-content-link-health-check' ),
		);
		?>
		<section class="linkprobe-panel linkprobe-handoff" id="linkprobe-handoff-panel" aria-labelledby="linkprobe-handoff-heading">
			<details class="linkprobe-handoff-details" id="linkprobe-handoff-details">
				<summary class="linkprobe-handoff-summary" id="linkprobe-handoff-heading">
					<span class="linkprobe-handoff-summary-title"><?php esc_html_e( 'Shareable remediation summary', 'upaccn-content-link-health-check' ); ?></span>
					<span class="linkprobe-handoff-summary-desc"><?php esc_html_e( 'Defaults to aggregate counts and fixed labels only—no site identity, URLs, paths, post titles, or diagnostic logs.', 'upaccn-content-link-health-check' ); ?></span>
				</summary>
				<div class="linkprobe-handoff-body">
					<fieldset class="linkprobe-handoff-options">
						<legend class="screen-reader-text"><?php esc_html_e( 'Handoff scope and opt-in detail controls', 'upaccn-content-link-health-check' ); ?></legend>
						<div class="linkprobe-handoff-option-card">
							<label class="linkprobe-handoff-option-label">
								<input type="checkbox" class="linkprobe-handoff-option" name="include_review" id="linkprobe-handoff-include-review" value="1" <?php checked( ! empty( $options['include_review'] ) ); ?> />
								<span><?php esc_html_e( 'Include redirects, retry, and unknown buckets', 'upaccn-content-link-health-check' ); ?></span>
							</label>
							<p class="linkprobe-handoff-option-hint"><?php esc_html_e( 'Uncheck for a Broken-only summary. Counts and fixed labels only.', 'upaccn-content-link-health-check' ); ?></p>
						</div>
						<div class="linkprobe-handoff-option-card">
							<label class="linkprobe-handoff-option-label">
								<input type="checkbox" class="linkprobe-handoff-option" name="include_items" id="linkprobe-handoff-include-items" value="1" <?php checked( $items_on ); ?> />
								<span><?php esc_html_e( 'Include opaque item checklist (admin-only detail)', 'upaccn-content-link-health-check' ); ?></span>
							</label>
							<p class="linkprobe-handoff-option-hint"><?php esc_html_e( 'Privacy notice: adds local Link #ID and public Post #ID references with HTTP codes for WordPress admins. Never includes URLs, paths, post titles, or raw logs.', 'upaccn-content-link-health-check' ); ?></p>
						</div>
						<div class="linkprobe-handoff-option-card">
							<label class="linkprobe-handoff-option-label">
								<input type="checkbox" class="linkprobe-handoff-option" name="include_public_hosts" id="linkprobe-handoff-include-public-hosts" value="1" <?php checked( $hosts_on ); ?> <?php disabled( ! $items_on ); ?> />
								<span><?php esc_html_e( 'Include external destination domains only (requires checklist)', 'upaccn-content-link-health-check' ); ?></span>
							</label>
							<p class="linkprobe-handoff-option-hint"><?php esc_html_e( 'Privacy notice: exposes public external hostnames only (for example, example.org). Always omits your site domain, private/IP hosts, paths, queries, fragments, and credentials.', 'upaccn-content-link-health-check' ); ?></p>
						</div>
						<div class="linkprobe-handoff-option-card">
							<label class="linkprobe-handoff-option-label">
								<input type="checkbox" class="linkprobe-handoff-option" name="include_attribution" id="linkprobe-handoff-include-attribution" value="1" <?php checked( $attr_on ); ?> />
								<span><?php esc_html_e( 'Include tool attribution footer (optional)', 'upaccn-content-link-health-check' ); ?></span>
							</label>
							<p class="linkprobe-handoff-option-hint"><?php esc_html_e( 'Off by default. Adds one link to this free plugin on WordPress.org with no tracking parameters.', 'upaccn-content-link-health-check' ); ?></p>
						</div>
					</fieldset>

					<p class="linkprobe-handoff-meta" id="linkprobe-handoff-meta"><?php echo esc_html( implode( ' · ', $meta ) ); ?></p>

					<label class="linkprobe-handoff-preview-label" for="linkprobe-handoff-text"><?php esc_html_e( 'Preview before sharing (exact plain text / Markdown copied or exported to standalone PDF)', 'upaccn-content-link-health-check' ); ?></label>
					<textarea id="linkprobe-handoff-text" class="large-text code linkprobe-handoff-preview" readonly rows="13"><?php echo esc_textarea( (string) ( $handoff['plain_text'] ?? '' ) ); ?></textarea>

					<div class="linkprobe-handoff-actions">
						<button type="button" class="button button-primary" id="linkprobe-handoff-copy"><?php esc_html_e( 'Copy summary', 'upaccn-content-link-health-check' ); ?></button>
						<button type="button" class="button" id="linkprobe-handoff-download-pdf"><?php esc_html_e( 'Download PDF', 'upaccn-content-link-health-check' ); ?></button>
						<span class="linkprobe-handoff-status" id="linkprobe-handoff-status" role="status" aria-live="polite"></span>
					</div>
				</div>
			</details>
		</section>
		<?php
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
