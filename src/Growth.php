<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Growth {
	public const TABS = array( 'income' => '収益', 'import' => '成果を取り込む', 'health' => '商品を点検', 'changes' => '改善の効果', 'pr' => 'PR案件・報告書' );

	public static function register(): void {
		add_action( 'wp_ajax_jab_growth_lookup', array( self::class, 'lookup' ) );
		add_action( 'admin_post_jab_growth', array( self::class, 'save' ) );
		add_action( 'jab_growth_scan', array( Health::class, 'scan' ) );
		add_action( 'jab_growth_step', array( Health::class, 'scan' ) );
		add_action( 'admin_init', static function () {
			if ( current_user_can( 'manage_options' ) && ! wp_next_scheduled( 'jab_growth_scan' ) ) {
				wp_schedule_event( time() + 120, 'daily', 'jab_growth_scan' );
			}
		} );
		add_action( 'admin_enqueue_scripts', static function () {
			if ( 'jab-growth' === ( $_GET['page'] ?? '' ) && current_user_can( 'manage_options' ) ) {
				wp_enqueue_style( 'jab-growth', JAB_URL . 'assets/growth.css', array( 'jab-workspace' ), JAB_VERSION );
				wp_enqueue_script( 'jab-growth', JAB_URL . 'assets/growth.js', array(), JAB_VERSION, true );
				wp_localize_script( 'jab-growth', 'jabGrowth', array( 'nonce' => wp_create_nonce( 'jab_growth_lookup' ) ) );
			}
		} );
		add_action( 'admin_notices', array( Health::class, 'notice' ) );
	}

	public static function lookup(): void {
		check_ajax_referer( 'jab_growth_lookup' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$search = Model::text( wp_unslash( $_POST['term'] ?? '' ) );
		$hits = array();
		if ( '' !== $search ) {
			$posts = get_posts( array(
				'post_type' => array( 'post', 'page' ), 'post_status' => array( 'publish', 'draft', 'future', 'private' ),
				's' => $search, 'search_columns' => array( 'post_title' ), 'numberposts' => 10,
			) );
			foreach ( $posts as $post ) {
				if ( current_user_can( 'edit_post', $post->ID ) ) {
					$hits[] = array( 'id' => $post->ID, 'title' => $post->post_title );
				}
			}
		}
		wp_send_json_success( $hits );
	}

	public static function url( string $tab, array $args = array() ): string {
		return AdminUi::url( 'jab-growth', array( 'tab' => $tab ) + $args );
	}

	public static function form( string $task, string $class = '' ): void {
		echo '<form method="post" class="' . esc_attr( $class ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="jab_growth"><input type="hidden" name="task" value="' . esc_attr( $task ) . '">';
		wp_nonce_field( 'jab_growth_' . $task, '_wpnonce', false );
	}

	public static function select( string $name, array $labels, string $value = '' ): void {
		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( $labels as $key => $label ) {
			echo '<option value="' . esc_attr( (string) $key ) . '"' . selected( $value, (string) $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	public static function save(): void {
		$input = wp_unslash( $_POST );
		$task = sanitize_key( $input['task'] ?? '' );
		Admin::requireAdmin( 'jab_growth_' . $task );
		$tab = 'import';
		$args = array();
		$message = '保存しました。';
		try {
			switch ( $task ) {
				case 'preview':
					$raw = $input['data'] ?? '';
					$rows = is_string( $raw ) && strlen( $raw ) < 800000 ? json_decode( $raw, true ) : null;
					$batch = Earnings::preview( Earnings::normalize( sanitize_key( $input['network'] ?? '' ), Model::text( $input['account'] ?? '' ), is_array( $rows ) ? $rows : array() ) );
					$token = wp_generate_uuid4();
					if ( ! set_transient( 'jab_import_' . get_current_user_id() . '_' . $token, $batch, 15 * MINUTE_IN_SECONDS ) ) {
						throw new \RuntimeException( '確認用データを保存できませんでした。明細を少なくして再度お試しください。' );
					}
					$args['preview'] = $token;
					$message = '明細を確認してください。まだ保存していません。';
					break;
				case 'commit':
					$key = 'jab_import_' . get_current_user_id() . '_' . sanitize_key( $input['preview'] ?? '' );
					Earnings::commit( (array) get_transient( $key ) );
					delete_transient( $key );
					$tab = 'income';
					$message = '成果の取り込みが完了しました。発生日を含む期間で確認できます。';
					break;
				case 'undo':
					$batch = (array) get_option( 'jab_earnings_undo', array() );
					if ( ! hash_equals( wp_hash( serialize( $batch ) ), Model::text( $input['batch'] ?? '' ) ) ) {
						throw new \InvalidArgumentException( '最後の取り込みが変わりました。画面を更新してください。' );
					}
					Earnings::commit( $batch, true );
					$message = '直前の取り込みを取り消しました。';
					break;
				case 'goal':
					$tab = 'income';
					if ( ! preg_match( '/^\d{1,10}$/D', (string) ( $input['goal'] ?? '' ) ) ) {
						throw new \InvalidArgumentException( '目標は0以上の整数で指定してください。' );
					}
					update_option( 'jab_growth_goal', (int) $input['goal'], false );
					break;
				case 'scan':
				case 'done':
					$tab = 'health';
					$message = Health::action( $task, $input );
					break;
				case 'note':
					$tab = 'changes';
					Impact::saveNote( $input );
					break;
				case 'project':
					$tab = 'pr';
					Impact::saveProject( $input );
					break;
				case 'template':
					$file = Admin::csv( 'affiliate-box-earnings.csv' );
					Admin::csvRow( $file, array( '成果ID', '発生日', '承認日', '報酬額', '状態', '販売先', 'WordPress記事ID', 'WordPress商品ID' ) );
					fclose( $file );
					exit;
				default:
					throw new \InvalidArgumentException( '操作を確認してください。' );
			}
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e instanceof \InvalidArgumentException || $e instanceof \RuntimeException ? $e->getMessage() : '操作を完了できませんでした。入力内容を確認してください。' ), 'Affiliate Box', array( 'response' => 400, 'back_link' => true ) );
		}
		set_transient( 'jab_growth_notice_' . get_current_user_id(), $message, 60 );
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	public static function period(): array {
		$now = current_datetime();
		$start = Earnings::date( Model::text( wp_unslash( $_GET['first'] ?? '' ) ) );
		$end = Earnings::date( Model::text( wp_unslash( $_GET['last'] ?? '' ) ) );
		if ( ! $start || ! $end || $end < $start || $end > $now->format( 'Y-m-d' ) ) {
			return array( $now->modify( 'first day of this month' )->setTime( 0, 0 ), $now );
		}
		$to = min( $now, new \DateTimeImmutable( $end . ' 23:59:59', wp_timezone() ) );
		return array( new \DateTimeImmutable( $start, wp_timezone() ), $to );
	}

	public static function money( $value ): string {
		return '¥' . number_format_i18n( (int) $value );
	}

	public static function table( array $titles, array $rows ): void {
		if ( ! $rows ) {
			echo '<p>該当する記録はありません。</p>';
			return;
		}
		echo '<div class="jab-growth-scroll" tabindex="0"><table class="widefat striped"><thead><tr>';
		foreach ( $titles as $title ) {
			echo '<th>' . esc_html( $title ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $value ) {
				echo '<td>' . esc_html( (string) $value ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function dates( string $tab, \DateTimeImmutable $from, \DateTimeImmutable $to ): void {
		?>
		<form class="jab-grow-row jab-card" method="get">
			<input type="hidden" name="post_type" value="jab_product"><input type="hidden" name="page" value="jab-growth">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<label>開始日<input type="date" name="first" required value="<?php echo esc_attr( $from->format( 'Y-m-d' ) ); ?>"></label>
			<label>終了日<input type="date" name="last" required max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" value="<?php echo esc_attr( $to->format( 'Y-m-d' ) ); ?>"></label>
			<?php if ( 'pr' === $tab ) : ?>
				<label>対象の記事ID<input name="article" type="number" min="1" required value="<?php echo esc_attr( Model::text( $_GET['article'] ?? '' ) ); ?>"></label>
			<?php endif; ?>
			<button class="button">集計する</button>
			<?php if ( 'income' === $tab ) : ?>
				<a href="<?php echo esc_url( self::url( 'income' ) ); ?>">今月</a>
				<a href="<?php echo esc_url( self::url( 'income', array( 'first' => wp_date( 'Y-01-01' ), 'last' => wp_date( 'Y-m-d' ) ) ) ); ?>">今年</a>
			<?php endif; ?>
		</form>
		<?php
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab = sanitize_key( $_GET['tab'] ?? '' );
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'income';
		echo '<div class="wrap jab-workspace jab-growth">';
		AdminUi::heading( 'jab-growth', '収益と改善', '広告の成果を確認し、読者が購入先を見つけやすい記事に整えます。' );
		echo '<nav class="jab-work-nav" aria-label="収益管理">';
		foreach ( self::TABS as $slug => $text ) {
			echo '<a href="' . esc_url( self::url( $slug ) ) . '"' . ( $slug === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $text ) . '</a>';
		}
		echo '</nav>';
		$key = 'jab_growth_notice_' . get_current_user_id();
		if ( get_transient( $key ) ) {
			echo '<p class="jab-growth-ok" role="status">' . esc_html( get_transient( $key ) ) . '</p>';
			delete_transient( $key );
		}
		if ( in_array( $tab, array( 'income', 'import' ), true ) && ! get_option( 'jab_earnings_schema' ) ) {
			echo '<div class="jab-card">成果の保存先を用意できませんでした。データベースの権限を確認してください。</div></div>';
			return;
		}
		match ( $tab ) {
			'import' => self::importForm(), 'health' => Health::panel(), 'changes' => Impact::changes(), 'pr' => Impact::projects(),
			default => self::income(),
		};
		echo '</div>';
	}

	private static function income(): void {
		[ $from, $to ] = self::period();
		$first = $from->format( 'Y-m-d' );
		$last = $to->format( 'Y-m-d' );
		$totals = Earnings::summary( $first, $last )[0] ?? array();
		$approved = (int) ( $totals['confirmed'] ?? 0 );
		$closed = (int) ( $totals['entries'] ?? 0 ) - (int) ( $totals['waiting'] ?? 0 );
		self::dates( 'income', $from, $to );
		AdminUi::stats( array(
			array( 'label' => '承認報酬', 'value' => self::money( $approved ), 'note' => '期間内に発生した成果のうち承認済み' ),
			array( 'label' => '承認待ち', 'value' => self::money( $totals['pending'] ?? 0 ), 'note' => (int) ( $totals['waiting'] ?? 0 ) . '件' ),
			array( 'label' => '承認率', 'value' => Insights::percent( (int) ( $totals['accepted'] ?? 0 ), $closed ), 'note' => '確定した' . $closed . '件が対象' . ( $closed > 0 && $closed < 10 ? '（少数）' : '' ) ),
		) );
		$goal = (int) get_option( 'jab_growth_goal' );
		$month = (int) Earnings::byApproval( wp_date( 'Y-m-01' ), wp_date( 'Y-m-d' ) );
		?>
		<div class="jab-growth-grid">
		<section class="jab-card">
			<h2>今月の目標</h2>
			<p>今月承認された金額　<strong><?php echo esc_html( self::money( $month ) ); ?></strong> <?php echo $goal ? esc_html( ' / ' . self::money( $goal ) . '（' . number_format_i18n( $month * 100 / $goal, 1 ) . '%）' ) : ''; ?></p>
			<?php if ( $goal ) : ?><progress aria-label="今月の目標達成率" max="<?php echo (int) $goal; ?>" value="<?php echo min( $goal, $month ); ?>"></progress><?php endif; ?>
			<p>承認日を登録した明細だけを使います。</p>
			<?php self::form( 'goal', 'jab-grow-row' ); ?>
			<label>月間目標（円）<input type="number" required name="goal" min="0" max="9999999999" value="<?php echo (int) $goal; ?>"></label><button class="button">目標を保存</button></form>
		</section>
		<section class="jab-card">
			<h2>発生と承認の内訳</h2>
			<p>発生総額（否認・取消を含む）　<strong><?php echo esc_html( self::money( $totals['gross'] ?? 0 ) ); ?></strong></p>
			<p>否認 <?php echo (int) ( $totals['declined'] ?? 0 ); ?>件　取消・全額返金 <?php echo (int) ( $totals['cancelled'] ?? 0 ); ?>件</p>
			<p>選択期間に承認された金額　<?php echo esc_html( self::money( Earnings::byApproval( $first, $last ) ) ); ?></p>
			<a class="button button-primary" href="<?php echo esc_url( self::url( 'import' ) ); ?>">成果を取り込む</a>
		</section></div>
		<?php
		self::history();
		if ( empty( $totals['entries'] ) ) {
			echo '<div class="jab-card"><h2>この期間の明細はありません</h2><p>成果CSVを取り込むか、発生日を含む期間を選んでください。</p></div>';
			return;
		}
		$days = $from->diff( $to )->days + 1;
		$traffic = $days <= 365 ? PvBridge::read( $from, $to, false )['pv'] : array();
		$clicks = $days <= (int) Model::settings()['retention'] && $from >= current_datetime()->modify( '-' . (int) Model::settings()['retention'] . ' days' ) ? Impact::clicks( $from, $to ) : array();
		echo '<p>以下は発生日別です。記事と商品は確認済みのIDがある明細だけを割り当てます。記事別のEPC・RPMは割当済み承認額をその記事の全カードクリック数・記事PVで割った参考値です。計測範囲や承認の遅れに注意してください。</p>';
		foreach ( array( 'merchant' => '販売先', 'network' => 'ASP', 'article_id' => '記事', 'product_id' => '商品', 'day' => '日', 'month' => '月', 'year' => '年' ) as $group => $label ) {
			$rows = array();
			$header = array( $label, '発生件数', '発生総額', '承認待ち', '承認報酬', '承認率' );
			$is_article = 'article_id' === $group;
			if ( $is_article ) {
				$header = array_merge( $header, array( 'EPC / クリック', 'RPM / 千PV' ) );
			}
			foreach ( Earnings::summary( $first, $last, $group ) as $line ) {
				$id = $line['item'];
				$name = match ( $group ) {
					'merchant' => Earnings::STORES[ $id ] ?? '未割当', 'network' => Earnings::NETWORKS[ $id ] ?? '未割当',
					'product_id', 'article_id' => $id ? Reports::name( $is_article ? 'article' : 'product', (string) $id ) : '未割当',
					default => $id,
				};
				$cells = array( $name, $line['entries'], self::money( $line['gross'] ), self::money( $line['pending'] ), self::money( $line['confirmed'] ), Insights::percent( $line['accepted'], $line['entries'] - $line['waiting'] ) );
				if ( $is_article ) {
					$cells[] = $id && ! empty( $clicks[ $id ] ) ? '¥' . number_format_i18n( $line['confirmed'] / $clicks[ $id ], 2 ) : '—';
					$cells[] = $id && ! empty( $traffic[ $id ] ) ? '¥' . number_format_i18n( 1000 * $line['confirmed'] / $traffic[ $id ], 2 ) : '—';
				}
				$rows[] = $cells;
			}
			echo '<details class="jab-card"' . ( in_array( $group, array( 'merchant', 'article_id' ), true ) ? ' open' : '' ) . '><summary>' . esc_html( $label . '別の成果' ) . '</summary>';
			self::table( $header, $rows );
			echo '</details>';
		}
	}

	private static function history(): void {
		$last = current_datetime()->modify( 'first day of this month' );
		$start = $last->modify( '-5 months' );
		$stats = Earnings::summary( $start->format( 'Y-m-d' ), wp_date( 'Y-m-d' ), 'month' );
		if ( ! $stats ) {
			return;
		}
		$history = array_column( $stats, 'confirmed', 'item' );
		$max = max( 1, max( $history ) );
		echo '<section class="jab-card"><h2>直近6か月の承認報酬</h2><p>成果が発生した月ごとに、現在の承認額を表示します。未登録の月は「—」です。</p><div class="jab-history">';
		for ( $i = 0; $i < 6; ++$i ) {
			$month = $start->modify( "+$i months" );
			$amount = $history[ $month->format( 'Y-m' ) ] ?? null;
			$url = self::url( 'income', array( 'first' => $month->format( 'Y-m-d' ), 'last' => $i < 5 ? $month->format( 'Y-m-t' ) : wp_date( 'Y-m-d' ) ) );
			echo '<a href="' . esc_url( $url ) . '"><span>' . esc_html( $month->format( 'Y/m' ) ) . '</span><i aria-hidden="true" style="--height:' . (int) round( 100 * (int) $amount / $max ) . '%"></i><strong>' . esc_html( null === $amount ? '—' : self::money( $amount ) ) . '</strong></a>';
		}
		echo '</div></section>';
	}

	private static function importForm(): void {
		$token = sanitize_key( $_GET['preview'] ?? '' );
		$batch = $token ? get_transient( 'jab_import_' . get_current_user_id() . '_' . $token ) : null;
		if ( $batch ) {
			echo '<div class="jab-card"><h2>取り込み前の確認</h2><p>追加 ' . (int) $batch['added'] . '件　更新 ' . (int) $batch['changed'] . '件　変更なし ' . (int) $batch['same'] . '件</p>';
			$rows = array();
			foreach ( $batch['rows'] as $hash => $row ) {
				$old = $batch['before'][ $hash ] ?? null;
				$rows[] = array( $row['occurred'], $row['approved'] ?: '—', Earnings::NETWORKS[ $row['network'] ], Earnings::STORES[ $row['merchant'] ], $old ? Earnings::STATES[ $old['state'] ] . ' ' . self::money( $old['amount'] ) : '新規', Earnings::STATES[ $row['state'] ] . ' ' . self::money( $row['amount'] ), $row['article_id'] ?: '未割当', $row['product_id'] ?: '未割当' );
			}
			self::table( array( '発生日', '承認日', 'ASP', '販売先', '現在', '取り込み後', '記事ID', '商品ID' ), $rows );
			self::form( 'commit', 'jab-grow-row' );
			echo '<input type="hidden" name="preview" value="' . esc_attr( $token ) . '"><button class="button button-primary">この内容で確定</button><a href="' . esc_url( self::url( 'import' ) ) . '">やり直す</a></form></div>';
			return;
		}
		if ( $token ) {
			echo '<p>プレビューは15分間有効です。もう一度取り込んでください。</p>';
		}
		?>
		<div class="jab-card"><h2>1　日本円の成果明細を選択</h2>
		<p>1行に1件の成果IDがあるCSVを使用します。購入金額と報酬額の取り違えに注意してください。氏名やメールアドレスは指定しないでください。</p>
		<?php self::form( 'template' ); ?><button class="button">入力用の空のCSVを保存</button></form>
		<?php self::form( 'preview', 'jab-earn-import' ); ?>
		<div class="jab-grow-row">
		<label>ASP<?php self::select( 'network', Earnings::NETWORKS ); ?></label>
		<label>アカウントの区別（任意）<input name="account" maxlength="32" placeholder="例　ブログ用"></label>
		<label>成果CSV<input type="file" accept=".csv,.tsv,text/csv" required data-jab-file></label>
		</div>
		<p>同じASP・アカウント・成果IDは更新します。再取込時も同じ区別名を使ってください。元ファイルはブラウザ内で読み取り、選んだ列だけを送信します。UTF-8・Shift_JIS、最大1,000行。</p>
		<div data-jab-map hidden><h2>2　列と状態を確認</h2><p>成果ID、発生日、報酬額、状態は必須です。記事・商品はWordPressのIDを確認できるときだけ指定してください。ECサイト側の商品番号は使いません。</p>
		<div class="jab-grow-grid" data-jab-columns></div><div class="jab-grow-row" data-jab-values></div>
		<input type="hidden" name="data"><button class="button button-primary">取り込み内容をプレビュー</button></div>
		<p role="alert" data-jab-error></p></form></div>
		<?php
		$last = get_option( 'jab_earnings_undo' );
		if ( $last ) {
			echo '<details class="jab-card"><summary>直前の取り込みを取り消す</summary><p>新規' . (int) $last['added'] . '件を除き、更新' . (int) $last['changed'] . '件を元に戻します。</p>';
			self::form( 'undo' );
			echo '<input type="hidden" name="batch" value="' . esc_attr( wp_hash( serialize( $last ) ) ) . '"><label><input type="checkbox" required> 内容を確認しました</label> <button class="button">直前の取り込みを取り消す</button></form></details>';
		}
	}
}
