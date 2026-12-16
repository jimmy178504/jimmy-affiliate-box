<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class AdminUi {
	public static function labels(): array {
		return array(
			''               => __( '商品一覧', 'jimmy-affiliate-box' ),
			'new'            => __( '商品を追加', 'jimmy-affiliate-box' ),
			'category'       => __( '商品カテゴリ', 'jimmy-affiliate-box' ),
			'jab-search-api' => __( '商品検索API', 'jimmy-affiliate-box' ),
			'jab-settings'   => __( '設定', 'jimmy-affiliate-box' ),
			'jab-analytics'  => __( '分析', 'jimmy-affiliate-box' ),
			'jab-migration'  => __( '移行', 'jimmy-affiliate-box' ),
			'jab-growth'     => __( '収益と改善', 'jimmy-affiliate-box' ),
		);
	}

	public static function url( string $page = '', array $extra = array() ): string {
		$args = array( 'post_type' => Products::TYPE );
		if ( 'new' === $page ) {
			return add_query_arg( array_merge( $args, $extra ), admin_url( 'post-new.php' ) );
		}
		if ( 'category' === $page ) {
			return add_query_arg( array_merge( $args, array( 'taxonomy' => Products::CATEGORY ), $extra ), admin_url( 'edit-tags.php' ) );
		}
		if ( $page ) {
			$args['page'] = $page;
		}
		return add_query_arg( array_merge( $args, $extra ), admin_url( 'edit.php' ) );
	}

	public static function nav( string $active ): void {
		$links = self::labels();
		if ( ! current_user_can( 'manage_options' ) ) {
			$links = array_intersect_key( $links, array_fill_keys( array( '', 'new', 'category' ), true ) );
		}
		if ( ! current_user_can( 'edit_jab_products' ) ) {
			unset( $links['new'] );
		}
		if ( ! current_user_can( get_taxonomy( Products::CATEGORY )->cap->manage_terms ) ) {
			unset( $links['category'] );
		}
		?>
		<nav class="jab-work-nav" aria-label="<?php esc_attr_e( 'Affiliate Box', 'jimmy-affiliate-box' ); ?>">
			<?php foreach ( $links as $page => $label ) : ?>
				<a href="<?php echo esc_url( self::url( $page ) ); ?>"<?php if ( $active === $page ) : ?> aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	public static function heading( string $active, string $title, string $description = '' ): void {
		self::nav( $active );
		?>
		<header class="jab-work-heading">
			<h1><?php echo esc_html( $title ); ?></h1>
			<?php if ( $description ) : ?><p><?php echo esc_html( $description ); ?></p><?php endif; ?>
		</header>
		<?php
	}

	public static function stats( array $items ): void {
		?>
		<dl class="jab-stats">
			<?php foreach ( $items as $item ) : ?>
				<div class="jab-stat">
					<dt><?php echo esc_html( $item['label'] ); ?></dt>
					<dd><strong><?php echo esc_html( (string) $item['value'] ); ?></strong><?php if ( ! empty( $item['note'] ) ) : ?><span><?php echo esc_html( $item['note'] ); ?></span><?php endif; ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<?php
	}
}
