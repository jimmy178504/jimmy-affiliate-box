<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Content {
	public static function candidates( string $block, string $shortcode, int $cursor, int $limit, bool $patterns = false ): array {
		$markers = array( '<!-- wp:' . $block, '[' . $shortcode );
		if ( $patterns ) {
			$markers[] = '<!-- wp:block ';
		}
		return self::matching( $markers, $cursor, $limit );
	}

	public static function matching( array $markers, int $cursor, int $limit ): array {
		global $wpdb;
		$types        = array_unique( array_merge( array_values( get_post_types( array( 'public' => true ) ) ), array( 'wp_block', 'wp_template', 'wp_template_part' ) ) );
		$slots        = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$conditions   = implode( ' OR ', array_fill( 0, count( $markers ), 'post_content LIKE %s' ) );
		$values       = array_map( static fn ( string $marker ): string => '%' . $wpdb->esc_like( $marker ) . '%', $markers );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID,post_type,post_content,post_modified_gmt FROM $wpdb->posts WHERE post_type IN ($slots) AND post_status NOT IN ('trash','auto-draft','inherit') AND ID > %d AND ($conditions) ORDER BY ID LIMIT %d",
				array_merge( $types, array( $cursor ), $values, array( $limit ) )
			)
		);
	}

	public static function convertHtml( string $content, callable $handler ): array {
		$changed = 0;
		$walk = static function ( array $blocks ) use ( &$walk, &$changed, $handler ): array {
			foreach ( $blocks as &$block ) {
				if ( $block['innerBlocks'] ) {
					$block['innerBlocks'] = $walk( $block['innerBlocks'] );
				} elseif ( in_array( $block['blockName'], array( 'core/html', null ), true ) ) {
					$attrs = $handler( $block['innerHTML'] );
					if ( is_array( $attrs ) ) {
						$block = self::productBlock( $attrs );
						++$changed;
					}
				}
			}
			unset( $block );
			return $blocks;
		};
		$mapped = $walk( parse_blocks( $content ) );
		return array( $changed ? serialize_blocks( $mapped ) : $content, $changed );
	}

	private static function productBlock( array $attrs ): array {
		return array(
			'blockName'    => Renderer::BLOCK,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	public static function convert( string $content, string $block_name, string $tag, callable $block_handler, callable $shortcode_handler ): array {
		$changed = 0;
		$walk    = static function ( array $blocks ) use ( &$walk, &$changed, $block_name, $tag, $block_handler, $shortcode_handler ): array {
			foreach ( $blocks as &$block ) {
				$name = $block['blockName'];
				if ( $block_name === $name ) {
					$attrs = $block_handler( $block['attrs'] ?? array(), $block );
					if ( is_array( $attrs ) ) {
						$block = self::productBlock( $attrs );
						++$changed;
					}
					continue;
				}
				if ( $block['innerBlocks'] ) {
					$block['innerBlocks'] = $walk( $block['innerBlocks'] );
				}
				if ( ! in_array( $name, array( null, 'core/shortcode', 'core/paragraph', 'core/freeform' ), true ) ) {
					continue;
				}
				foreach ( $block['innerContent'] as &$segment ) {
					if ( ! is_string( $segment ) || ! str_contains( $segment, '[' . $tag ) ) {
						continue;
					}
					$pieces  = wp_html_split( $segment );
					$literal = 0;
					foreach ( $pieces as &$piece ) {
						if ( str_starts_with( $piece, '<' ) ) {
							if ( preg_match( '~^<(pre|code|script|style)(?:>|\s)~i', $piece ) ) {
								++$literal;
							} elseif ( preg_match( '~^</(pre|code|script|style)\s*>~i', $piece ) ) {
								$literal = max( 0, $literal - 1 );
							}
							continue;
						}
						if ( $literal ) {
							continue;
						}
						$substituted = preg_replace_callback(
							'/' . get_shortcode_regex( array( $tag ) ) . '/s',
							static function ( array $match ) use ( $shortcode_handler, &$changed ): string {
								if ( '[' === $match[1] || ']' === $match[6] || ! empty( $match[5] ) ) {
									return $match[0];
								}
								$output = $shortcode_handler( shortcode_parse_atts( $match[3] ) );
								if ( is_string( $output ) ) {
									++$changed;
								}
								return $output ?? $match[0];
							},
							$piece
						);
						$piece       = $substituted ?? $piece;
					}
					unset( $piece );
					$segment = implode( '', $pieces );
				}
				unset( $segment );
			}
			unset( $block );
			return $blocks;
		};
		$mapped  = $walk( parse_blocks( $content ) );
		return array( $changed ? serialize_blocks( $mapped ) : $content, $changed );
	}

	public static function uses( string $content, int $product, array $seen = array() ): bool {
		$found = false;
		self::convert(
			$content,
			Renderer::BLOCK,
			'jimmy_affiliate_box',
			static function ( array $attributes ) use ( $product, &$found ): null {
				$found = $found || $product === (int) ( $attributes['productId'] ?? 0 );
				return null;
			},
			static function ( array $attributes ) use ( $product, &$found ): null {
				$found = $found || $product === (int) ( $attributes['id'] ?? 0 );
				return null;
			}
		);
		if ( $found || count( $seen ) >= 20 ) {
			return $found;
		}
		$blocks = parse_blocks( $content );
		while ( $blocks ) {
			$block = array_pop( $blocks );
			array_push( $blocks, ...$block['innerBlocks'] );
			$ref = 'core/block' === $block['blockName'] ? absint( $block['attrs']['ref'] ?? 0 ) : 0;
			if ( $ref && ! isset( $seen[ $ref ] ) && 'wp_block' === get_post_type( $ref ) && current_user_can( 'read_post', $ref ) ) {
				if ( self::uses( (string) get_post_field( 'post_content', $ref, 'raw' ), $product, $seen + array( $ref => true ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function replace( int $id, string $before, string $after ): bool {
		global $wpdb;
		$post = get_post( $id );
		if ( ! $post || ! current_user_can( 'edit_post', $id ) || $post->post_content !== $before || wp_check_post_lock( $id ) ) {
			return false;
		}
		wp_save_post_revision( $id );
		$written = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $wpdb->posts SET post_content=%s,post_modified=%s,post_modified_gmt=%s WHERE ID=%d AND HEX(post_content)=HEX(%s)",
				$after,
				current_time( 'mysql' ),
				current_time( 'mysql', true ),
				$id,
				$before
			)
		);
		if ( 1 !== $written ) {
			return false;
		}
		clean_post_cache( $id );
		wp_save_post_revision( $id );
		do_action( 'jab_migrated_post_v1', $id );
		return true;
	}
}
