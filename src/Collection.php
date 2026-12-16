<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Collection {
	public const BLOCK = 'jimmy-affiliate-box/collection';
	public const MODES = array(
		'compare' => '商品比較表', 'sale' => 'セール中の商品', 'coupon' => 'クーポン配布中',
		'week' => '過去7日間のクリック順', 'month' => '過去30日間のクリック順', 'rising' => '前週からのクリック増加順',
		'copies' => '過去7日間のコピー回数順', 'related' => '同じカテゴリの商品', 'picks' => 'おすすめ商品', 'single' => '追従表示・A/Bテスト',
	);
	public const TESTS = array( 'order' => 'ボタンの順番', 'label' => 'ボタンの文言', 'sticky' => 'スマホの追従表示', 'coupon' => 'クーポンの有無' );

	public static function register(): void {
		register_block_type( self::BLOCK, array(
			'api_version' => 3, 'title' => 'Affiliate Box 商品リスト', 'category' => 'widgets',
			'attributes' => array( 'options' => array( 'type' => 'object', 'default' => array() ) ),
			'editor_script_handles' => array( 'jab-editor' ), 'uses_context' => array( 'postId' ),
			'render_callback' => static function ( $attrs, $html, $block ) {
				return self::render( (array) ( $attrs['options'] ?? array() ), absint( $block->context['postId'] ?? get_the_ID() ), is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST && 'edit' === ( $_GET['context'] ?? '' ) ) );
			},
		) );
		add_action( 'enqueue_block_editor_assets', static function () {
			$cats = get_terms( array( 'taxonomy' => Products::CATEGORY, 'hide_empty' => false, 'fields' => 'id=>name' ) );
			wp_localize_script( 'jab-editor', 'jabCollections', array( 'modes' => self::MODES, 'tests' => self::TESTS, 'categories' => is_array( $cats ) ? $cats : array() ) );
		} );
	}

	public static function manualIds( array $attrs ): array {
		$o = (array) ( $attrs['options'] ?? array() );
		return in_array( $o['mode'] ?? 'compare', array( 'compare', 'picks', 'single' ), true )
			? array_filter( wp_parse_id_list( array_slice( (array) ( $o['ids'] ?? array() ), 0, 8 ) ) ) : array();
	}

	/** Precompute only the order. Never expose raw dashboard counts in a public block. */
	public static function rankings(): void {
		global $wpdb;
		$today = current_datetime()->setTime( 0, 0 );
		$utc = static fn ( int $days ) => gmdate( 'Y-m-d H:i:s', $today->modify( "-$days days" )->getTimestamp() );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT product_id,SUM(event_type='click' AND occurred_utc>=%s) AS recent,
			SUM(event_type='click' AND occurred_utc>=%s AND occurred_utc<%s) AS previous,
			SUM(event_type='click') AS monthly, SUM(event_type='copy' AND store_key='coupon' AND occurred_utc>=%s) AS copies
			FROM %i WHERE product_id>0 AND occurred_utc BETWEEN %s AND %s AND event_type IN ('click','copy') GROUP BY product_id",
			$utc( 6 ), $utc( 13 ), $utc( 6 ), $utc( 6 ), Analytics::table(), $utc( 29 ), gmdate( 'Y-m-d H:i:s' )
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			return;
		}
		$lists = array();
		foreach ( $rows as $r ) {
			$id = (int) $r['product_id'];
			foreach ( array( 'week' => $r['recent'], 'month' => $r['monthly'], 'copies' => $r['copies'], 'rising' => $r['recent'] - $r['previous'] ) as $mode => $n ) {
				if ( $n > 0 ) {
					$lists[ $mode ][ $id ] = (int) $n;
				}
			}
		}
		foreach ( $lists as $key => $list ) {
			arsort( $list, SORT_NUMERIC );
			$lists[ $key ] = array_keys( $list );
		}
		update_option( 'jab_growth_ranks', array( 'at' => time(), 'lists' => $lists ), false );
	}

	/** A store-wide banner alone does not qualify as an item discount. */
	public static function offer( array $p, string $store, int $min ): array {
		$now = time();
		$settings = Model::settings();
		$design = array_replace( $settings['design'], $p['design'] ?? array() );
		if ( ! $design['showSale'] ) {
			return array();
		}
		$best = array();
		$consider = static function ( array $window, int $rate ) use ( &$best, $now, $min ) {
			if ( Flyer::active( $window, $now ) && $rate >= $min && ( ! $best || $rate > $best['rate'] ) ) {
				$best = array( 'end' => (int) $window['end'], 'rate' => $rate );
			}
		};
		$sale = $p['sale'] ?? array();
		if ( ! $store && ! empty( $sale['title'] ) ) {
			$consider( array( 'start' => Model::timestamp( $sale['starts'] ?? '' ) ?? 0, 'end' => ( Model::timestamp( $sale['expires'] ?? '', true ) ?? 0 ) + 1 ), 0 );
		}
		$buttons = Renderer::productButtons( $p, $settings );
		$links = array();
		foreach ( $buttons as $key => $button ) {
			if ( ! $button['enabled'] || ( $store && $key !== $store ) || empty( $p['storeSaleVisibility'][ $key ] ?? true ) ) {
				continue;
			}
			$link = Affiliate::link( $button, $key, $settings );
			if ( ( $link['url'] || $link['html'] ) && ! Affiliate::searchPage( $button, $key, $link['destination'] ?? $link['url'] ) ) {
				$links[ $key ] = $link;
				$consider( Flyer::campaign( $p['buttonSales'][ $key ] ?? array(), false ), 0 );
			}
		}
		if ( empty( $p['manual'] ) ) {
			foreach ( Catalog::targets( $p, $buttons, $links ) as $key => $target ) {
				if ( ! isset( $links[ $key ] ) ) {
					continue;
				}
				$entry = Catalog::snapshot( $key, $target['item'] );
				if ( ! $entry || $entry['at'] > $now || ( $target['page'] && $target['page'] !== ( $entry['normalUrl'] ?? '' ) ) ) {
					continue;
				}
				$window = $entry['sale'] ?? array();
				if ( ! empty( $window['end'] ) ) {
					$window['end'] = min( ( $entry['until'] ?? 0 ), $window['end'] );
					$consider( $window, (int) ( $entry['discount']['percent'] ?? 0 ) );
				}
			}
		}
		return $best;
	}

	private static function select( array $o, string $mode, int $limit ): array {
		$options = array( 'post_type' => Products::TYPE, 'fields' => 'ids', 'has_password' => false, 'post_status' => 'publish', 'numberposts' => $limit, 'orderby' => 'modified' );
		$cat = absint( $o['category'] ?? 0 );
		$dynamic = in_array( $mode, array( 'sale', 'coupon' ), true );
		if ( 'related' === $mode ) {
			$ref = absint( $o['ids'][0] ?? 0 );
			$cat = $ref && Products::get( $ref ) ? wp_get_object_terms( $ref, Products::CATEGORY, array( 'fields' => 'ids' ) ) : array();
			if ( ! $cat || is_wp_error( $cat ) ) {
				return array();
			}
			$options['post__not_in'] = array( $ref );
		}
		if ( $cat ) {
			$options['tax_query'] = array( array( 'taxonomy' => Products::CATEGORY, 'terms' => (array) $cat ) );
		}
		if ( in_array( $mode, array( 'compare', 'picks', 'single' ), true ) ) {
			$ids = self::manualIds( array( 'options' => $o ) );
		} elseif ( $dynamic ) {
			$options['numberposts'] = 32;
			$scan = get_option( 'jab_growth_scan', array() );
			$list = $scan[ $mode . 's' ] ?? array();
			if ( $cat && $list ) {
				$list = get_posts( $options + array( 'post__in' => $list ) );
			}
			$ids = array_unique( array_merge( get_posts( $options ), array_slice( $list, 0, 60 ) ) );
		} elseif ( 'related' === $mode ) {
			$ids = get_posts( $options );
		} else {
			$ranks = get_option( 'jab_growth_ranks', array() );
			$list = $ranks['lists'][ $mode ] ?? array();
			if ( ! $list || ( $ranks['at'] ?? 0 ) < time() - 2 * DAY_IN_SECONDS ) {
				return array();
			}
			$ids = get_posts( array_replace( $options, array( 'post__in' => $list, 'orderby' => 'post__in' ) ) );
		}
		if ( $ids ) {
			_prime_post_caches( array_values( $ids ), false, true );
		}
		$found = array();
		foreach ( $ids as $id ) {
			$p = $id ? Products::get( $id ) : null;
			if ( ! $p ) {
				continue;
			}
			$end = $rate = 0;
			if ( 'sale' === $mode ) {
				$offer = self::offer( $p, sanitize_key( $o['store'] ?? '' ), max( 0, min( 99, (int) ( $o['min'] ?? 0 ) ) ) );
				if ( ! $offer ) {
					continue;
				}
				$end = $offer['end'];
				$rate = $offer['rate'];
			} elseif ( 'coupon' === $mode ) {
				$c = $p['coupon'] ?? array();
				$end = Model::timestamp( $c['expires'] ?? '', true );
				if ( empty( $c['code'] ) || ! ( $p['design']['showCoupon'] ?? Model::settings()['design']['showCoupon'] ) || ( $end && $end < time() ) || ( Model::timestamp( $c['starts'] ?? '' ) ?? 0 ) > time() ) {
					continue;
				}
				$end = $end ? $end + 1 : 0;
			}
			$found[ $id ] = compact( 'rate', 'end' );
			if ( 'sale' !== $mode && count( $found ) >= $limit ) {
				break;
			}
		}
		if ( 'sale' === $mode ) {
			uasort( $found, static fn ( $a, $b ) => $b['rate'] <=> $a['rate'] ?: $a['end'] <=> $b['end'] );
		}
		return array_slice( $found, 0, $limit, true );
	}

	public static function render( array $o, int $article, bool $preview = false ): string {
		$mode = sanitize_key( $o['mode'] ?? 'compare' );
		if ( ! isset( self::MODES[ $mode ] ) ) {
			return '';
		}
		$limit = match ( $mode ) {
			'single' => 1, 'compare' => 4, 'picks' => 8,
			default => max( 1, min( 8, (int) ( $o['limit'] ?? 3 ) ) ),
		};
		$items = self::select( $o, $mode, $limit );
		if ( ! $items ) {
			return '';
		}
		$test = 'single' === $mode ? sanitize_key( $o['test'] ?? '' ) : '';
		$test = isset( self::TESTS[ $test ] ) ? $test : '';
		$sticky = 'single' === $mode && ! $test && ! empty( $o['sticky'] );
		$title = Model::text( $o['title'] ?? '' );
		$compare = 'compare' === $mode;
		$ranked = in_array( $mode, array( 'week', 'month', 'rising', 'copies' ), true );
		$keys = array_keys( $items );
		$layout = $compare ? array( 'layout' => 'top', 'gap' => 10, 'imageSize' => 130, 'fontSize' => 15 ) : array();
		if ( $test || $compare || in_array( $o['look'] ?? '', array( 'standard', 'flyer', 'sale_focus' ), true ) ) {
			$focus = ! $test && ! $compare && 'sale_focus' === ( $o['look'] ?? '' );
			$layout += array( 'displayMode' => $focus ? 'sale_focus' : 'fixed', 'appearance' => ! $test && ! $compare && 'flyer' === ( $o['look'] ?? '' ) ? 'flyer' : 'standard' );
		}
		wp_enqueue_script( 'jab-box' );
		ob_start();
		?>
		<section class="jab-collection" data-jab-list="<?php echo esc_attr( $mode ); ?>" <?php if ( $sticky && ! $preview && ! is_preview() ) : ?>data-jab-sticky<?php endif; ?>>
			<?php if ( $title || $ranked ) : ?>
				<h3><?php echo esc_html( $title ?: self::MODES[ $mode ] ); ?></h3>
				<?php if ( $ranked ) : ?><p class="jab-list-note"><?php echo esc_html( ( $title ? self::MODES[ $mode ] . ' ・ ' : '' ) . wp_date( 'n/j H:i', get_option( 'jab_growth_ranks' )['at'] ?? time() ) . ' 集計' ); ?></p><?php endif; ?>
			<?php endif; ?>
			<?php if ( $compare ) : ?>
				<div class="jab-compare-scroll" role="region" aria-label="商品比較" tabindex="0">
				<table class="jab-compare"><thead><tr><th scope="col">商品</th>
				<?php foreach ( $keys as $i => $id ) : ?><th scope="col"><?php echo esc_html( Model::text( $o['names'][ $id ] ?? '' ) ?: '商品 ' . ( $i + 1 ) ); ?><?php if ( $id === (int) ( $o['best'] ?? 0 ) ) : ?><span>おすすめ</span><?php endif; ?></th><?php endforeach; ?>
				</tr></thead><tbody>
				<?php foreach ( array_slice( (array) ( $o['specs'] ?? array() ), 0, 12 ) as $spec ) :
					$key = Model::text( $spec['label'] ?? '' );
					if ( '' === $key ) {
						continue;
					}
					$values = array_map( static fn ( $id ) => Model::text( $spec['values'][ $id ] ?? '' ), $keys );
					?>
					<tr class="<?php echo count( array_unique( $values ) ) > 1 ? 'jab-difference' : ''; ?>"><th scope="row"><?php echo esc_html( $key ); ?></th>
					<?php foreach ( $values as $value ) : ?><td><?php echo esc_html( '' === $value ? '—' : $value ); ?></td><?php endforeach; ?></tr>
				<?php endforeach; ?>
				<tr><th scope="row">購入先</th>
			<?php endif; ?>
			<?php foreach ( $items as $id => $meta ) :
				$attrs = array( 'instanceId' => 'jab-list-' . $mode . '-' . $id, 'overrides' => array( 'design' => $layout ), 'experiment' => $test );
				?>
				<?php if ( $compare ) : ?><td><?php endif; ?>
				<div class="jab-list-entry" data-jab-until="<?php echo (int) $meta['end']; ?>">
					<?php if ( $ranked ) : ?><b class="jab-list-rank"><?php echo (int) array_search( $id, $keys, true ) + 1; ?>位</b><?php endif; ?>
					<?php echo Renderer::render( $id, $attrs, $article, $preview ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared card renderer. ?>
				</div>
				<?php if ( $compare ) : ?></td><?php endif; ?>
			<?php endforeach; ?>
			<?php if ( $compare ) : ?></tr></tbody></table></div><?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}
}
