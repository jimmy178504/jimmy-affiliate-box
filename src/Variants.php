<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Variants {
	public const FIELDS = array( 'amazon' => 'asin', 'rakuten' => 'rakutenId', 'yahoo' => 'yahooId' );
	public const LIMIT = 20;

	public static function attributes( array $input ): array {
		$attributes = array();
		foreach ( array_slice( $input, 0, 5, true ) as $name => $text ) {
			$key = match ( sanitize_key( (string) $name ) ) {
				'color_name', 'colour_name', 'color', 'colour' => 'color',
				'size_name', 'size' => 'size',
				'capacity_name', 'capacity', 'memory_storage_capacity' => 'capacity',
				'style_name', 'style' => 'style',
				'spec', 'configuration', 'configuration_name' => 'spec',
				default => '',
			};
			$text = Model::text( $text );
			if ( $key && '' !== $text ) {
				$attributes[ $key ] = mb_substr( $text, 0, 96 );
			}
		}
		ksort( $attributes );
		return $attributes;
	}

	public static function sanitize( mixed $input ): array {
		$output = array();
		$combinations = array();
		$dimensions = null;
		foreach ( array_slice( (array) $input, 0, self::LIMIT ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$asin = Model::text( $entry['asin'] ?? '' );
			$attributes = self::attributes( (array) ( $entry['attributes'] ?? array() ) );
			if ( ! preg_match( '/^[A-Z0-9]{10}$/D', $asin ) || ! $attributes || isset( $output[ $asin ] ) ) {
				continue;
			}
			$dimensions ??= array_keys( $attributes );
			$combination = wp_json_encode( $attributes );
			if ( $dimensions !== array_keys( $attributes ) || isset( $combinations[ $combination ] ) ) {
				continue;
			}
			$combinations[ $combination ] = true;
			$row = array( 'asin' => $asin, 'attributes' => $attributes, 'buttons' => array() );
			$jan = Model::text( $entry['jan'] ?? '' );
			$row['jan'] = Search::validGtin( $jan ) ? $jan : '';
			$buttons = Model::buttons( $entry['buttons'] ?? array(), false );
			foreach ( self::FIELDS as $store => $field ) {
				$item = 'amazon' === $store ? $asin : Model::text( $entry[ $field ] ?? '' );
				$button = $buttons[ $store ] ?? array();
				$url = match ( $store ) {
					'amazon' => 'https://www.amazon.co.jp/dp/' . $asin,
					'rakuten' => Catalog::rakutenDestination( $button['url'] ?? '', $item ),
					'yahoo' => Catalog::yahooProductUrl( $button['url'] ?? '', $item ),
				};
				$row[ $field ] = $url ? $item : '';
				if ( $url ) {
					$row['buttons'][ $store ] = array( 'url' => $url, 'nativeUrl' => $button['nativeUrl'] ?? '' );
				}
			}
			$output[ $asin ] = $row;
		}
		return array_values( $output );
	}

	/** Apply the selected listing and preserve card-wide display and linking preferences. */
	public static function product( array $base, array $variant ): array {
		$product = $base;
		unset( $product['variants'] );
		if ( $variant['asin'] === ( $base['asin'] ?? '' ) && 'amazon' === ( $base['catalogProvider'] ?? '' ) ) {
			return $product;
		}
		$product['catalogProvider'] = 'amazon';
		$product['catalogSources'] = array();
		$product['jan'] = $variant['jan'];
		$product['catalogTitle'] = true;
		$product['libraryPhotoSource'] = 0;
		$keyword = trim( ( ( $base['keywords'] ?? '' ) ?: ( $base['name'] ?? '' ) ) . ' ' . implode( ' ', $variant['attributes'] ) );
		foreach ( self::FIELDS as $store => $field ) {
			$product[ $field ] = $variant[ $field ];
			$button = $variant['buttons'][ $store ] ?? array();
			$direct = '' !== $product[ $field ] && ! empty( $button['url'] );
			$search = match ( $store ) {
				'amazon' => 'https://www.amazon.co.jp/s?k=' . rawurlencode( $keyword ),
				'rakuten' => 'https://search.rakuten.co.jp/search/mall/' . rawurlencode( $keyword ) . '/',
				'yahoo' => 'https://shopping.yahoo.co.jp/search?p=' . rawurlencode( $keyword ),
			};
			$prefs = array_diff_key( $base['buttons'][ $store ] ?? array(), array_flip( array( 'url', 'nativeUrl', 'affiliateUrl', 'snippet', 'permitted', 'origin', 'searchPage', 'normalFallback' ) ) );
			$product['buttons'][ $store ] = $prefs + array(
				'url' => $direct ? $button['url'] : $search, 'nativeUrl' => $button['nativeUrl'] ?? '',
				'searchPage' => ! $direct, 'normalFallback' => true,
			);
			if ( $direct ) {
				$product['catalogSources'][] = $store;
			}
		}
		// Amounts and sales tied to the original option cannot carry over.
		$product['buttonSales'] = array();
		$product['price'] = '';
		$product['manualPrice'] = '';
		$product['manualPriceVisible'] = false;
		return $product;
	}

	public static function label( string $key ): string {
		return match ( $key ) {
			'color' => __( 'カラー', 'jimmy-affiliate-box' ),
			'size' => __( 'サイズ', 'jimmy-affiliate-box' ),
			'capacity' => __( '容量', 'jimmy-affiliate-box' ),
			'style' => __( 'スタイル', 'jimmy-affiliate-box' ),
			default => __( '仕様', 'jimmy-affiliate-box' ),
		};
	}

	public static function swatches( mixed $input, array $rows ): array {
		$swatches = array();
		if ( ! is_array( $input ) ) {
			return $swatches;
		}
		foreach ( $rows as $row ) {
			$name = $row['attributes']['color'] ?? '';
			$hex = $input[ $name ] ?? null;
			if ( '' !== $name && is_string( $hex ) && preg_match( '/^#[a-f0-9]{6}$/iD', $hex ) ) {
				$swatches[ $name ] = strtolower( $hex );
			}
		}
		return $swatches;
	}

	private static function color( string $name ): string {
		$color = strtolower( $name );
		$choices = array(
			'#171B25' => array( 'ブラック', '黒', 'black', 'ミッドナイト', 'midnight' ),
			'#F7F7F5' => array( 'ホワイト', '白', 'white' ),
			'#B1B7C1' => array( 'シルバー', '銀', 'silver' ),
			'#66717D' => array( 'グレー', '灰', 'gray', 'grey', 'スペースグレイ', 'スペースグレー' ),
			'#335D98' => array( 'ブルー', '青', 'blue' ),
			'#213859' => array( 'ネイビー', 'navy' ),
			'#A43B46' => array( 'レッド', '赤', 'red' ),
			'#54704C' => array( 'グリーン', '緑', 'green' ),
			'#DB9EB5' => array( 'ピンク', 'pink' ),
			'#8174AE' => array( 'パープル', '紫', 'purple' ),
			'#DCBE7A' => array( 'ゴールド', '金', 'gold' ),
			'#E7DAC6' => array( 'スターライト', 'starlight', 'ベージュ', 'beige' ),
		);
		foreach ( $choices as $hex => $names ) {
			if ( in_array( $color, $names, true ) ) {
				return $hex;
			}
		}
		return '';
	}

	public static function defaultIndex( array $rows, string $default ): int {
		$index = array_search( $default, array_column( $rows, 'asin' ), true );
		return false === $index ? 0 : $index;
	}

	/** Use the same card renderer for all options. Templates keep inactive offers and images inert. */
	public static function render( array $rows, string $default, string $format, array $swatches, callable $panel ): string {
		$index = self::defaultIndex( $rows, $default );
		$active = $rows[ $index ];
		$options = array( 'color' => array() );
		foreach ( $rows as $row ) {
			foreach ( $row['attributes'] as $key => $value ) {
				$options[ $key ][ $value ] = (string) $value;
			}
		}
		$controls = 'jab-variants-' . wp_generate_uuid4();
		ob_start();
		?>
			<div class="jab-variant-controls" role="group" aria-label="<?php esc_attr_e( '商品の種類を選ぶ', 'jimmy-affiliate-box' ); ?>">
			<?php foreach ( $options as $key => $values ) : ?>
				<?php if ( count( $values ) < 2 ) { continue; } ?>
				<fieldset class="jab-variant-group">
					<legend><?php echo esc_html( self::label( $key ) ); ?></legend>
					<div class="jab-variant-options">
					<?php foreach ( $values as $value ) : ?>
						<?php $swatch = 'color' === $key && 'name' !== $format ? ( $swatches[ $value ] ?? self::color( $value ) ) : ''; ?>
						<label class="jab-variant-option">
							<input type="radio" name="<?php echo esc_attr( $controls . '-' . $key ); ?>" data-jab-dimension="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" aria-label="<?php echo esc_attr( $value ); ?>" <?php checked( $active['attributes'][ $key ], $value ); ?>>
							<span title="<?php echo esc_attr( $value ); ?>">
								<?php if ( $swatch ) : ?><i aria-hidden="true" class="jab-color-dot" style="background:<?php echo esc_attr( $swatch ); ?>"></i><?php endif; ?>
								<?php if ( ! $swatch || 'dot' !== $format ) : ?><span><?php echo esc_html( $value ); ?></span><?php endif; ?>
							</span>
						</label>
					<?php endforeach; ?>
					</div>
				</fieldset>
			<?php endforeach; ?>
			</div>
		<?php
		$controls_html = (string) ob_get_clean();
		ob_start();
		?>
		<div class="jab-variants" data-jab-variants="<?php echo esc_attr( wp_json_encode( array_column( $rows, 'attributes' ) ) ); ?>" data-jab-selected="<?php echo esc_attr( (string) $index ); ?>">
			<div data-jab-variant-panel><?php echo $panel( $active, true, $controls_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing card renderer escapes values. ?></div>
			<?php foreach ( $rows as $position => $row ) : ?>
				<?php if ( $position !== $index ) : ?><template data-jab-variant-template="<?php echo esc_attr( (string) $position ); ?>"><?php echo $panel( $row, false, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing card renderer escapes values. ?></template><?php endif; ?>
			<?php endforeach; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
