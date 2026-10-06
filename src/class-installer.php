<?php
/**
 * Database installer.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates the small local diagnostic data store.
 */
final class Installer {
	/**
	 * Create or update plugin tables.
	 *
	 * @return void
	 */
	public static function activate(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$links   = $wpdb->prefix . 'linkprobe_links';
		$sources = $wpdb->prefix . 'linkprobe_sources';

		$sql_links = "CREATE TABLE {$links} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url text NOT NULL,
			url_hash char(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			http_code smallint(5) unsigned NOT NULL DEFAULT 0,
			redirect_url text NULL,
			message text NULL,
			retry_count smallint(5) unsigned NOT NULL DEFAULT 0,
			checked_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY status (status),
			KEY checked_at (checked_at)
		) {$charset};";

		$sql_sources = "CREATE TABLE {$sources} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			link_id bigint(20) unsigned NOT NULL,
			post_id bigint(20) unsigned NOT NULL,
			raw_url text NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY link_post (link_id,post_id),
			KEY post_id (post_id)
		) {$charset};";

		dbDelta( $sql_links );
		dbDelta( $sql_sources );
		update_option( 'linkprobe_db_version', ADTODO_LINKPROBE_VERSION, false );
	}
}
