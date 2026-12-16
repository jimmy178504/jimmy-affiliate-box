<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

/** Aggregate-only evaluation and client reports. Never join a visitor to an order. */
final class Impact {
	private const TYPES = array( 'provided' => '商品提供', 'loan' => '貸し出し', 'review' => '記事制作', 'other' => 'その他' );
	private const STATES = array( 'draft' => '準備中', 'submitted' => '提出済み', 'done' => '完了' );

	public static function clicks( \DateTimeImmutable $from, \DateTimeImmutable $to, bool $products = false ): array {
		global $wpdb;
		$key = $products ? 'product_id' : 'article_id';
		$list = $wpdb->get_results( $wpdb->prepare(
			"SELECT %i AS item, COUNT(*) AS clicks FROM %i WHERE event_type='click' AND occurred_utc BETWEEN %s AND %s GROUP BY %i",
			$key, Analytics::table(), gmdate( 'Y-m-d H:i:s', $from->getTimestamp() ), gmdate( 'Y-m-d H:i:s', $to->getTimestamp() ), $key
		), ARRAY_A );
		return array_map( 'intval', array_column( $list, 'clicks', 'item' ) );
	}

	private static function article( $id ): int {
		$id = is_int( $id ) ? (string) $id : Model::text( $id );
		$post = ctype_digit( $id ) && (int) $id ? get_post( (int) $id ) : null;
		return $post && in_array( $post->post_type, array( 'post', 'page' ), true ) && current_user_can( 'edit_post', $post->ID ) ? $post->ID : 0;
	}

	public static function saveNote( array $input ): void {
		$notes = (array) get_option( 'jab_growth_notes', array() );
		$article = self::article( $input['article'] ?? '' );
		$date = Earnings::date( Model::text( $input['date'] ?? '' ) );
		$note = Model::text( $input['note'] ?? '' );
		if ( ! $article || ! $date || $date > wp_date( 'Y-m-d' ) || '' === $note || strlen( $note ) > 600 ) {
			throw new \InvalidArgumentException( '記事IDと変更日、変更内容を確認してください。' );
		}
		array_unshift( $notes, compact( 'article', 'date', 'note' ) );
		update_option( 'jab_growth_notes', array_slice( $notes, 0, 100 ), false );
	}

	private static function metrics( int $id, \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		$line = Reports::articleMetrics( $id, $from, $to )[0] ?? array();
		$pv = PvBridge::read( $from, $to, false )['pv'][ $id ] ?? 0;
		return array( $from->format( 'Y/m/d' ) . ' 〜 ' . $to->format( 'm/d' ), $pv ?: '—', (int) ( $line['views'] ?? 0 ), (int) ( $line['clicks'] ?? 0 ), Reports::rate( $line ), (int) ( $line['copies'] ?? 0 ) );
	}

	private static function coverage( \DateTimeImmutable $from ): bool {
		return $from >= current_datetime()->modify( '-' . (int) Model::settings()['retention'] . ' days' );
	}

	public static function changes(): void {
		echo '<section class="jab-card"><h2>記事を直した効果を確認</h2><p>変更当日と今日は除き、前後同じ日数で最大7日間を比較します。セールや流入の変化にもご注意ください。PVはJimmy PV Monitorとの連携時に表示します。</p>';
		Growth::form( 'note', 'jab-grow-row' );
		?>
		<label>記事ID<input type="number" name="article" min="1" required value="<?php echo esc_attr( self::article( $_GET['article'] ?? '' ) ?: '' ); ?>"></label>
		<label>変更日<input type="date" name="date" required value="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"></label>
		<label>変更内容<input name="note" required maxlength="160" placeholder="例　比較表を追加"></label>
		<button class="button button-primary">記録する</button></form>
		<?php
		$notes = (array) get_option( 'jab_growth_notes', array() );
		$page = max( 1, min( 20, absint( $_GET['notes'] ?? 1 ) ) );
		$today = current_datetime()->setTime( 0, 0 );
		foreach ( array_slice( $notes, ( $page - 1 ) * 5, 5 ) as $note ) {
			$id = self::article( $note['article'] );
			if ( ! $id ) {
				continue;
			}
			echo '<h3>' . esc_html( $note['date'] . '　' . get_the_title( $id ) . '　' . $note['note'] ) . '</h3>';
			$date = new \DateTimeImmutable( $note['date'], wp_timezone() );
			$n = min( 7, (int) $date->diff( $today )->format( '%r%a' ) - 1 );
			if ( $n < 1 ) {
				echo '<p>変更の翌日分が集まるまでお待ちください。</p>';
				continue;
			}
			$from = $date->modify( "-$n days" );
			if ( ! self::coverage( $from ) ) {
				echo '<p>計測データの保持期間を超えているため比較できません。</p>';
				continue;
			}
			Growth::table( array( '変更', '期間', '記事PV', 'カード表示', 'クリック', 'CTR', 'コピー' ), array(
				array_merge( array( '前' ), self::metrics( $id, $from, $date->modify( '-1 second' ) ) ),
				array_merge( array( '後' ), self::metrics( $id, $date->modify( '+1 day' ), $date->modify( "+$n days" )->setTime( 23, 59, 59 ) ) ),
			) );
		}
		for ( $i = 1; count( $notes ) > 5 && $i <= ceil( count( $notes ) / 5 ); ++$i ) {
			echo '<a class="button" href="' . esc_url( Growth::url( 'changes', array( 'notes' => $i ) ) ) . '">' . (int) $i . '</a> ';
		}
		echo '</section>';
		self::experiments();
	}

	private static function experiments(): void {
		global $wpdb;
		$since = current_datetime()->setTime( 0, 0 )->modify( '-29 days' );
		$records = $wpdb->get_results( $wpdb->prepare(
			"SELECT article_id, product_id, variant, SUM(seen) AS views, SUM(taps) AS clicks, SUM(seen=1 AND taps>0) AS matched
			FROM (SELECT article_id, product_id, variant, placement, page_view, MAX(event_type='impression') AS seen, SUM(event_type='click') AS taps
				FROM %i WHERE variant LIKE 'jab-x-%%' AND occurred_utc >= %s AND event_type IN ('impression','click')
				AND (variant NOT LIKE 'jab-x-sticky-%%' OR device='mobile')
				GROUP BY article_id, product_id, variant, placement, page_view) AS events
			GROUP BY article_id, product_id, variant ORDER BY article_id, product_id, variant",
			Analytics::table(), gmdate( 'Y-m-d H:i:s', $since->getTimestamp() )
		), ARRAY_A );
		echo '<section class="jab-card"><h2>商品別A/Bテスト・過去30日間</h2><p>「Affiliate Box 商品リスト」ブロックでテストを選べます。Aは元の表示、Bは先頭2ボタンの入れ替え、商品リンクに「で見る」を追加、スマホの追従表示、クーポン非表示のうち選んだ1つです。追従はスマホのみ集計します。</p>';
		echo '<p>CTRは表示のうちクリックされた割合です。100表示未満またはクリックされた表示が5回未満の群には「少数」と表示します。差が偶然かどうかは判定しません。</p>';
		if ( ! self::coverage( $since ) ) {
			echo '<p>保持期間内のデータのみを集計しています。</p>';
		}
		$rows = array();
		foreach ( $records as $r ) {
			if ( preg_match( '/^jab-x-([a-z]+)-([ab])$/D', $r['variant'], $m ) && isset( Collection::TESTS[ $m[1] ] ) ) {
				$rows[] = array( Reports::name( 'article', $r['article_id'] ), Reports::name( 'product', $r['product_id'] ), Collection::TESTS[ $m[1] ], strtoupper( $m[2] ), $r['views'], $r['clicks'], Reports::rate( $r ), $r['views'] < 100 || $r['matched'] < 5 ? '少数' : '' );
			}
		}
		Growth::table( array( '記事', '商品', '変更点', '群', '表示', 'クリック', 'CTR', '注意' ), $rows );
		echo '</section>';
	}

	public static function saveProject( array $input ): void {
		$projects = (array) get_option( 'jab_growth_projects', array() );
		$id = Model::text( $input['project'] ?? '' );
		if ( '' !== $id && ! isset( $projects[ $id ] ) ) {
			throw new \InvalidArgumentException( '記録が見つかりません。' );
		}
		$article = self::article( $input['article'] ?? '' );
		$brand = Model::text( $input['brand'] ?? '' );
		$type = Model::text( $input['kind'] ?? '' );
		$state = Model::text( $input['state'] ?? '' );
		$fee = Model::text( $input['fee'] ?? '' );
		$paid = ! empty( $input['paid'] );
		$due = Earnings::date( Model::text( $input['due'] ?? '' ) );
		$return = Earnings::date( Model::text( $input['return'] ?? '' ) );
		if ( '' === $brand || strlen( $brand ) > 300 || ! isset( self::TYPES[ $type ], self::STATES[ $state ] )
			|| ( ! empty( $input['article'] ) && ! $article ) || ! preg_match( '/^\d{0,10}$/D', $fee )
			|| ( ! empty( $input['due'] ) && ! $due ) || ( ! empty( $input['return'] ) && ! $return ) ) {
			throw new \InvalidArgumentException( '案件名・日付・記事ID・金額を確認してください。' );
		}
		$projects[ $id ?: wp_generate_uuid4() ] = compact( 'article', 'brand', 'type', 'state', 'fee', 'paid', 'due', 'return' );
		update_option( 'jab_growth_projects', $projects, false );
	}

	public static function projects(): void {
		$projects = (array) get_option( 'jab_growth_projects', array() );
		$id = sanitize_key( $_GET['edit'] ?? '' );
		$p = $projects[ $id ] ?? array();
		echo '<section class="jab-card"><h2>' . ( $p ? '案件を編集' : 'PR案件を追加' ) . '</h2><p>記事IDを登録すると、一覧から報告書を作成できます。案件名や報酬は報告書に含みません。</p>';
		Growth::form( 'project', 'jab-grow-row' );
		?>
		<input type="hidden" name="project" value="<?php echo esc_attr( $p ? $id : '' ); ?>">
		<label>案件名<input name="brand" maxlength="80" required value="<?php echo esc_attr( $p['brand'] ?? '' ); ?>"></label>
		<label>記事ID<input name="article" type="number" min="1" value="<?php echo esc_attr( ( $p['article'] ?? 0 ) ?: '' ); ?>"></label>
		<label>種類<?php Growth::select( 'kind', self::TYPES, $p['type'] ?? '' ); ?></label>
		<label>提出期限<input name="due" type="date" value="<?php echo esc_attr( $p['due'] ?? '' ); ?>"></label>
		<label>返却期限<input name="return" type="date" value="<?php echo esc_attr( $p['return'] ?? '' ); ?>"></label>
		<label>報酬（円）<input name="fee" type="number" min="0" max="9999999999" value="<?php echo esc_attr( $p['fee'] ?? '' ); ?>"></label>
		<label>進捗<?php Growth::select( 'state', self::STATES, $p['state'] ?? '' ); ?></label>
		<label><span><input type="checkbox" value="1" name="paid" <?php checked( ! empty( $p['paid'] ) ); ?>> 入金済み</span></label>
		<button class="button button-primary">案件を保存</button></form></section>
		<?php
		foreach ( array_reverse( $projects, true ) as $key => $v ) {
			$dates = array();
			foreach ( array( 'due' => '提出', 'return' => '返却' ) as $field => $label ) {
				if ( $v[ $field ] ) {
					$past = $v[ $field ] < wp_date( 'Y-m-d' ) && 'done' !== $v['state'] && ( 'return' === $field || 'draft' === $v['state'] );
					$dates[] = $label . ' ' . $v[ $field ] . ( $past ? '（期限を確認）' : '' );
				}
			}
			echo '<div class="jab-growth-item jab-card"><div><strong>' . esc_html( $v['brand'] . '　' . self::TYPES[ $v['type'] ] . ' ・ ' . self::STATES[ $v['state'] ] ) . '</strong><p>' . esc_html( implode( '　', $dates ) . '　' . ( '' === $v['fee'] ? '' : Growth::money( $v['fee'] ) . ( $v['paid'] ? ' 入金済み' : ' 未入金' ) ) ) . '</p></div>';
			echo '<a class="button" href="' . esc_url( Growth::url( 'pr', array( 'edit' => $key ) ) ) . '">編集</a>';
			if ( self::article( $v['article'] ) ) {
				echo '<a class="button" href="' . esc_url( Growth::url( 'pr', array( 'article' => $v['article'] ) ) . '#jab-report' ) . '">報告書を作る</a>';
			}
			echo '</div>';
		}
		[ $from, $to ] = Growth::period();
		echo '<h2 id="jab-report">記事別の報告書</h2>';
		Growth::dates( 'pr', $from, $to );
		$article = self::article( $_GET['article'] ?? '' );
		if ( ! $article ) {
			echo '<p>集計する記事のIDを指定してください。</p>';
			return;
		}
		if ( ! self::coverage( $from ) ) {
			echo '<p>計測データの保持期間内で選び直してください。</p>';
			return;
		}
		echo '<button type="button" class="button button-primary" data-jab-print>報告書を印刷・PDFに保存</button>';
		echo '<section class="jab-pr-report jab-card"><h2>記事掲載レポート</h2><h3>' . esc_html( get_the_title( $article ) ) . '</h3>';
		Growth::table( array( '期間', '記事PV', 'カード表示', 'クリック', 'CTR', 'クーポンコピー' ), array( self::metrics( $article, $from, $to ) ) );
		foreach ( array( 'store' => '購入先', 'device' => '端末', 'source' => '流入元' ) as $group => $label ) {
			$rows = array();
			foreach ( Reports::articleMetrics( $article, $from, $to, $group ) as $r ) {
				if ( $r['clicks'] ) {
					$rows[] = array( Reports::name( $group, $r['item'] ), $r['clicks'] );
				}
			}
			if ( $rows ) {
				Growth::table( array( $label, 'クリック数' ), $rows );
			}
		}
		echo '<p>記事内の全商品カードが対象です。CTRはカード表示のうち購入先がクリックされた割合です。クリック数は購入件数を示しません。「—」は算出できない項目です。</p></section>';
	}
}
