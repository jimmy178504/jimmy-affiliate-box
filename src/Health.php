<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Health {
	public static function review( array $product ): array {
		$settings = Model::settings();
		$checks = array();
		$urls = 0;
		$manual = ! empty( $product['manual'] );
		$buttons = Renderer::productButtons( $product, $settings );
		foreach ( $buttons as $store => $button ) {
			if ( ! $button['enabled'] || ( $manual && ! isset( $product['buttons'][ $store ] ) && 'official' !== $store ) ) {
				continue;
			}
			if ( 'official' === $store && ! $button['url'] ) {
				$button['url'] = $product['officialUrl'] ?? '';
			}
			$link = Affiliate::link( $button, $store, $settings );
			$key = Model::labels()[ $store ] ?? $button['label'];
			$state = Affiliate::purchaseCheck( $link, $button, $store, $settings )['state'];
			if ( $link['url'] || $link['html'] ) {
				++$urls;
			}
			if ( in_array( $state, array( 'unverified', 'mismatch' ), true ) ) {
				$checks[ "$store:id" ] = array( 2, $key . 'のもしもIDや広告URLを確認' );
			} elseif ( 'unregistered' === $state ) {
				$checks[ "$store:id" ] = array( 1, $key . 'のもしもIDを照合できません' );
			} elseif ( 'missing' === $state && ( $button['url'] || $button['affiliateUrl'] || $button['snippet'] ) ) {
				$checks[ "$store:missing" ] = array( 2, $key . 'のリンクを出力できません' );
			} elseif ( 'normal' === $state && 'normal' !== $button['mode'] && isset( Catalog::FIELDS[ $store ] ) ) {
				$checks[ "$store:normal" ] = array( 2, $key . 'が通常リンクです。提携と広告の設定を確認' );
			}
			$target = $link['destination'] ?? $button['url'];
			$item = $product[ Catalog::FIELDS[ $store ] ?? '' ] ?? '';
			if ( ! $item || ! $target || ! isset( Catalog::FIELDS[ $store ] ) ) {
				continue;
			}
			if ( Affiliate::searchPage( $button, $store, $target ) ) {
				$checks[ "$store:search" ] = array( 1, $key . 'は商品が登録されていますが検索ページを開きます' );
				continue;
			}
			$path = PvBridge::shop( $target );
			$mismatch = match ( $store ) {
				'amazon' => str_starts_with( $path, 'asin:' ) && 'asin:' . $item !== $path,
				'rakuten' => str_contains( $path, '/' ) && ! Catalog::rakutenDestination( $target, $item ),
				'yahoo' => str_contains( $path, '/' ) && ! Catalog::yahooProductUrl( $target, $item ),
				default => false,
			};
			if ( $mismatch ) {
				$checks[ "$store:product" ] = array( 2, $key . 'のリンク先と商品IDを照合してください' );
			}
		}
		if ( ! $urls ) {
			$checks['none'] = array( 2, '購入ボタンがありません' );
		}
		foreach ( Catalog::productStatus( $product ) + OfferRefresh::status( $product['id'] ) as $store => $state ) {
			$hint = match ( $state['state'] ) {
				'failed' => '商品情報の取得に失敗', 'settings' => '商品検索APIの設定を確認', 'unmatched' => '登録商品の一致を確認できません',
				default => '',
			};
			if ( $hint ) {
				$checks[ "$store:api" ] = array( 1, ( Model::labels()[ $store ] ?? $store ) . ' · ' . $hint );
			}
		}
		$design = array_replace( $settings['design'], $product['design'] ?? array() );
		if ( $design['showImage'] && empty( $product['images'] ) && empty( $product['imageUrls'] ) && empty( $product['libraryPhotoSource'] ) && empty( $product['variants'] ) ) {
			$found = false;
			foreach ( Catalog::FIELDS as $key => $field ) {
				if ( ! empty( $product[ $field ] ) && ! empty( Catalog::snapshot( $key, $product[ $field ] )['image'] ) ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				$checks['image'] = array( 1, '表示する画像を確認できません' );
			}
		}
		if ( ( ! empty( $product['catalogProvider'] ) || ! empty( $product['price'] ) ) && ! Renderer::listingPrice( $product ) ) {
			$checks['price'] = array( 1, '表示価格の取得状況を確認' );
		}
		return $checks;
	}

	public static function scan( bool $restart = false ): void {
		global $wpdb;
		$lock = DatabaseLock::acquire( 'growth-scan' );
		if ( ! $lock ) {
			return;
		}
		try {
			$work = $restart ? array() : get_option( 'jab_growth_work', array() );
			if ( ! $work ) {
				$work = array( 'cursor' => 0, 'count' => 0, 'issues' => array(), 'sales' => array(), 'coupons' => array() );
				Collection::rankings();
			}
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID>%d AND post_status='publish' AND post_password='' AND post_type=%s ORDER BY ID LIMIT 41", $wpdb->posts, $work['cursor'], Products::TYPE ) );
			if ( $wpdb->last_error ) {
				return;
			}
			if ( $ids ) {
				_prime_post_caches( $ids, false, true );
			}
			foreach ( array_slice( $ids, 0, 40 ) as $id ) {
				$work['cursor'] = (int) $id;
				$product = Products::get( $id );
				if ( ! $product ) {
					continue;
				}
				++$work['count'];
				$issues = self::review( $product );
				if ( $issues ) {
					$work['issues'][ $id ] = $issues;
				}
				if ( Collection::offer( $product, '', 0 ) ) {
					$work['sales'][] = (int) $id;
				}
				if ( ! empty( $product['coupon']['code'] ) ) {
					$work['coupons'][] = (int) $id;
				}
			}
			if ( count( $ids ) > 40 ) {
				update_option( 'jab_growth_work', $work, false );
				if ( ! wp_next_scheduled( 'jab_growth_step' ) ) {
					wp_schedule_single_event( time() + 10, 'jab_growth_step' );
				}
				return;
			}
			$work['at'] = time();
			$done = get_option( 'jab_growth_scan', array() )['done'] ?? array();
			$work['done'] = array_intersect_key( $done, $work['issues'] );
			update_option( 'jab_growth_scan', $work, false );
			delete_option( 'jab_growth_work' );
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	public static function action( string $task, array $input ): string {
		if ( 'scan' === $task ) {
			self::scan( ! get_option( 'jab_growth_work' ) );
			return get_option( 'jab_growth_work' ) ? '点検中です。次の40商品は自動で確認します。' : '点検結果を更新しました。';
		}
		$id = absint( $input['id'] ?? 0 );
		$scan = get_option( 'jab_growth_scan', array() );
		if ( isset( $scan['issues'][ $id ] ) ) {
			if ( isset( $input['restore'] ) ) {
				unset( $scan['done'][ $id ] );
			} else {
				$scan['done'][ $id ] = self::stamp( $scan['issues'][ $id ] );
			}
			update_option( 'jab_growth_scan', $scan, false );
		}
		return '確認状態を更新しました。';
	}

	private static function stamp( array $checks ): string {
		return hash( 'sha256', serialize( $checks ) );
	}

	private static function pending( array $scan ): array {
		return array_filter( $scan['issues'] ?? array(), static fn ( $row, $id ) => ( $scan['done'][ $id ] ?? '' ) !== self::stamp( $row ), ARRAY_FILTER_USE_BOTH );
	}

	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ( get_current_screen()->id ?? '' ) !== 'edit-' . Products::TYPE ) {
			return;
		}
		$count = count( self::pending( get_option( 'jab_growth_scan', array() ) ) );
		if ( $count ) {
			echo '<div class="notice notice-warning"><p>登録商品に確認候補が' . (int) $count . '件あります。 <a href="' . esc_url( Growth::url( 'health' ) ) . '">クリックの多い商品から点検する</a></p></div>';
		}
	}

	public static function panel(): void {
		$scan = get_option( 'jab_growth_scan', array() );
		$work = get_option( 'jab_growth_work' );
		$pending = self::pending( $scan );
		$to = current_datetime();
		$clicks = Impact::clicks( $to->modify( '-6 days' )->setTime( 0, 0 ), $to, true );
		AdminUi::stats( array(
			array( 'label' => '点検した商品', 'value' => $scan['count'] ?? '—', 'note' => empty( $scan['at'] ) ? '初回点検前' : wp_date( 'Y/m/d H:i', $scan['at'] ) ),
			array( 'label' => '確認候補', 'value' => count( $pending ) ),
			array( 'label' => '点検時のセール商品', 'value' => count( $scan['sales'] ?? array() ) ),
		) );
		echo '<section class="jab-card"><h2>購入先・画像・価格の点検</h2><p>1日1回、保存した商品と取得済みデータを確認します。広告をクリックせずに点検するため、実際の在庫やリンク先の稼働は判定しません。記事ごとの上書きや各色の違いは個別にご確認ください。</p>';
		Growth::form( 'scan', 'jab-grow-row' );
		echo '<button class="button button-primary">' . ( $work ? '続きを点検（' . (int) $work['count'] . '件確認済み）' : '今すぐ点検・ランキング更新' ) . '</button><a href="' . esc_url( AdminUi::url( 'jab-analytics', array( 'insights' => 1, 'period' => 7 ) ) ) . '">記事の改善候補を見る</a></form></section>';
		foreach ( array( $pending, array_diff_key( $scan['issues'] ?? array(), $pending ) ) as $done => $entries ) {
			if ( ! $entries ) {
				continue;
			}
			uksort( $entries, static fn ( $a, $b ) => ( $clicks[ $b ] ?? 0 ) <=> ( $clicks[ $a ] ?? 0 ) ?: $a <=> $b );
			echo '<details class="jab-card"' . ( $done ? '' : ' open' ) . '><summary>' . ( $done ? '確認済み' : '過去7日間のクリック順' ) . '</summary>';
			foreach ( $entries as $id => $issues ) {
				if ( 'publish' !== get_post_status( $id ) ) {
					continue;
				}
				echo '<div class="jab-growth-item"><div><strong>' . esc_html( Reports::name( 'product', $id ) ) . '</strong>　' . (int) ( $clicks[ $id ] ?? 0 ) . 'クリック';
				foreach ( $issues as [ $level, $reason ] ) {
					echo '<p class="jab-check-' . (int) $level . '">' . esc_html( ( 2 === $level ? '要確認　' : '確認候補　' ) . $reason ) . '</p>';
				}
				echo '</div><div><a class="button" href="' . esc_url( get_edit_post_link( $id, 'raw' ) ) . '">商品を編集</a>';
				Growth::form( 'done' );
				echo '<input type="hidden" name="id" value="' . (int) $id . '"><button class="button-link" ' . ( $done ? 'name="restore"' : '' ) . '>' . ( $done ? '確認を取り消す' : '確認済みにする' ) . '</button></form></div></div>';
			}
			echo '</details>';
		}
	}
}
