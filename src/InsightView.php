<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Shared rows and definitions for the dashboard and Markdown. */
final class InsightView {
	private static function num( $n ): string {
		return null === $n ? '—' : number_format_i18n( (int) $n );
	}

	private static function ctr( array $row ): string {
		return $row ? Insights::percent( $row['matched'], $row['views'] ) : '—';
	}

	private static function label( int $id, string $type = 'product' ): string {
		return $id ? Reports::name( $type, (string) $id ) : '—';
	}

	private static function edit( array $row ): void {
		foreach ( array( 'article' => '記事を編集', 'product' => '商品を編集' ) as $key => $label ) {
			$url = empty( $row[ $key ] ) ? '' : get_edit_post_link( $row[ $key ], 'raw' );
			if ( $url ) {
				echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
			}
		}
		if ( ! empty( $row['article'] ) && current_user_can( 'manage_options' ) ) {
			echo '<a class="button" href="' . esc_url( Growth::url( 'changes', array( 'article' => (int) $row['article'] ) ) ) . '">変更を記録</a> ';
		}
	}

	private static function md( array $cells ): void {
		$safe = array_map( static fn ( $v ) => str_replace( array( '\\', '|', "\n", "\r", '[', ']', chr( 96 ), '*' ), array( '\\\\', '\\|', ' ', ' ', '\\[', '\\]', '\\' . chr( 96 ), '\\*' ), esc_html( wp_strip_all_tags( (string) $v ) ) ), $cells );
		echo '| ' . implode( ' | ', $safe ) . " |\n";
	}

	private static function section( string $title, string $note, array $head, array $rows, bool $md ): void {
		if ( $md ) {
			echo "\n## " . esc_html( $title ) . "\n\n" . esc_html( $note ) . "\n\n";
			self::md( $head );
			self::md( array_fill( 0, count( $head ), '---' ) );
			foreach ( $rows as $row ) {
				self::md( $row['cells'] );
			}
			return;
		}
		?>
		<section class="jab-card jab-insights">
			<h2><?php echo esc_html( $title ); ?></h2>
			<p><?php echo esc_html( $note ); ?></p>
			<?php if ( ! $rows ) : ?>
				<p>この期間に該当するデータはありません。</p>
			<?php elseif ( isset( $rows[0]['idea'] ) ) : ?>
				<?php foreach ( $rows as $i => $row ) : ?>
					<details class="jab-idea"<?php if ( ! $i ) : ?> open<?php endif; ?>>
						<summary>
							<span><b><?php echo esc_html( $row['cells'][0] ); ?></b><small><?php echo esc_html( $row['cells'][1] ); ?></small></span>
							<?php foreach ( array( 2, 3, 4, 5 ) as $j ) : ?>
								<span><small><?php echo esc_html( $head[ $j ] ); ?></small><b><?php echo esc_html( $row['cells'][ $j ] ); ?></b></span>
							<?php endforeach; ?>
						</summary>
						<div class="jab-advice">
							<strong><?php echo esc_html( $row['cells'][6] ); ?></strong>
							<p><?php echo esc_html( $row['cells'][7] ); ?></p>
							<?php self::edit( $row ); ?>
						</div>
					</details>
				<?php endforeach; ?>
			<?php else : ?>
				<div class="jab-insight-scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr( $title ); ?>">
					<table class="widefat striped jab-data-table">
						<thead><tr><?php foreach ( $head as $text ) : ?><th scope="col"><?php echo esc_html( $text ); ?></th><?php endforeach; ?></tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
							<?php foreach ( $row['cells'] as $i => $value ) : ?>
								<td>
									<?php if ( ! $i && ! empty( $row['focus'] ) ) : ?>
										<a href="<?php echo esc_url( add_query_arg( array( 'view' => 'product', 'focus' => $row['focus'] ) ) ); ?>"><?php echo esc_html( $value ); ?></a>
									<?php else : ?>
										<?php echo esc_html( $value ); ?>
									<?php endif; ?>
									<?php if ( ! $i && ! empty( $row['article'] ) ) : ?>
										<br><?php self::edit( $row ); ?>
									<?php endif; ?>
								</td>
							<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	public static function output( array $filters, bool $md = false ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		try {
			$data = Insights::build( $filters );
		} catch ( \Throwable ) {
			echo $md ? "\n\n改善候補を集計できませんでした。\n" : '<p role="alert">改善候補を集計できませんでした。期間を短くしてお試しください。</p>';
			return;
		}
		$t = $data['traffic'];
		$status = match ( $t['status'] ) {
			'ready' => $t['pv'] ? 'Jimmy PV Monitor 連携中' . ( null === $t['paths'] ? '' : ' ・ Proの移動回数に対応' ) : 'Jimmy PV Monitor 連携中 ・ 期間内の公開記事PVがありません。',
			'error' => '記事PVを取得できませんでした。カードの集計だけを表示しています。',
			'unsupported' => 'このバージョンのJimmy PV Monitorでは記事PVを取得できません。',
			default => 'Jimmy PV Monitorを有効にすると、記事PVとカード到達率を比較できます。',
		};
		if ( $t['limited'] ) {
			$status .= ' 一部の連携データに取得上限または欠損があります。';
		}
		if ( ! Model::settings()['tracking'] ) {
			$status .= ' 商品カードの計測は現在オフです。';
		}
		$note = '到達率は商品が見えたページ表示数を記事PVで割った推定値です。CTRはクリックされたカード表示の割合です。分母がない場合や到達数がPVを超えた場合は「—」を表示します。クリックは購入を意味しません。';
		if ( $md ) {
			echo "\n## 記事の改善候補\n\n" . esc_html( $status . ' ' . $note ) . "\n";
		} else {
			echo '<div class="jab-card jab-insights"><strong>' . esc_html( $status ) . '</strong><p>' . esc_html( $note ) . '</p></div>';
		}
		$rows = array();
		foreach ( array_slice( $data['ideas'], 0, 100 ) as $item ) {
			$article = (int) $item['article_id'];
			$product = (int) $item['product_id'];
			$cells = array( self::label( $article, 'article' ), self::label( $product ), self::num( $item['pv'] ), Insights::percent( $item['reached'], $item['pv'] ), self::ctr( $item ), self::num( $item['clicks'] ), $item['label'], $item['detail'] . ' カード表示は' . self::num( $item['views'] ) . '回、同じページ内の重複を除くと' . self::num( $item['reached'] ) . '回です。' );
			$rows[] = compact( 'article', 'product', 'cells' ) + array( 'idea' => true );
		}
		self::section( '記事別の改善候補', '同じ商品の他記事より到達率やCTRが25%以上低い記事を優先します。最大100件。' . ( $md ? '' : ' 記事名を押すと理由と改善案が開きます。' ), array( '掲載記事', '商品', '記事PV', '推定到達率', 'カードCTR', 'クリック数', '見直す点', '根拠と改善案' ), $rows, $md );
		if ( $t['pv'] ) {
			$rows = array();
			foreach ( array_slice( $data['audit'], 0, 100 ) as [ $article, $product, $pv, $reason ] ) {
				$cells = array( self::label( $article, 'article' ), self::num( $pv ), self::label( $product ), $reason );
				$rows[] = compact( 'cells', 'article', 'product' );
			}
			self::section( 'カードの追加・更新候補', 'PV上位50記事の現在の本文と商品設定を確認。リンク照合は最近更新した500商品、商品設定の確認は100件まで。テンプレートや記事ごとの変更は実際の記事で確認してください。', array( '記事', 'PV', '商品', '確認ポイント' ), $rows, $md );
		}
		$rows = array();
		foreach ( $data['products'] as $id => $r ) {
			$rows[] = array( 'focus' => $id, 'cells' => array( self::label( $id ), self::num( $r['articles'] ), self::num( $r['pv'] ), Insights::percent( $r['reached'], $r['pv'] ), self::num( $r['views'] ), self::num( $r['clicks'] ), self::ctr( $r ), $r['pv'] ? number_format_i18n( $r['clicks'] * 1000 / $r['pv'], 1 ) : '—' ) );
		}
		self::section( '商品別のクリック効率', '商品名から記事別に絞り込めます。表示またはクリックを記録した記事のPVを商品ごとに集計します。記事専用カードは商品別集計から除きます。', array( '商品', '記事数', '記事PV', '推定到達率', '表示', 'クリック', 'CTR', 'クリック / 1,000 PV' ), $rows, $md );
		$rows = array();
		foreach ( $data['trends'] as [ $id, $prev, $now, $why ] ) {
			$cells = array( self::label( $id ), $why );
			foreach ( array( 'pv', 'clicks' ) as $key ) {
				$cells[] = self::num( $prev[ $key ] ?? null ) . ' → ' . self::num( $now[ $key ] );
			}
			$cells[] = self::ctr( $prev ) . ' → ' . self::ctr( $now );
			$rows[] = array( 'focus' => $id, 'cells' => $cells );
		}
		self::section( '注目商品', '前期間（' . $data['comparison'] . '）→ 選択期間。今日を含む場合は本日途中までの速報値です。掲載記事の増減やデータの保存期間にも影響されます。', array( '商品', '変化', '記事PV', 'クリック', 'CTR' ), $rows, $md );
		$rows = array();
		$promos = $data['promos'];
		foreach ( Insights::CAMPAIGNS as $key => $label ) {
			if ( ! isset( $promos['summary'][ $key ] ) ) {
				continue;
			}
			foreach ( array( 'all' => $promos['summary'][ $key ] ) + ( $promos['arms'][ $key ] ?? array() ) as $arm => $r ) {
				$design = match ( $arm ) {
					'jab-ab-standard' => 'A/B 標準', 'jab-ab-flyer' => 'A/B チラシ風', default => '全体',
				};
				$rows[] = array( 'cells' => array( $label, $design, self::num( $r['views'] ), self::num( $r['clicks'] ), self::ctr( $r ), self::num( $r['copies'] ), self::num( $r['after_copy'] ) ) );
			}
		}
		self::section( 'セール・クーポン別の反応', '初回表示時の状態別に、同じ表示に対応する操作を集計します。A/Bは全体の内訳です。判定できなかった' . self::num( $promos['unknown'] ) . '表示を除外しました。件数が少ない場合や商品・時期が異なる場合、効果は断定できません。', array( '表示内容', 'デザイン', '表示', 'クリック', 'CTR', 'コピー', 'コピー後クリック' ), $rows, $md );
		if ( null !== $t['paths'] ) {
			$rows = array();
			foreach ( $data['paths'] as [ $a, $b, $n, $clicks ] ) {
				$rows[] = array( 'cells' => array( self::label( $a, 'article' ), self::label( $b, 'article' ), self::num( $n ), self::num( $clicks ) ) );
			}
			self::section( '商品がある記事への移動（Pro）', '移動先のクリックは、すべての流入元を含む記事の集計です。同一訪問でのクリック数は分かりません。行をまたいで合計しないでください。', array( '移動元', '移動先', '移動回数', '移動先のカードクリック' ), $rows, $md );
		}
	}
}
