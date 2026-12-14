<?php
/**
 * Uninstall handler for Upaccn Content Link Health Check.
 *
 * @package Linkprobe
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$adtodo_linkprobe_links_table   = $wpdb->prefix . 'linkprobe_links';
$adtodo_linkprobe_sources_table = $wpdb->prefix . 'linkprobe_sources';

$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $adtodo_linkprobe_sources_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit uninstall of a plugin-owned table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $adtodo_linkprobe_links_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit uninstall of a plugin-owned table.

delete_option( 'linkprobe_db_version' );
delete_option( 'linkprobe_scan_state' );
delete_option( 'linkprobe_ignored_urls' );
delete_metadata( 'user', 0, 'linkprobe_pro_card_dismissed', '', true );
