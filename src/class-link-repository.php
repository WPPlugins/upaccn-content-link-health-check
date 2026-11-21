<?php
/**
 * Database access for diagnostic results.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists deduplicated URLs and their content sources.
 */
final class Link_Repository {
	private const STATUSES = array( 'broken', 'redirect', 'retry', 'unknown', 'ok' );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin intentionally uses dedicated ephemeral scan tables; object caching would make diagnostics stale.
	/**
	 * Reset all scan data.
	 *
	 * @return void
	 */
	public function reset(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->sources_table() ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->links_table() ) );
	}

	/**
	 * Record a URL and one source post.
	 *
	 * @param string $url Normalized URL.
	 * @param int    $post_id Post ID.
	 * @param string $raw_url Original href.
	 * @return void
	 */
	public function record_occurrence( string $url, int $post_id, string $raw_url ): void {
		global $wpdb;

		$hash = hash( 'sha256', $url );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (url,url_hash,status) VALUES (%s,%s,'pending') ON DUPLICATE KEY UPDATE url = VALUES(url)",
				$this->links_table(),
				$url,
				$hash
			)
		);

		$link_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE url_hash = %s',
				$this->links_table(),
				$hash
			)
		);

		if ( $link_id < 1 ) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (link_id,post_id,raw_url) VALUES (%d,%d,%s) ON DUPLICATE KEY UPDATE raw_url = VALUES(raw_url)',
				$this->sources_table(),
				$link_id,
				$post_id,
				$raw_url
			)
		);
	}

	/**
	 * Get pending URLs.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function pending( int $limit ): array {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT id,url,retry_count FROM %i WHERE status = 'pending' ORDER BY id ASC LIMIT %d",
			$this->links_table(),
			$limit
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with identifier and value placeholders.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Save a check result.
	 *
	 * @param int                 $link_id Link ID.
	 * @param array<string,mixed> $result Normalized result.
	 * @return void
	 */
	public function save_result( int $link_id, array $result ): void {
		global $wpdb;

		$wpdb->update(
			$this->links_table(),
			array(
				'status'       => isset( $result['status'] ) ? (string) $result['status'] : 'unknown',
				'http_code'    => isset( $result['http_code'] ) ? absint( $result['http_code'] ) : 0,
				'redirect_url' => isset( $result['redirect_url'] ) ? (string) $result['redirect_url'] : '',
				'message'      => isset( $result['message'] ) ? (string) $result['message'] : '',
				'retry_count'  => isset( $result['retry_count'] ) ? absint( $result['retry_count'] ) : 0,
				'checked_at'   => current_time( 'mysql', true ),
			),
			array( 'id' => $link_id ),
			array( '%s', '%d', '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Mark a URL pending for manual recheck.
	 *
	 * @param int $link_id Link ID.
	 * @return bool
	 */
	public function mark_pending( int $link_id ): bool {
		global $wpdb;

		$result = $wpdb->update(
			$this->links_table(),
			array( 'status' => 'pending' ),
			array( 'id' => $link_id ),
			array( '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Get one URL row.
	 *
	 * @param int $link_id Link ID.
	 * @return array<string,mixed>|null
	 */
	public function find( int $link_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$this->links_table(),
				$link_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Get scan counts.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		global $wpdb;

		$counts = array(
			'all'      => 0,
			'pending'  => 0,
			'ok'       => 0,
			'redirect' => 0,
			'broken'   => 0,
			'retry'    => 0,
			'unknown'  => 0,
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $this->links_table() ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return $counts;
		}

		foreach ( $rows as $row ) {
			$status = isset( $row['status'] ) ? (string) $row['status'] : 'unknown';
			$total  = isset( $row['total'] ) ? absint( $row['total'] ) : 0;
			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ] = $total;
			}
			$counts['all'] += $total;
		}

		return $counts;
	}

	/**
	 * Get result rows for the admin table.
	 *
	 * @param int    $limit Maximum rows.
	 * @param int    $offset Rows to skip.
	 * @param string $status Optional status filter, or "problems" for broken/redirect/retry/unknown.
	 * @return array<int,array<string,mixed>>
	 */
	public function results( int $limit = 100, int $offset = 0, string $status = '' ): array {
		global $wpdb;

		$limit  = max( 1, min( 500, $limit ) );
		$offset = max( 0, $offset );
		$table  = $this->links_table();

		if ( in_array( $status, self::STATUSES, true ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM %i WHERE status = %s ORDER BY FIELD(status,'broken','redirect','retry','unknown','ok'), id ASC LIMIT %d OFFSET %d", $table, $status, $limit, $offset ),
				ARRAY_A
			);
		} elseif ( 'problems' === $status ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM %i WHERE status IN ('broken','redirect','retry','unknown') ORDER BY FIELD(status,'broken','redirect','retry','unknown','ok'), id ASC LIMIT %d OFFSET %d", $table, $limit, $offset ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM %i WHERE status <> 'pending' ORDER BY FIELD(status,'broken','redirect','retry','unknown','ok'), id ASC LIMIT %d OFFSET %d", $table, $limit, $offset ),
				ARRAY_A
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count rows matching a result filter.
	 *
	 * @param string $status Optional status filter, or "problems".
	 * @return int
	 */
	public function count_results( string $status = '' ): int {
		global $wpdb;

		$table = $this->links_table();
		if ( in_array( $status, self::STATUSES, true ) ) {
			return absint( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, $status ) ) );
		}
		if ( 'problems' === $status ) {
			return absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('broken','redirect','retry','unknown')", $table ) ) );
		}
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status <> 'pending'", $table ) ) );
	}

	/**
	 * Get source posts for a link.
	 *
	 * @param int $link_id Link ID.
	 * @return array<int,array<string,mixed>>
	 */
	public function sources( int $link_id ): array {
		global $wpdb;

		$sql  = $wpdb->prepare(
			'SELECT post_id,raw_url FROM %i WHERE link_id = %d ORDER BY post_id ASC',
			$this->sources_table(),
			$link_id
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with identifier and value placeholders.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get links table name.
	 *
	 * @return string
	 */
	private function links_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'linkprobe_links';
	}

	/**
	 * Get sources table name.
	 *
	 * @return string
	 */
	private function sources_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'linkprobe_sources';
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
}
