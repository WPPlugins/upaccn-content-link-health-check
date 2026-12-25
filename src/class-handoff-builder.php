<?php
/**
 * Closed-schema remediation handoff builder.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a privacy-first link-remediation handoff without outbound requests or
 * extra stored state.
 *
 * Default exports use a strictly closed allowlisted schema: fixed translated
 * labels, UTC timestamp, numeric coverage counts, and status/HTTP-code
 * aggregates only. Site names, site hosts, URLs, paths, query strings,
 * fragments, credentials, post titles, permalinks, and raw diagnostic messages
 * are never emitted by default.
 *
 * Optional admin-only details are strictly opt-in per export and prefer opaque
 * local references (Link #ID / Post #ID). Even in detailed mode, raw diagnostic
 * text, URL paths, query strings, fragments, credentials, post titles/permalinks,
 * own site identity, and private/local hosts are never emitted.
 *
 * @since 2.1.0
 */
final class Handoff_Builder {
	/**
	 * Maximum opaque item rows included when admin-only item details are opted in.
	 */
	public const MAX_ROWS = 50;

	/**
	 * Maximum public post ID references listed per item row.
	 */
	public const MAX_SOURCES_PER_ROW = 5;

	/**
	 * Batch size used when aggregating all matching problem rows into closed buckets.
	 */
	private const AGGREGATE_BATCH = 500;

	/**
	 * Canonical WordPress.org plugin directory URL used only when the user
	 * explicitly opts in to the independent tool attribution footer.
	 */
	public const ATTRIBUTION_URL = 'https://wordpress.org/plugins/upaccn-content-link-health-check/';

	/**
	 * Allowlisted problem statuses.
	 *
	 * @var string[]
	 */
	private const PROBLEM_STATUSES = array( 'broken', 'redirect', 'retry', 'unknown' );

	/**
	 * Private/internal TLD suffixes that must never be emitted even in detailed mode.
	 *
	 * @var string[]
	 */
	private const PRIVATE_TLDS = array(
		'local',
		'localhost',
		'localdomain',
		'test',
		'internal',
		'intranet',
		'lan',
		'home',
		'arpa',
		'corp',
		'private',
		'invalid',
	);

	/**
	 * Link repository.
	 *
	 * @var Link_Repository
	 */
	private Link_Repository $repository;

	/**
	 * Constructor.
	 *
	 * @param Link_Repository $repository Link repository.
	 */
	public function __construct( Link_Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Default handoff options (closed aggregate summary; all details and attribution OFF).
	 *
	 * @return array{include_review:bool,include_items:bool,include_public_hosts:bool,include_attribution:bool}
	 */
	public static function default_options(): array {
		return array(
			'include_review'       => true,
			'include_items'        => false,
			'include_public_hosts' => false,
			'include_attribution'  => false,
		);
	}

	/**
	 * Normalize untrusted option flags to strict booleans.
	 *
	 * @param array<string,mixed> $raw Raw input options.
	 * @return array{include_review:bool,include_items:bool,include_public_hosts:bool,include_attribution:bool}
	 */
	public static function normalize_options( array $raw ): array {
		$defaults = self::default_options();
		$result   = array();

		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				$result[ $key ] = $default;
				continue;
			}
			$value = $raw[ $key ];
			if ( is_bool( $value ) ) {
				$result[ $key ] = $value;
			} else {
				$result[ $key ] = in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
			}
		}

		// Public external destination hosts only apply when opaque item details are explicitly enabled.
		$include_items        = $result['include_items'];
		$include_public_hosts = $include_items && $result['include_public_hosts'];

		return array(
			'include_review'       => $result['include_review'],
			'include_items'        => $include_items,
			'include_public_hosts' => $include_public_hosts,
			'include_attribution'  => $result['include_attribution'],
		);
	}

	/**
	 * Build a closed-schema handoff payload for JSON, preview, copy, print and PDF.
	 *
	 * @param array<string,mixed> $state       Current scan state snapshot.
	 * @param array<string,mixed> $raw_options Optional user toggles.
	 * @return array<string,mixed>
	 */
	public function build( array $state, array $raw_options = array() ): array {
		$options  = self::normalize_options( $raw_options );
		$counts   = isset( $state['counts'] ) && is_array( $state['counts'] ) ? $state['counts'] : $this->repository->counts();
		$coverage = array(
			'total_urls' => $this->count( $counts, 'all' ),
			'checked'    => max( 0, $this->count( $counts, 'all' ) - $this->count( $counts, 'pending' ) ),
			'ok'         => $this->count( $counts, 'ok' ),
			'broken'     => $this->count( $counts, 'broken' ),
			'redirect'   => $this->count( $counts, 'redirect' ),
			'retry'      => $this->count( $counts, 'retry' ),
			'unknown'    => $this->count( $counts, 'unknown' ),
			'ignored'    => $this->count( $counts, 'ignored' ),
			'pending'    => $this->count( $counts, 'pending' ),
			'posts_seen' => isset( $state['posts_seen'] ) ? absint( $state['posts_seen'] ) : 0,
		);

		$filter    = $options['include_review'] ? 'problems' : 'broken';
		$own_hosts = $options['include_public_hosts'] ? $this->own_hosts() : array();

		$bucket_map         = array();
		$items              = array();
		$public_matching    = 0;
		$hidden_private_map = array(
			'broken'   => 0,
			'redirect' => 0,
			'retry'    => 0,
			'unknown'  => 0,
		);

		for ( $offset = 0; ; $offset += self::AGGREGATE_BATCH ) {
			$batch = $this->repository->results( self::AGGREGATE_BATCH, $offset, $filter );
			if ( empty( $batch ) ) {
				break;
			}

			foreach ( $batch as $candidate ) {
				$link_id = isset( $candidate['id'] ) ? absint( $candidate['id'] ) : 0;
				$status  = isset( $candidate['status'] ) ? sanitize_key( (string) $candidate['status'] ) : '';
				if ( $link_id < 1 || ! in_array( $status, self::PROBLEM_STATUSES, true ) ) {
					continue;
				}

				$source_info = $this->public_source_ids( $link_id );
				if ( 0 === $source_info['total'] ) {
					++$hidden_private_map[ $status ];
					continue;
				}

				++$public_matching;
				$http_code  = $this->normalize_http_code( isset( $candidate['http_code'] ) ? absint( $candidate['http_code'] ) : 0 );
				$bucket_key = $status . ':' . $http_code;

				if ( ! isset( $bucket_map[ $bucket_key ] ) ) {
					$bucket_map[ $bucket_key ] = array(
						'priority'               => $this->priority_group( $status ),
						'status'                 => $status,
						'status_label'           => $this->status_label( $status ),
						'http_code'              => $http_code,
						'item_count'             => 0,
						'public_post_references' => 0,
						'action_hint'            => $this->action_hint( $status ),
					);
				}

				++$bucket_map[ $bucket_key ]['item_count'];
				$bucket_map[ $bucket_key ]['public_post_references'] += $source_info['total'];

				if ( $options['include_items'] && count( $items ) < self::MAX_ROWS ) {
					$item = array(
						'item_ref'     => sprintf( 'Link #%d', $link_id ),
						'priority'     => $this->priority_group( $status ),
						'status'       => $status,
						'status_label' => $this->status_label( $status ),
						'http_code'    => $http_code,
						'action_hint'  => $this->action_hint( $status ),
						'source_refs'  => $source_info['refs'],
						'more_sources' => max( 0, $source_info['total'] - count( $source_info['refs'] ) ),
					);

					if ( $options['include_public_hosts'] ) {
						$item['destination_domain'] = $this->classify_public_host( (string) ( $candidate['url'] ?? '' ), $own_hosts );
						$redirect_raw               = (string) ( $candidate['redirect_url'] ?? '' );
						$item['redirect_domain']    = '' !== $redirect_raw ? $this->classify_public_host( $redirect_raw, $own_hosts ) : '';
					}

					$items[] = $item;
				}
			}

			if ( count( $batch ) < self::AGGREGATE_BATCH ) {
				break;
			}
		}

		// Exclude any stale non-public rows from the reported coverage aggregates too.
		$hidden_total = 0;
		foreach ( $hidden_private_map as $status_key => $hidden_count ) {
			if ( $hidden_count > 0 ) {
				$coverage[ $status_key ] = max( 0, $coverage[ $status_key ] - $hidden_count );
				$hidden_total           += $hidden_count;
			}
		}
		if ( $hidden_total > 0 ) {
			$coverage['total_urls'] = max( 0, $coverage['total_urls'] - $hidden_total );
			$coverage['checked']    = max( 0, $coverage['checked'] - $hidden_total );
		}

		$buckets = array_values( $bucket_map );
		usort( $buckets, array( self::class, 'compare_buckets' ) );

		$attribution = $options['include_attribution'] ? $this->attribution_line() : '';

		$payload = array(
			'schema'          => $options['include_items'] ? 'linkprobe-handoff-detailed-v2' : 'linkprobe-handoff-summary-v2',
			'options'         => $options,
			'has_scan'        => $coverage['checked'] > 0 || 'done' === ( $state['phase'] ?? '' ),
			'scope_label'     => $this->scope_label( $options ),
			'scanned_at'      => $this->scanned_at_label( $state ),
			'privacy_note'    => $this->privacy_note( $options ),
			'coverage'        => $coverage,
			'buckets'         => $buckets,
			'total_matching'  => $public_matching,
			'shown_count'     => count( $items ),
			'truncated'       => $options['include_items'] && $public_matching > count( $items ),
			'items'           => $items,
			'attribution'     => $attribution,
			'attribution_url' => $options['include_attribution'] ? self::ATTRIBUTION_URL : '',
		);

		$payload['plain_text'] = $this->format_plain_text( $payload );

		return $payload;
	}

	/**
	 * Extract ONLY a validated public external hostname (never own site, private/IP
	 * hosts, paths, queries, fragments, or credentials).
	 *
	 * @param string   $url       Stored URL.
	 * @param string[] $own_hosts Lowercase hosts belonging to this site.
	 * @return string Public external hostname or fixed redaction label.
	 */
	public function classify_public_host( string $url, array $own_hosts = array() ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return __( '[host omitted]', 'upaccn-content-link-health-check' );
		}

		$host = strtolower( rtrim( trim( (string) $parts['host'] ), '.' ) );
		if ( '' === $host ) {
			return __( '[host omitted]', 'upaccn-content-link-health-check' );
		}

		if ( $this->is_own_host( $host, $own_hosts ) ) {
			return __( '[own site]', 'upaccn-content-link-health-check' );
		}

		if ( $this->is_private_or_invalid_host( $host ) ) {
			return __( '[private host omitted]', 'upaccn-content-link-health-check' );
		}

		return $host;
	}

	/**
	 * Resolve ONLY opaque public post ID references for a link.
	 *
	 * Never reads or returns post titles, slugs, permalinks, wp-admin URLs,
	 * private posts, drafts, or password-protected posts.
	 *
	 * @param int $link_id Link ID.
	 * @return array{total:int,refs:string[]}
	 */
	private function public_source_ids( int $link_id ): array {
		$sources = $this->repository->sources( $link_id );
		$refs    = array();
		$total   = 0;

		foreach ( $sources as $source ) {
			$post_id = isset( $source['post_id'] ) ? absint( $source['post_id'] ) : 0;
			if ( $post_id < 1 ) {
				continue;
			}
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password || ! is_post_type_viewable( $post->post_type ) ) {
				continue;
			}

			++$total;
			if ( count( $refs ) < self::MAX_SOURCES_PER_ROW ) {
				$refs[] = sprintf( 'Post #%d', $post_id );
			}
		}

		return array(
			'total' => $total,
			'refs'  => $refs,
		);
	}

	/**
	 * Sort aggregate buckets by priority (broken -> redirect -> retry -> unknown),
	 * then highest item count, then HTTP code.
	 *
	 * @param array<string,mixed> $a Bucket A.
	 * @param array<string,mixed> $b Bucket B.
	 * @return int
	 */
	public static function compare_buckets( array $a, array $b ): int {
		$order = array(
			'broken'   => 1,
			'redirect' => 2,
			'retry'    => 3,
			'unknown'  => 4,
		);
		$sa    = $order[ (string) ( $a['status'] ?? '' ) ] ?? 9;
		$sb    = $order[ (string) ( $b['status'] ?? '' ) ] ?? 9;

		return array( $sa, -absint( $a['item_count'] ?? 0 ), absint( $a['http_code'] ?? 0 ) )
			<=> array( $sb, -absint( $b['item_count'] ?? 0 ), absint( $b['http_code'] ?? 0 ) );
	}

	/**
	 * Validate an HTTP status code to 0 or standard 100..599 range.
	 *
	 * @param int $code Raw code.
	 * @return int
	 */
	private function normalize_http_code( int $code ): int {
		return ( $code >= 100 && $code <= 599 ) ? $code : 0;
	}

	/**
	 * Collect lowercase hosts belonging to this WordPress site.
	 *
	 * @return string[]
	 */
	private function own_hosts(): array {
		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $site_url ) {
			$host = wp_parse_url( $site_url, PHP_URL_HOST );
			if ( ! is_string( $host ) || '' === $host ) {
				continue;
			}
			$lower   = strtolower( rtrim( $host, '.' ) );
			$hosts[] = $lower;
			if ( 0 === strpos( $lower, 'www.' ) ) {
				$hosts[] = substr( $lower, 4 );
			} else {
				$hosts[] = 'www.' . $lower;
			}
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Check whether a host matches this site or one of its subdomains.
	 *
	 * @param string   $host      Lowercase host.
	 * @param string[] $own_hosts Own site hosts.
	 * @return bool
	 */
	private function is_own_host( string $host, array $own_hosts ): bool {
		foreach ( $own_hosts as $own ) {
			if ( '' === $own ) {
				continue;
			}
			if ( $host === $own ) {
				return true;
			}
			if ( strlen( $host ) > strlen( $own ) && substr( $host, -( strlen( $own ) + 1 ) ) === '.' . $own ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reject IP literals, single-label hosts, private TLDs, and malformed hostnames.
	 *
	 * @param string $host Lowercase host.
	 * @return bool
	 */
	private function is_private_or_invalid_host( string $host ): bool {
		$trimmed = trim( $host, '[]' );
		if ( false !== filter_var( $trimmed, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host ) ) {
			return true;
		}
		$labels = explode( '.', $host );
		$tld    = (string) end( $labels );
		if ( strlen( $tld ) < 2 || in_array( $tld, self::PRIVATE_TLDS, true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Fixed allowlisted scope label (never includes site name or site domain).
	 *
	 * @param array{include_review:bool,include_items:bool,include_public_hosts:bool,include_attribution:bool} $options Options.
	 * @return string
	 */
	private function scope_label( array $options ): string {
		if ( $options['include_items'] && $options['include_public_hosts'] ) {
			return __( 'WordPress site (admin-only item references + public external domains)', 'upaccn-content-link-health-check' );
		}
		if ( $options['include_items'] ) {
			return __( 'WordPress site (admin-only opaque item references)', 'upaccn-content-link-health-check' );
		}
		return __( 'WordPress site (closed aggregate summary)', 'upaccn-content-link-health-check' );
	}

	/**
	 * Format the scan completion timestamp in UTC.
	 *
	 * @param array<string,mixed> $state Scan state.
	 * @return string
	 */
	private function scanned_at_label( array $state ): string {
		$finished = isset( $state['finished_at'] ) ? absint( $state['finished_at'] ) : 0;
		if ( $finished > 0 ) {
			return gmdate( 'Y-m-d H:i', $finished ) . ' UTC';
		}
		return __( 'Not yet finished', 'upaccn-content-link-health-check' );
	}

	/**
	 * Closed allowlisted privacy statement matching active export mode.
	 *
	 * @param array{include_review:bool,include_items:bool,include_public_hosts:bool,include_attribution:bool} $options Options.
	 * @return string
	 */
	private function privacy_note( array $options ): string {
		if ( $options['include_items'] && $options['include_public_hosts'] ) {
			return __( 'Opt-in detail mode: opaque Link/Post IDs and public external domains only. Own site identity, private/IP hosts, paths, queries, fragments, credentials, post titles, permalinks, and raw logs are excluded.', 'upaccn-content-link-health-check' );
		}
		if ( $options['include_items'] ) {
			return __( 'Opt-in detail mode: opaque Link/Post IDs, fixed labels, and HTTP codes only. Site identity, URLs, paths, queries, post titles, permalinks, and raw logs are excluded.', 'upaccn-content-link-health-check' );
		}
		return __( 'Closed summary mode: fixed labels, numeric counts, and HTTP status codes only. No site name, host, URLs, paths, queries, post titles, permalinks, or raw logs.', 'upaccn-content-link-health-check' );
	}

	/**
	 * Optional attribution line (used only when explicitly opted in).
	 *
	 * @return string
	 */
	private function attribution_line(): string {
		return sprintf(
			/* translators: %s: canonical WordPress.org plugin URL. */
			__( 'Checked locally with ModelGain Content Link Health Check: %s', 'upaccn-content-link-health-check' ),
			self::ATTRIBUTION_URL
		);
	}

	/**
	 * Format the handoff payload as clean plain-text / Markdown output.
	 *
	 * @param array<string,mixed> $payload Structured handoff payload.
	 * @return string
	 */
	private function format_plain_text( array $payload ): string {
		$coverage = is_array( $payload['coverage'] ) ? $payload['coverage'] : array();
		$buckets  = is_array( $payload['buckets'] ) ? $payload['buckets'] : array();
		$items    = is_array( $payload['items'] ) ? $payload['items'] : array();
		$options  = is_array( $payload['options'] ) ? $payload['options'] : self::default_options();
		$lines    = array();

		$lines[] = '# ' . __( 'Content Link Health Summary', 'upaccn-content-link-health-check' );
		$lines[] = sprintf(
			/* translators: %s: fixed scope description. */
			__( 'Scope: %s', 'upaccn-content-link-health-check' ),
			(string) $payload['scope_label']
		);

		$posts_seen = isset( $coverage['posts_seen'] ) ? absint( $coverage['posts_seen'] ) : 0;
		if ( $posts_seen > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: UTC timestamp, 2: number of published posts inspected. */
				__( 'Scanned: %1$s (%2$d published posts inspected)', 'upaccn-content-link-health-check' ),
				(string) $payload['scanned_at'],
				$posts_seen
			);
		} else {
			$lines[] = sprintf(
				/* translators: %s: UTC timestamp. */
				__( 'Scanned: %s', 'upaccn-content-link-health-check' ),
				(string) $payload['scanned_at']
			);
		}

		$lines[] = sprintf(
			/* translators: %s: fixed privacy statement. */
			__( 'Privacy: %s', 'upaccn-content-link-health-check' ),
			(string) $payload['privacy_note']
		);

		$lines[] = '';
		$lines[] = '## ' . __( 'Coverage Summary', 'upaccn-content-link-health-check' );
		$lines[] = sprintf(
			/* translators: 1: total URLs, 2: checked URLs, 3: ignored URLs. */
			__( '- Total unique URLs: %1$d (%2$d checked, %3$d ignored)', 'upaccn-content-link-health-check' ),
			absint( $coverage['total_urls'] ?? 0 ),
			absint( $coverage['checked'] ?? 0 ),
			absint( $coverage['ignored'] ?? 0 )
		);
		$lines[] = sprintf(
			/* translators: %d: broken URL count. */
			__( '- Broken (fix or remove): %d', 'upaccn-content-link-health-check' ),
			absint( $coverage['broken'] ?? 0 )
		);
		$lines[] = sprintf(
			/* translators: %d: redirect URL count. */
			__( '- Redirects (update destination): %d', 'upaccn-content-link-health-check' ),
			absint( $coverage['redirect'] ?? 0 )
		);
		$lines[] = sprintf(
			/* translators: %d: retry-first URL count. */
			__( '- Retry first (verify manually): %d', 'upaccn-content-link-health-check' ),
			absint( $coverage['retry'] ?? 0 )
		);
		$lines[] = sprintf(
			/* translators: %d: unknown URL count. */
			__( '- Unknown (inspect redirect chain): %d', 'upaccn-content-link-health-check' ),
			absint( $coverage['unknown'] ?? 0 )
		);
		$lines[] = sprintf(
			/* translators: %d: OK URL count. */
			__( '- OK: %d', 'upaccn-content-link-health-check' ),
			absint( $coverage['ok'] ?? 0 )
		);

		$lines[] = '';
		$lines[] = '## ' . __( 'Priority Breakdown (Aggregated)', 'upaccn-content-link-health-check' );

		if ( empty( $buckets ) ) {
			if ( ! empty( $options['include_review'] ) ) {
				$lines[] = __( 'No broken links, redirects, or items requiring manual review were found in this scan.', 'upaccn-content-link-health-check' );
			} else {
				$lines[] = __( 'No broken links were found in this scan.', 'upaccn-content-link-health-check' );
			}
		} else {
			foreach ( $buckets as $bucket ) {
				if ( ! is_array( $bucket ) ) {
					continue;
				}
				$code       = absint( $bucket['http_code'] ?? 0 );
				$item_count = absint( $bucket['item_count'] ?? 0 );
				$post_refs  = absint( $bucket['public_post_references'] ?? 0 );
				$priority   = $this->priority_label( (string) ( $bucket['priority'] ?? 'review' ) );
				$code_label = $code > 0
					? sprintf( 'HTTP %d', $code )
					: __( 'No HTTP code', 'upaccn-content-link-health-check' );

				$lines[] = sprintf(
					/* translators: 1: priority label, 2: status label, 3: HTTP code label, 4: link count, 5: public post reference count, 6: fixed remediation action. */
					__( '- %1$s — %2$s (%3$s): %4$d link(s) across %5$d public post reference(s). Action: %6$s', 'upaccn-content-link-health-check' ),
					$priority,
					(string) ( $bucket['status_label'] ?? '' ),
					$code_label,
					$item_count,
					$post_refs,
					(string) ( $bucket['action_hint'] ?? '' )
				);
			}
		}

		if ( ! empty( $options['include_items'] ) && ! empty( $items ) ) {
			$lines[] = '';
			$lines[] = '## ' . __( 'Admin-Only Item Checklist (Opt-In)', 'upaccn-content-link-health-check' );

			foreach ( $items as $index => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$code   = absint( $item['http_code'] ?? 0 );
				$prefix = $code > 0
					? sprintf( '[%1$s · HTTP %2$d]', (string) ( $item['status_label'] ?? '' ), $code )
					: sprintf( '[%s]', (string) ( $item['status_label'] ?? '' ) );

				$line = sprintf( '%1$d. %2$s %3$s', $index + 1, $prefix, (string) ( $item['item_ref'] ?? '' ) );
				if ( ! empty( $options['include_public_hosts'] ) ) {
					$dest_domain = (string) ( $item['destination_domain'] ?? '' );
					$red_domain  = (string) ( $item['redirect_domain'] ?? '' );
					if ( '' !== $dest_domain ) {
						$line .= ' · ' . $dest_domain;
						if ( '' !== $red_domain ) {
							$line .= ' -> ' . $red_domain;
						}
					}
				}
				$lines[] = $line;

				$lines[] = sprintf(
					/* translators: %s: fixed remediation action. */
					__( '   Action: %s', 'upaccn-content-link-health-check' ),
					(string) ( $item['action_hint'] ?? '' )
				);

				$refs = array_values( array_filter( (array) ( $item['source_refs'] ?? array() ), 'is_string' ) );
				$more = absint( $item['more_sources'] ?? 0 );
				if ( $more > 0 ) {
					$refs[] = sprintf(
						/* translators: %d: number of additional public posts. */
						__( '+%d more', 'upaccn-content-link-health-check' ),
						$more
					);
				}
				if ( ! empty( $refs ) ) {
					$lines[] = sprintf(
						/* translators: %s: comma-separated opaque post IDs. */
						__( '   Public posts: %s', 'upaccn-content-link-health-check' ),
						implode( ', ', $refs )
					);
				}
			}

			if ( ! empty( $payload['truncated'] ) ) {
				$lines[] = '';
				$lines[] = sprintf(
					/* translators: 1: rows shown, 2: total matching rows. */
					__( 'Note: Showing the first %1$d prioritized items out of %2$d matching links.', 'upaccn-content-link-health-check' ),
					absint( $payload['shown_count'] ?? 0 ),
					absint( $payload['total_matching'] ?? 0 )
				);
			}
		}

		if ( '' !== (string) ( $payload['attribution'] ?? '' ) ) {
			$lines[] = '';
			$lines[] = '---';
			$lines[] = (string) $payload['attribution'];
		}

		return implode( "\n", $lines );
	}

	/**
	 * Map status to handoff priority bucket.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	private function priority_group( string $status ): string {
		if ( 'broken' === $status ) {
			return 'high';
		}
		if ( 'redirect' === $status ) {
			return 'medium';
		}
		return 'review';
	}

	/**
	 * Fixed translated priority label.
	 *
	 * @param string $priority Priority key.
	 * @return string
	 */
	private function priority_label( string $priority ): string {
		if ( 'high' === $priority ) {
			return __( 'Priority 1', 'upaccn-content-link-health-check' );
		}
		if ( 'medium' === $priority ) {
			return __( 'Priority 2', 'upaccn-content-link-health-check' );
		}
		return __( 'Priority 3', 'upaccn-content-link-health-check' );
	}

	/**
	 * Translated status label from closed allowlist.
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
		);
		return $labels[ $status ] ?? __( 'Unknown', 'upaccn-content-link-health-check' );
	}

	/**
	 * Fixed allowlisted remediation guidance per status (never raw DB diagnostic messages).
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	private function action_hint( string $status ): string {
		if ( 'broken' === $status ) {
			return __( 'Update or remove broken links in WordPress admin.', 'upaccn-content-link-health-check' );
		}
		if ( 'redirect' === $status ) {
			return __( 'Update links to their final destination URL in WordPress admin.', 'upaccn-content-link-health-check' );
		}
		if ( 'retry' === $status ) {
			return __( 'Verify manually in WordPress admin (may be blocked or temporarily unavailable).', 'upaccn-content-link-health-check' );
		}
		return __( 'Inspect the redirect chain in WordPress admin.', 'upaccn-content-link-health-check' );
	}

	/**
	 * Read an integer count from a count map.
	 *
	 * @param array<string,mixed> $counts Count map.
	 * @param string              $key    Key.
	 * @return int
	 */
	private function count( array $counts, string $key ): int {
		return isset( $counts[ $key ] ) ? absint( $counts[ $key ] ) : 0;
	}
}
