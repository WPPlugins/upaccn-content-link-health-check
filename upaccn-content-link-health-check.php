<?php
/**
 * Plugin Name:       ModelGain Content Link Health Check – Broken Link Checker
 * Description:       Scan WordPress content for broken and redirected links locally, with clear source pages and retry-aware diagnostics.
 * Version:           1.0.1
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            ModelGain
 * Text Domain:       upaccn-content-link-health-check
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Linkprobe
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ADTODO_LINKPROBE_FILE', __FILE__ );
define( 'ADTODO_LINKPROBE_VERSION', '1.0.1' );

require_once __DIR__ . '/src/class-installer.php';
require_once __DIR__ . '/src/class-url-normalizer.php';
require_once __DIR__ . '/src/class-content-scanner.php';
require_once __DIR__ . '/src/class-link-repository.php';
require_once __DIR__ . '/src/class-http-checker.php';
require_once __DIR__ . '/src/class-scan-runner.php';
require_once __DIR__ . '/src/class-pro-notice.php';
require_once __DIR__ . '/src/class-admin-page.php';
require_once __DIR__ . '/src/class-plugin.php';

register_activation_hook( __FILE__, array( '\\AdTodo\\WordPress\\Linkprobe\\Installer', 'activate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\AdTodo\WordPress\Linkprobe\Plugin::instance()->register();
	}
);
