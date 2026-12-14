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
 * Finds link targets and image sources in WordPress post content.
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
	 * @return int Number of accepted link and image occurrences.
	 */
	public function discover_post( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return 0;
		}

		// Password-protected content is not public: never request or store its links.
		if ( '' !== (string) $post->post_password ) {
			return 0;
		}

		$permalink = get_permalink( $post );
		if ( '' === $permalink ) {
			return 0;
		}

		$count = 0;
		foreach ( $this->links_in( $post, $permalink ) as $link ) {
			$this->repository->record_occurrence( $link['url'], $post_id, $link['raw'] );
			++$count;
		}

		return $count;
	}

	/**
	 * Normalized URLs in one post's content, whatever its status or password.
	 *
	 * Used to forget what the site owner ignored when a post stops being public.
	 *
	 * @since 2.0.0
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public function urls_in_post( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$permalink = get_permalink( $post );
		if ( '' === $permalink ) {
			return array();
		}
		return array_values( array_unique( wp_list_pluck( $this->links_in( $post, $permalink ), 'url' ) ) );
	}

	/**
	 * Links and images in a post's content.
	 *
	 * @param \WP_Post $post      Post.
	 * @param string   $permalink Base URL for relative links.
	 * @return array<int,array{url:string,raw:string}>
	 */
	private function links_in( \WP_Post $post, string $permalink ): array {
		$processor = new \WP_HTML_Tag_Processor( $post->post_content );
		$links     = array();

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( 'A' === $tag ) {
				$raw = $processor->get_attribute( 'href' );
			} elseif ( 'IMG' === $tag ) {
				$raw = $processor->get_attribute( 'src' );
			} else {
				continue;
			}
			if ( ! is_string( $raw ) ) {
				continue;
			}

			$url = $this->normalizer->normalize( $raw, $permalink );
			if ( null === $url ) {
				continue;
			}

			$links[] = array(
				'url' => $url,
				'raw' => $raw,
			);
		}

		return $links;
	}
}
