<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Reports {
	private const LABELS = array(
		'store' => '販売サイト別クリック',
		'device' => '端末別',
		'source' => '流入元別',
		'day' => '日別の推移',
		'coupon' => 'クーポンとレビュー',
		'design' => 'デザイン比較（A/Bテスト）',
	);

	private static function input(): array {
		$today    = current_datetime();
		$period   = sanitize_key( wp_unslash( $_GET['period'] ?? '1' ) );
		$period   = in_array( $period, array( '1', '7', '30', 'custom' ), true ) ? $period : '1';
		$first    = $today->format( 'Y-m-d' );
		$last     = $first;
		$notice   = false;
		if ( 'custom' === $period ) {
			$start = sanitize_text_field( wp_unslash( $_GET['first'] ?? '' ) );
			$end   = sanitize_text_field( wp_unslash( $_GET['last'] ?? '' ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $start ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $end )
				&& Model::timestamp( $start ) && Model::timestamp( $end ) && $start <= $end && $end <= $last ) {
				$first = max( $start, ( new \DateTimeImmutable( $end, wp_timezone() ) )->modify( '-364 days' )->format( 'Y-m-d' ) );
				$last  = $end;
				$notice = $first !== $start;
			} else {
				$notice = true;
			}
		} else {
			$first = $today->modify( '-' . ( (int) $period - 1 ) . ' days' )->format( 'Y-m-d' );
		}
		$view  = 'article' === ( $_GET['view'] ?? '' ) ? 'article' : 'product';
		$focus = absint( $_GET['focus'] ?? 0 );
		$ab_product = absint( Model::text( wp_unslash( $_GET['ab_product'] ?? ( 'product' === $view ? (string) $focus : '' ) ) ) );
		$zeros = '1' === ( $_GET['zeros'] ?? '' );
		$from  = new \DateTimeImmutable( $first . ' 00:00:00', wp_timezone() );
		$to    = min( $today, new \DateTimeImmutable( $last . ' 23:59:59', wp_timezone() ) );
		$days  = $from->diff( new \DateTimeImmutable( $last, wp_timezone() ) )->days + 1;
		$insights = '1' === ( $_GET['insights'] ?? '' );
		return compact( 'period', 'first', 'last', 'notice', 'view', 'focus', 'zeros', 'ab_product', 'from', 'to', 'days', 'insights' );
	}

	private static function args( array $filters ): array {
		$args = array_intersect_key( $filters, array_fill_keys( array( 'period', 'first', 'last', 'view', 'focus', 'zeros' ), true ) );
		if ( $filters['ab_product'] || array_key_exists( 'ab_product', $_GET ) ) {
			$args['ab_product'] = $filters['ab_product'];
		}
		if ( ! empty( $filters['insights'] ) ) {
			$args['insights'] = 1;
		}
		return $args;
	}

	private static function utc( \DateTimeImmutable $date ): string {
		return gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
	}

	public static function todayClicks( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_unique( array_map( 'absint', $ids ) ) );
		if ( ! $ids || ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$today = current_datetime();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, COUNT(*) AS clicks FROM %i
				WHERE occurred_utc BETWEEN %s AND %s AND event_type='click' AND product_id IN ($placeholders)
				GROUP BY product_id",
				Analytics::table(), self::utc( $today->setTime( 0, 0 ) ), self::utc( $today ), ...$ids
			),
			ARRAY_A
		);
		return array_map( 'intval', array_column( (array) $rows, 'clicks', 'product_id' ) );
	}

	public static function productUrl( int $id ): string {
		return AdminUi::url( 'jab-analytics', array( 'period' => '1', 'view' => 'product', 'focus' => $id, 'ab_product' => $id ) );
	}

	private static function designWhere( array $filters, bool $by_product ): string {
		global $wpdb;
		$where = "e.variant IN ('jab-ab-standard','jab-ab-flyer') AND e.event_type IN ('impression','click')";
		if ( 'article' === $filters['view'] && $filters['focus'] ) {
			$where .= $wpdb->prepare( ' AND e.article_id = %d', $filters['focus'] );
		}
		if ( $by_product && $filters['ab_product'] ) {
			$where .= $wpdb->prepare( ' AND e.product_id = %d', $filters['ab_product'] );
		}
		return $where;
	}

	private static function designProducts( array $filters ): array {
		global $wpdb;
		$where = self::designWhere( $filters, false );
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_title FROM %i e INNER JOIN %i p ON p.ID = e.product_id
				WHERE e.occurred_utc BETWEEN %s AND %s AND p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft')
				AND $where ORDER BY p.post_title, p.ID",
				Analytics::table(), $wpdb->posts, self::utc( $filters['from'] ), self::utc( $filters['to'] ), Products::TYPE
			)
		);
		$selected = $filters['ab_product'];
		if ( $selected && ! in_array( $selected, array_map( 'intval', $ids ), true ) ) {
			$ids[] = $selected;
		}
		if ( $ids ) {
			_prime_post_caches( $ids, false, true );
		}
		$names = array();
		foreach ( $ids as $id ) {
			$names[ $id ] = self::name( 'product', (string) $id );
		}
		return $names;
	}

	private static function query( array $filters, string $group = '', ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null ): array {
		global $wpdb;
		$start = self::utc( $from ?? $filters['from'] );
		$end   = self::utc( $to ?? $filters['to'] );
		$table = Analytics::table();
		$keys  = array( 'product' => 'e.product_id', 'article' => 'e.article_id', 'store' => 'e.store_key', 'device' => 'e.device', 'source' => 'e.source', 'design' => 'e.variant' );
		$column = $keys[ $group ] ?? '';
		$select = $column ? "$column AS item, " : '';
		$where  = $wpdb->prepare( 'e.occurred_utc BETWEEN %s AND %s', $start, $end );
		if ( 'design' === $group ) {
			$where .= ' AND ' . self::designWhere( $filters, true );
		} elseif ( $filters['focus'] ) {
			$id_column = $keys[ $filters['view'] ];
			$where .= $wpdb->prepare( " AND $id_column = %d", $filters['focus'] );
		}
		if ( 'product' === $group && ! $filters['focus'] ) {
			$where .= ' AND e.product_id > 0';
		}
		if ( 'store' === $group ) {
			$where .= " AND e.event_type = 'click'";
		}
		$group_by = $column ? " GROUP BY $column ORDER BY clicks DESC, views DESC, item ASC" : '';
		$design_match = 'design' === $group ? 'AND c.variant=e.variant' : '';
		$matched  = $wpdb->prepare(
			"EXISTS (SELECT 1 FROM %i c WHERE c.page_view=e.page_view AND c.article_id=e.article_id AND c.product_id=e.product_id
				AND c.placement=e.placement $design_match AND c.event_type='click' AND c.occurred_utc BETWEEN %s AND %s)",
			$table, $start, $end
		);
		$zero_filter = $column && ! $filters['zeros'] && in_array( $group, array( 'product', 'article' ), true );
		$sql = $wpdb->prepare(
			"SELECT $select
			SUM(CASE WHEN e.event_type='impression' THEN 1 ELSE 0 END) AS views,
			SUM(CASE WHEN e.event_type='click' THEN 1 ELSE 0 END) AS clicks,
			SUM(CASE WHEN e.event_type='impression' AND $matched THEN 1 ELSE 0 END) AS matched,
			SUM(CASE WHEN e.event_type='coupon_view' AND e.store_key='coupon' THEN 1 ELSE 0 END) AS coupon_views,
			SUM(CASE WHEN e.event_type='copy' AND e.store_key='coupon' THEN 1 ELSE 0 END) AS copies,
			SUM(CASE WHEN e.event_type='after_copy' THEN 1 ELSE 0 END) AS after_copy,
			SUM(CASE WHEN e.event_type='review' THEN 1 ELSE 0 END) AS reviews
			FROM %i e WHERE $where" . ( $zero_filter ? ' GROUP BY ' . $column . ' HAVING clicks > 0 ORDER BY clicks DESC, views DESC, item ASC' : $group_by ),
			$table
		);
		return (array) $wpdb->get_results( $sql, ARRAY_A );
	}

	public static function articleMetrics( int $article, \DateTimeImmutable $from, \DateTimeImmutable $to, string $group = '' ): array {
		return self::query( array( 'from' => $from, 'to' => $to, 'focus' => $article, 'view' => 'article', 'zeros' => true ), $group );
	}

	public static function rate( array $row ): string {
		return empty( $row['views'] ) ? '—' : number_format_i18n( 100 * (int) $row['matched'] / (int) $row['views'], 2 ) . '%';
	}

	public static function name( string $group, string $value ): string {
		if ( 'design' === $group ) {
			return 'jab-ab-flyer' === $value ? __( 'チラシ風', 'jimmy-affiliate-box' ) : __( '標準', 'jimmy-affiliate-box' );
		}
		if ( 'product' === $group ) {
			if ( ! (int) $value ) {
				return __( '記事専用カード', 'jimmy-affiliate-box' );
			}
			$post = get_post( (int) $value );
			$data = $post && Products::TYPE === $post->post_type ? (array) get_post_meta( $post->ID, Products::META, true ) : array();
			return $post && Products::TYPE === $post->post_type
				? ( Products::fallbackName( $data + array( 'name' => $post->post_title ) ) ?: $post->post_title )
				: sprintf( __( '商品情報なし（#%d）', 'jimmy-affiliate-box' ), (int) $value );
		}
		if ( 'article' === $group ) {
			return get_the_title( (int) $value ) ?: sprintf( __( '記事情報なし（#%d）', 'jimmy-affiliate-box' ), (int) $value );
		}
		$labels = array(
			'device' => array( 'desktop' => 'パソコン', 'tablet' => 'タブレット', 'mobile' => 'スマホ' ),
			'source' => array( 'direct' => '直接', 'internal' => 'サイト内', 'search' => '検索', 'social' => 'SNS', 'referral' => '外部サイト' ),
		);
		return ( 'store' === $group ? Model::labels()[ $value ] ?? $value : $labels[ $group ][ $value ] ?? $value );
	}

	private static function days( array $filters ): array {
		$rows = array();
		$size = max( 1, (int) ceil( $filters['days'] / 30 ) );
		for ( $day = $filters['from']; $day <= $filters['to']; $day = $next ) {
			$next = $day->modify( "+$size days" );
			$finish = min( $filters['to'], $next->modify( '-1 second' ) );
			$name = $day->format( 'Y-m-d' );
			if ( $name !== $finish->format( 'Y-m-d' ) ) {
				$name .= ' ～ ' . $finish->format( 'Y-m-d' );
			}
			$rows[] = array( 'item' => $name ) + ( self::query( $filters, '', $day, $finish )[0] ?? array() );
		}
		return $rows;
	}

	private static function reviewJourneys( array $filters ): int {
		global $wpdb;
		$start = self::utc( $filters['from'] );
		$end = self::utc( $filters['to'] );
		$table = Analytics::table();
		$focus = '';
		if ( $filters['focus'] ) {
			$column = 'product' === $filters['view'] ? 'sale.product_id' : 'sale.article_id';
			$focus = $wpdb->prepare( " AND $column = %d", $filters['focus'] );
		}
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT review.session_hash) FROM %i review
			WHERE review.event_type='review' AND review.review_target>0 AND review.occurred_utc BETWEEN %s AND %s
			AND EXISTS (SELECT 1 FROM %i sale WHERE sale.session_hash=review.session_hash AND sale.event_type='click'
				AND sale.article_id=review.review_target AND sale.article_id<>review.article_id
				AND sale.occurred_utc BETWEEN review.occurred_utc AND %s $focus)",
			$table, $start, $end, $table, $end
		) );
	}

	private static function table( array $rows, string $group, array $filters, bool $drill = false ): void {
		if ( ! $rows ) {
			echo '<p class="jab-muted">' . esc_html__( 'この期間に該当する記録はありません。', 'jimmy-affiliate-box' ) . '</p>';
			return;
		}
		?>
		<div class="jab-table-scroll"><table class="widefat striped jab-data-table">
		<thead><tr>
			<th scope="col"><?php echo esc_html( 'product' === $group ? '商品名' : ( 'article' === $group ? '記事名' : '対象' ) ); ?></th>
			<?php if ( 'store' !== $group ) : ?><th scope="col">表示</th><?php endif; ?>
			<th scope="col">クリック</th>
			<?php if ( 'store' !== $group ) : ?><th scope="col">CTR</th><?php endif; ?>
		</tr></thead>
		<tbody>
		<?php foreach ( $rows as $row ) :
			$id = (int) $row['item'];
			$post = $id && in_array( $group, array( 'product', 'article' ), true ) ? get_post( $id ) : null;
			$url = $post && 'trash' !== $post->post_status ? ( 'product' === $group ? get_edit_post_link( $id, 'raw' ) : get_permalink( $id ) ) : '';
			?>
			<tr><th scope="row">
				<?php if ( $url ) : ?>
					<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( self::name( $group, (string) $row['item'] ) ); ?></a>
				<?php else : echo esc_html( self::name( $group, (string) $row['item'] ) ); endif; ?>
				<?php if ( $drill && $id ) : ?>
					<?php $drill_args = 'product' === $group ? array( 'focus' => $id, 'ab_product' => $id ) : array( 'focus' => $id ); ?>
					<br><a class="button button-small" href="<?php echo esc_url( AdminUi::url( 'jab-analytics', array_replace( self::args( $filters ), $drill_args ) ) ); ?>">内訳を見る</a>
				<?php endif; ?>
			</th>
			<?php if ( 'store' !== $group ) : ?><td><?php echo esc_html( number_format_i18n( (int) $row['views'] ) ); ?></td><?php endif; ?>
			<td><?php echo esc_html( number_format_i18n( (int) $row['clicks'] ) ); ?></td>
			<?php if ( 'store' !== $group ) : ?><td><?php echo esc_html( self::rate( $row ) ); ?></td><?php endif; ?>
			</tr>
		<?php endforeach; ?>
		</tbody></table></div>
		<?php
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$filters = self::input();
		$args    = self::args( $filters );
		$total   = $filters['insights'] ? array() : ( self::query( $filters )[0] ?? array() );
		$days    = $filters['days'];
		$prev    = $filters['insights'] ? array() : ( self::query( $filters, '', $filters['from']->modify( "-$days days" ), $filters['to']->modify( "-$days days" ) )[0] ?? array() );
		$clicks  = (int) ( $total['clicks'] ?? 0 );
		$change  = empty( $prev['clicks'] ) ? '' : sprintf( '%+.1f%%', 100 * ( $clicks - $prev['clicks'] ) / $prev['clicks'] );
		$view    = $filters['view'];
		$focus   = $filters['focus'];
		$group   = $focus ? ( 'product' === $view ? 'article' : 'product' ) : $view;
		$daily   = '1' === ( $_GET['daily'] ?? '' );
		?>
		<div class="wrap jab-workspace jab-analytics-page">
			<?php AdminUi::heading( 'jab-analytics', AdminUi::labels()['jab-analytics'], '商品や記事ごとのクリック数とクリック率を確認できます。' ); ?>
			<nav class="jab-work-nav" aria-label="分析の種類">
				<?php foreach ( array( 'クリック分析', '記事の改善候補' ) as $key => $label ) : ?>
					<a href="<?php echo esc_url( AdminUi::url( 'jab-analytics', array_replace( $args, array( 'insights' => $key ) ) ) ); ?>"<?php if ( $key === (int) $filters['insights'] ) : ?> aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="jab-card jab-report-toolbar">
				<div>
					<nav class="jab-period-nav" aria-label="集計期間">
						<?php foreach ( array( '1' => '今日', '7' => '過去7日', '30' => '過去30日' ) as $period => $label ) : ?>
							<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-analytics', array_replace( $args, array( 'period' => $period ) ) ) ); ?>"<?php if ( $filters['period'] === (string) $period ) : ?> aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</nav>
					<p class="jab-report-dates"><?php echo esc_html( $filters['first'] === $filters['last'] ? $filters['first'] : $filters['first'] . ' ～ ' . $filters['last'] ); ?></p>
					<?php if ( $filters['notice'] ) : ?><p role="status">集計できる期間をご確認ください。</p><?php endif; ?>
					<details<?php if ( 'custom' === $filters['period'] ) : ?> open<?php endif; ?>>
						<summary>任意期間を指定</summary>
						<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="jab-control-row">
							<input type="hidden" name="post_type" value="<?php echo esc_attr( Products::TYPE ); ?>">
							<input type="hidden" name="page" value="jab-analytics">
							<input type="hidden" name="period" value="custom">
							<?php foreach ( array_intersect_key( $args, array_flip( array( 'view', 'focus', 'zeros', 'ab_product', 'insights' ) ) ) as $field => $value ) : ?>
								<input type="hidden" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
							<?php endforeach; ?>
							<label>開始日 <input type="date" name="first" value="<?php echo esc_attr( $filters['first'] ); ?>" required></label>
							<label>終了日 <input type="date" name="last" value="<?php echo esc_attr( $filters['last'] ); ?>" required></label>
							<button class="button" type="submit">集計する</button>
						</form>
					</details>
				</div>
				<details><summary>レポートを出力</summary>
					<?php foreach ( ( $filters['insights'] ? array( 'md' => '改善候補をMarkdownで保存' ) : array( 'csv' => 'CSV', 'md' => 'Markdown' ) ) as $format => $caption ) : ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( $args + array( 'action' => 'jab_report', 'format' => $format ), admin_url( 'admin-post.php' ) ), 'jab_report' ) ); ?>"><?php echo esc_html( $caption ); ?></a>
					<?php endforeach; ?>
				</details>
			</div>
			<?php if ( $focus ) : ?>
				<div class="jab-card jab-report-toolbar">
					<h2><?php echo esc_html( self::name( $view, (string) $focus ) ); ?></h2>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-analytics', array_replace( $args, array( 'focus' => 0 ) ) ) ); ?>"><?php echo 'product' === $view ? '商品一覧に戻る' : '記事一覧に戻る'; ?></a>
				</div>
			<?php endif; ?>
			<?php if ( $filters['insights'] ) : ?>
				<?php InsightView::output( $filters ); ?>
				</div>
				<?php return; ?>
			<?php endif; ?>
			<?php AdminUi::stats( array(
				array( 'label' => 'クリック数', 'value' => number_format_i18n( $clicks ), 'note' => $change ? ( '1' === $filters['period'] ? '昨日の同時刻までと比べて ' : '前期間比 ' ) . $change : '' ),
				array( 'label' => 'カード表示数', 'value' => number_format_i18n( (int) ( $total['views'] ?? 0 ) ) ),
				array( 'label' => 'クリック率（CTR）', 'value' => self::rate( $total ), 'note' => number_format_i18n( (int) ( $total['matched'] ?? 0 ) ) . '表示でクリック' ),
			) ); ?>
			<section class="jab-card jab-report-breakdown">
				<div class="jab-report-toolbar">
					<nav class="jab-period-nav" aria-label="集計の切り替え">
						<?php foreach ( array( 'product' => '商品別', 'article' => '記事別' ) as $key => $caption ) : ?>
							<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-analytics', array_replace( $args, array( 'view' => $key, 'focus' => 0 ) ) ) ); ?>"<?php if ( $view === $key ) : ?> aria-current="page"<?php endif; ?>><?php echo esc_html( $caption ); ?></a>
						<?php endforeach; ?>
					</nav>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-analytics', array_replace( $args, array( 'zeros' => (int) ! $filters['zeros'] ) ) ) ); ?>"><?php echo $filters['zeros'] ? 'クリックのある項目だけ表示' : 'クリック0件も表示'; ?></a>
				</div>
				<?php self::table( self::query( $filters, $group ), $group, $filters, ! $focus ); ?>
			</section>
			<section class="jab-card" id="jab-report-details">
				<?php foreach ( self::LABELS as $key => $label ) : ?>
					<details class="jab-report-detail"<?php if ( 'design' === $key ) : ?> id="jab-design-comparison"<?php endif; ?><?php if ( ( 'day' === $key && $daily ) || ( 'design' === $key && isset( $args['ab_product'] ) ) ) : ?> open<?php endif; ?>><summary><?php echo esc_html( $label ); ?></summary>
						<?php if ( 'coupon' === $key ) : ?>
							<p><?php echo esc_html( self::couponSummary( $total ) ); ?></p>
							<p><?php echo esc_html( self::journeySummary( $filters ) ); ?></p>
						<?php elseif ( 'design' === $key ) : ?>
							<?php self::designComparison( $filters, $daily ); ?>
						<?php elseif ( 'day' === $key && ! $daily ) : ?>
							<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-analytics', $args + array( 'daily' => 1 ) ) . '#jab-report-details' ); ?>"><?php esc_html_e( '期間内の推移を表示', 'jimmy-affiliate-box' ); ?></a>
						<?php else : self::table( 'day' === $key ? self::days( $filters ) : self::query( $filters, $key ), $key, $filters ); endif; ?>
					</details>
				<?php endforeach; ?>
				<details class="jab-report-detail"><summary>計測の状態</summary>
					<p><?php echo esc_html( Model::settings()['tracking'] ? '計測オン' : '計測オフ' ); ?> · <?php echo esc_html( Analytics::compatibility() ); ?></p>
					<p><?php echo esc_html( self::note() ); ?></p>
				</details>
			</section>
		</div>
		<?php
	}

	private static function couponSummary( array $row ): string {
		return sprintf( 'クーポン表示 %1$d回・コピー %2$d回・コピー後の販売リンククリック %3$d回・レビューリンク %4$d回', $row['coupon_views'] ?? 0, $row['copies'] ?? 0, $row['after_copy'] ?? 0, $row['reviews'] ?? 0 );
	}

	private static function journeySummary( array $filters ): string {
		return sprintf(
			/* translators: %s: number of sessions. */
			__( '関連記事リンクから移動し、移動先で販売リンクがクリックされたタブ内セッションは %s 件です。', 'jimmy-affiliate-box' ),
			number_format_i18n( self::reviewJourneys( $filters ) )
		);
	}

	private static function note(): string {
		$since = (int) get_option( 'jab_analytics_admin_excluded_at', 0 );
		$history = $since ? ' 管理者の表示を除く計測への切替 ' . wp_date( 'Y/m/d H:i', $since ) . '。それ以前には管理者の表示が含まれる場合があります。' : '';
		return 'CTRは販売リンクを1回以上押された表示の割合です。表示数が少ない場合は参考値です。' . $history;
	}

	private static function designs( array $filters ): array {
		$rows = array_column( self::query( $filters, 'design' ), null, 'item' );
		return array(
			$rows['jab-ab-standard'] ?? array( 'item' => 'jab-ab-standard', 'views' => 0, 'clicks' => 0, 'matched' => 0 ),
			$rows['jab-ab-flyer'] ?? array( 'item' => 'jab-ab-flyer', 'views' => 0, 'clicks' => 0, 'matched' => 0 ),
		);
	}

	private static function designComparison( array $filters, bool $daily ): void {
		$products = self::designProducts( $filters );
		$designs  = self::designs( $filters );
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) . '#jab-design-comparison' ); ?>" class="jab-ab-filter">
			<input type="hidden" name="post_type" value="<?php echo esc_attr( Products::TYPE ); ?>">
			<input type="hidden" name="page" value="jab-analytics">
			<?php foreach ( array_diff_key( self::args( $filters ), array( 'ab_product' => true ) ) as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<?php if ( $daily ) : ?><input type="hidden" name="daily" value="1"><?php endif; ?>
			<label for="jab-ab-product"><?php esc_html_e( '比較する商品', 'jimmy-affiliate-box' ); ?></label>
			<select id="jab-ab-product" name="ab_product">
				<option value="0"><?php esc_html_e( '全商品', 'jimmy-affiliate-box' ); ?></option>
				<?php foreach ( $products as $id => $name ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $filters['ab_product'], $id ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
			<button class="button" type="submit"><?php esc_html_e( '比較する', 'jimmy-affiliate-box' ); ?></button>
		</form>
		<?php if ( ! $products ) : ?>
			<p class="jab-muted"><?php esc_html_e( 'この期間に商品別のテスト記録はありません。', 'jimmy-affiliate-box' ); ?></p>
		<?php endif; ?>
		<?php self::table( $designs, 'design', $filters ); ?>
		<?php if ( min( array_column( $designs, 'views' ) ) < 100 ) : ?>
			<p><?php esc_html_e( '判定保留。どちらかの表示数が100件未満です。', 'jimmy-affiliate-box' ); ?></p>
		<?php endif; ?>
		<?php
	}

	public static function export(): void {
		Admin::requireAdmin( 'jab_report' );
		$filters = self::input();
		$group = $filters['focus'] ? ( 'product' === $filters['view'] ? 'article' : 'product' ) : $filters['view'];
		$totals = self::query( $filters )[0] ?? array();
		$groups = array( '合計' => array( array( 'item' => '合計' ) + $totals ), $group => self::query( $filters, $group ), 'day' => self::days( $filters ) );
		foreach ( array( 'store', 'device', 'source' ) as $dimension ) {
			$groups[ $dimension ] = self::query( $filters, $dimension );
		}
		$groups['design'] = self::designs( $filters );
		$headers = array( '分類', '対象', '表示数', 'クリック数', 'CTR', 'クーポン表示', 'コピー', 'コピー後クリック', 'レビューリンク' );
		$markdown = 'md' === sanitize_key( wp_unslash( $_GET['format'] ?? '' ) );
		$stream = null;
		if ( $markdown ) {
			nocache_headers();
			header( 'Content-Type: text/markdown; charset=UTF-8' );
			header( 'Content-Disposition: attachment; filename="affiliate-box-report.md"' );
			echo '# Affiliate Box ' . esc_html( $filters['first'] . ' ～ ' . $filters['last'] ) . "\n\n" . esc_html( self::note() ) . "\n\n" . esc_html( self::journeySummary( $filters ) ) . "\n\n";
			echo '| ' . implode( ' | ', $headers ) . " |\n|" . str_repeat( ' --- |', count( $headers ) ) . "\n";
		} else {
			$stream = Admin::csv( 'affiliate-box-report.csv' );
			Admin::csvRow( $stream, $headers );
		}
		foreach ( $groups as $dimension => $rows ) {
			foreach ( $rows as $row ) {
				$label = self::LABELS[ $dimension ] ?? ( 'product' === $dimension ? '商品' : ( 'article' === $dimension ? '記事' : $dimension ) );
				if ( 'design' === $dimension && $filters['ab_product'] ) {
					$label .= ' — ' . self::name( 'product', (string) $filters['ab_product'] );
				}
				$values = array( $label, self::name( $dimension, (string) $row['item'] ),
					(string) ( $row['views'] ?? 0 ), (string) ( $row['clicks'] ?? 0 ), self::rate( $row ), (string) ( $row['coupon_views'] ?? 0 ), (string) ( $row['copies'] ?? 0 ), (string) ( $row['after_copy'] ?? 0 ), (string) ( $row['reviews'] ?? 0 ) );
				if ( $markdown ) {
					echo '| ' . implode( ' | ', array_map( static fn ( $v ) => str_replace( array( '|', "\r", "\n" ), array( '\\|', ' ', ' ' ), esc_html( $v ) ), $values ) ) . " |\n";
				} else {
					Admin::csvRow( $stream, $values );
				}
			}
		}
		if ( $markdown ) {
			InsightView::output( $filters, true );
		}
		exit;
	}
}
