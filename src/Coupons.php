<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Coupons {
	public static function legacy(): void {
		if ( Model::settings()['legacyCoupon'] && ! shortcode_exists( 'jimmy_coupon' ) ) {
			add_shortcode( 'jimmy_coupon', array( Renderer::class, 'couponShortcode' ) );
		}
	}

	public static function render( array $input, string $kind, array $settings, ?int $at = null ): string {
		$at ??= time();
		$campaign = Model::campaign( $input );
		$start = Model::timestamp( $campaign['starts'] );
		$end   = Model::timestamp( $campaign['expires'], true );
		$prices = 'sale' === $kind && $end ? Model::discount( $campaign['regularPrice'] ?? 0, $campaign['salePrice'] ?? 0 ) : array();
		if ( ! $campaign['title'] && ! $campaign['code'] && ! $campaign['discount'] && ! $prices ) {
			return '';
		}
		if ( ( $campaign['starts'] && null === $start ) || ( $campaign['expires'] && null === $end ) || ( $start && $end && $start > $end ) ) {
			return '';
		}
		$theme    = $campaign['theme'] ?: $settings['couponTheme'];
		$end_mode = $prices ? 'hide' : ( $campaign['end'] ?: $settings['couponEnd'] );
		$state    = $at < $start ? 'pending' : ( null !== $end && $at > $end ? 'ended' : 'active' );
		$hidden   = 'pending' === $state || ( 'ended' === $state && 'hide' === $end_mode );
		ob_start();
		?>
		<div class="jab-ticket jab-ticket--<?php echo esc_attr( $theme ); ?><?php echo 'sale' === $kind ? ' jab-ticket--product-sale' : ''; ?>" data-jab-ticket="<?php echo esc_attr( $kind ); ?>" data-state="<?php echo esc_attr( $state ); ?>" data-copy-error="<?php echo esc_attr__( 'コピーできませんでした。コードを長押しまたは選択してコピーしてください。', 'jimmy-affiliate-box' ); ?>" data-copy-success="<?php echo esc_attr__( 'クーポンコードをコピーしました。', 'jimmy-affiliate-box' ); ?>" data-start="<?php echo esc_attr( (string) $start ); ?>" data-end="<?php echo esc_attr( (string) $end ); ?>" data-end-mode="<?php echo esc_attr( $end_mode ); ?>" <?php echo $hidden ? 'hidden' : ''; ?>>
			<div class="jab-ticket-main" <?php echo 'ended' === $state && 'message' === $end_mode ? 'hidden' : ''; ?>>
				<?php if ( 'coupon' === $kind ) : ?>
					<?php self::couponParts( $campaign, $state, $end ); ?>
				<?php else : ?>
					<div class="jab-ticket-offer">
						<span><?php echo esc_html( $campaign['title'] ?: __( 'セール', 'jimmy-affiliate-box' ) ); ?></span>
						<?php if ( $campaign['discount'] ) : ?>
							<strong><?php echo esc_html( $campaign['discount'] ); ?></strong>
						<?php endif; ?>
						<?php if ( $prices ) : ?>
							<span class="jab-manual-sale-prices">
								<strong><?php echo esc_html( $prices['current'] ); ?></strong>
								<?php if ( $prices['percent'] ) : ?>
									<span class="jab-sale-flag"><span class="jab-discount-rate"><?php echo esc_html( $prices['percent'] ); ?></span><?php self::saleDeadline( $end ); ?></span>
								<?php endif; ?>
								<small><?php echo esc_html( $prices['basis'] ); ?> <del><?php echo esc_html( $prices['regular'] ); ?></del></small>
							</span>
						<?php endif; ?>
						<?php if ( $end && empty( $prices['percent'] ) ) : ?>
							<small><?php echo esc_html( sprintf( __( '%s まで', 'jimmy-affiliate-box' ), wp_date( 'Y/m/d H:i', $end ) ) ); ?></small>
						<?php endif; ?>
					</div>
					<div class="jab-ticket-stub">
						<?php if ( $campaign['url'] ) : ?>
							<a class="jab-ticket-link" href="<?php echo esc_url( $campaign['url'] ); ?>" rel="sponsored nofollow noopener" data-jab-store="<?php echo esc_attr( $kind ); ?>" <?php echo 'active' !== $state ? 'hidden' : ''; ?>><?php echo esc_html( $campaign['button'] ?: __( '詳細を見る', 'jimmy-affiliate-box' ) ); ?></a>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
			<p class="jab-ticket-ended" <?php echo 'ended' !== $state || 'hide' === $end_mode ? 'hidden' : ''; ?>><?php esc_html_e( 'このキャンペーンは終了しました。', 'jimmy-affiliate-box' ); ?></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function couponParts( array $campaign, string $state, ?int $end ): void {
		?>
		<div class="jab-ticket-offer">
			<div>
				<span class="jab-coupon-title"><?php echo esc_html( $campaign['title'] ?: __( 'クーポン', 'jimmy-affiliate-box' ) ); ?></span>
				<?php if ( $campaign['discount'] || $end ) : ?>
					<div class="jab-coupon-terms">
						<?php if ( $campaign['discount'] ) : ?>
							<strong><?php echo esc_html( $campaign['discount'] ); ?></strong>
						<?php endif; ?>
						<?php if ( $end ) : ?>
							<small class="jab-coupon-date"><time datetime="<?php echo esc_attr( wp_date( DATE_ATOM, $end ) ); ?>"><?php echo esc_html( wp_date( 'n/j H:i', $end ) ); ?></time> <?php esc_html_e( 'まで', 'jimmy-affiliate-box' ); ?></small>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php if ( $campaign['code'] ) : ?>
				<div class="jab-coupon-code" <?php echo 'active' !== $state ? 'hidden' : ''; ?>>
					<span class="jab-code-label"><?php esc_html_e( 'クーポンコード', 'jimmy-affiliate-box' ); ?></span>
					<code <?php echo 'active' !== $state ? 'hidden' : ''; ?>><?php echo esc_html( $campaign['code'] ); ?></code>
				</div>
			<?php endif; ?>
		</div>
		<?php if ( $campaign['code'] ) : ?>
			<div class="jab-ticket-stub">
				<button type="button" class="jab-copy" data-jab-copy data-copied-label="<?php echo esc_attr__( 'コピー済み。もう一度コピーする', 'jimmy-affiliate-box' ); ?>" <?php echo 'active' !== $state ? 'hidden' : ''; ?>><span class="jab-copy-ready"><?php esc_html_e( 'コードをコピー', 'jimmy-affiliate-box' ); ?></span><span class="jab-copy-done"><?php esc_html_e( 'コピー済み', 'jimmy-affiliate-box' ); ?></span></button>
			</div>
			<span class="jab-copy-error" role="status"></span>
		<?php endif; ?>
		<?php
	}

	public static function saleDeadline( ?int $end, bool $bubble = true, bool $dynamic = false ): void {
		?>
		<small class="jab-sale-end<?php echo $bubble ? ' jab-sale-bubble' : ''; ?>"<?php echo $dynamic ? ' data-jab-catalog-sale-end' : ''; ?><?php echo $end ? '' : ' hidden'; ?>>
			<time<?php if ( $end ) : ?> datetime="<?php echo esc_attr( wp_date( DATE_ATOM, $end ) ); ?>"<?php endif; ?>><?php echo esc_html( $end ? wp_date( 'n/j H:i', $end ) : '' ); ?></time> <?php esc_html_e( 'まで', 'jimmy-affiliate-box' ); ?>
		</small>
		<?php
	}

	public static function discountMarkup( array $discount, bool $active ): void {
		$visible = ! empty( $discount['percent'] ) && ( empty( $discount['timed'] ) || $active );
		?>
		<span class="jab-price-comparison" data-jab-catalog-discount<?php echo $visible ? '' : ' hidden'; ?>>
			<span><span data-jab-discount-basis><?php echo esc_html( $visible ? $discount['basis'] : '' ); ?></span> <del data-jab-discount-regular><?php echo esc_html( $visible ? Model::displayPrice( $discount['regular'] ) : '' ); ?></del></span>
		</span>
		<?php
	}

	public static function promotionData( array $campaign, bool $store ): array {
		$start = Model::timestamp( $campaign['starts'] ?? '' );
		$end   = Model::timestamp( $campaign['expires'] ?? '', true );
		$title = $campaign['title'] ?? '';
		if ( $store && $title && ! str_contains( $title, '開催中' ) ) {
			/* translators: %s: the sale event name. */
			$title = sprintf( __( '%s 開催中', 'jimmy-affiliate-box' ), $title );
		}
		$rate  = ! $store ? Model::discount( $campaign['regularPrice'] ?? 0, $campaign['salePrice'] ?? 0 )['percent'] ?? '' : '';
		if ( $rate ) {
			$title = sprintf( __( '商品セール · %s', 'jimmy-affiliate-box' ), $rate );
		}
		if ( ! $start || ! $end || $start >= $end || ! $title ) {
			return array();
		}
		$detail = $rate ? '' : ( $campaign['discount'] ?? '' );
		return array( 'title' => $title . ( $detail ? ' · ' . $detail : '' ), 'start' => $start, 'end' => $end );
	}

	public static function buttonSale( array $campaign ): array {
		return self::promotionData( $campaign, true );
	}

	public static function promotion( array $campaign, bool $store, ?int $at = null ): string {
		$at ??= time();
		$notice = self::promotionData( $campaign, $store );
		if ( ! $notice ) {
			return '';
		}
		return sprintf(
			'<p class="%1$s" data-jab-promotion data-start="%2$d" data-end="%3$d"%4$s>%5$s</p>',
			$store ? 'jab-store-promotion' : 'jab-item-promotion',
			$notice['start'],
			$notice['end'],
			$at < $notice['start'] || $at > $notice['end'] ? ' hidden' : '',
			esc_html( $notice['title'] )
		);
	}

}
