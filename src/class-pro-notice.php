<?php
/**
 * Optional, dismissible information about the separate Pro add-on.
 *
 * Shown only on this plugin's own Tools screen and as a link on the Plugins
 * screen row. Never shown site-wide, never shown when Pro is active, and the
 * free plugin keeps every feature whether or not Pro is purchased.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pro add-on information card and Plugins screen link.
 */
final class Pro_Notice {
	public const DISMISS_META = 'linkprobe_pro_card_dismissed';
	private const ACTION      = 'linkprobe_dismiss_pro';
	private const PRODUCT_URL = 'https://modelgain.com/products/content-link-health-check/';
	private const PAGE_SLUG   = 'linkprobe';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'plugin_action_links_' . plugin_basename( ADTODO_LINKPROBE_FILE ), array( $this, 'action_links' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Whether the Pro add-on is already active.
	 *
	 * @return bool
	 */
	public static function pro_active(): bool {
		return defined( 'MODELGAIN_CONTENT_LINK_HEALTH_CHECK_PRO_VERSION' );
	}

	/**
	 * Product page URL with campaign parameters for funnel measurement.
	 *
	 * @param string $placement Where the link was shown.
	 * @return string
	 */
	public static function product_url( string $placement ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'wp-plugin',
				'utm_medium'   => 'admin',
				'utm_campaign' => 'clhc-pro',
				'utm_content'  => sanitize_key( $placement ),
			),
			self::PRODUCT_URL
		);
	}

	/**
	 * Add a "Pro add-on" link to the Plugins screen row.
	 *
	 * @param array<int|string, string> $links Existing links.
	 * @return array<int|string, string>
	 */
	public function action_links( array $links ): array {
		if ( ! self::pro_active() ) {
			$links[] = '<a href="' . esc_url( self::product_url( 'plugins-list' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Pro add-on', 'upaccn-content-link-health-check' ) . '</a>';
		}
		return $links;
	}

	/**
	 * Render the information card unless Pro is active or the user dismissed it.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( self::pro_active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
		?>
		<div class="linkprobe-pro">
			<h2><?php echo esc_html__( 'Stop finding broken links months later. Let a scheduled scan tell you.', 'upaccn-content-link-health-check' ); ?></h2>
			<p><?php echo esc_html__( 'This free plugin stays fully functional. The optional Pro add-on checks your links without you remembering to:', 'upaccn-content-link-health-check' ); ?></p>
			<ul>
				<li><?php echo esc_html__( 'Scheduled daily or weekly background scans', 'upaccn-content-link-health-check' ); ?></li>
				<li><?php echo esc_html__( 'One email when links break that were fine in the previous scan', 'upaccn-content-link-health-check' ); ?></li>
				<li><?php echo esc_html__( 'Scan history: newly broken, new redirects and fixed links since the last scan', 'upaccn-content-link-health-check' ); ?></li>
				<li><?php echo esc_html__( 'CSV export with post title, view and edit links, plus WP-CLI commands', 'upaccn-content-link-health-check' ); ?></li>
			</ul>
			<p class="linkprobe-pro-actions">
				<a class="button" href="<?php echo esc_url( self::product_url( 'tool-card' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'See Pro — from $19.99/year', 'upaccn-content-link-health-check' ); ?></a>
				<a class="linkprobe-pro-dismiss" href="<?php echo esc_url( $dismiss ); ?>"><?php echo esc_html__( 'Hide this', 'upaccn-content-link-health-check' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Remember that the current user hid the card.
	 *
	 * @return void
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'upaccn-content-link-health-check' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE_SLUG ) );
		exit;
	}
}
