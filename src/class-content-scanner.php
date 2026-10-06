<?php
/**
 * Content link discovery.
 *
 * @package Linkprobe
 */

namespace AdTodo\WordPress\Linkprobe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds anchor href values in WordPress post content.
 */
final class Content_Scanner {
	/**
	 * URL normalizer.
	 *
	 * @var URL_Normalizer
	 */
	private URL_Normalizer $normalizer;

	/**
	 * Link repository.
	 *
	 * @var Link_Repository
	 */
	private Link_Repository $repository;

	/**
	 * Constructor.
	 *
	 * @param URL_Normalizer  $normalizer URL normalizer.
	 * @param Link_Repository $repository Link repository.
	 */
	public function __construct( URL_Normalizer $normalizer, Link_Repository $repository ) {
		$this->normalizer = $normalizer;
		$this->repository = $repository;
	}

	/**
	 * Discover links in one post.
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of accepted href occurrences.
	 */
	public function discover_post( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return 0;
		}

		$permalink = get_permalink( $post );
		if ( '' === $permalink ) {
			return 0;
		}

		$processor = new \WP_HTML_Tag_Processor( $post->post_content );
		$count     = 0;

		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$raw = $processor->get_attribute( 'href' );
			if ( ! is_string( $raw ) ) {
				continue;
			}

			$url = $this->normalizer->normalize( $raw, $permalink );
			if ( null === $url ) {
				continue;
			}

			$this->repository->record_occurrence( $url, $post_id, $raw );
			++$count;
		}

		return $count;
	}
}
