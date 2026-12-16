<?php
namespace Jimmy\AffiliateBox;

defined( 'ABSPATH' ) || exit;

final class Migration {
	public const JOB    = 'jab_migration_job';
	private const BATCH = 15;
	private const SCOPES = array( 'products', 'articles', 'pochipp_products', 'pochipp_articles', 'moshimo_articles' );

	public static function register(): void {
		add_action( 'admin_post_jab_migration', array( self::class, 'handle' ) );
		add_action( 'wp_ajax_jab_migration_step', array( self::class, 'ajax' ) );
		add_action( 'admin_post_jab_migration_export', array( self::class, 'export' ) );
		add_action( 'admin_post_jab_moshimo_import', array( MoshimoImport::class, 'handle' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'jab_migration';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE $table (
id bigint unsigned NOT NULL AUTO_INCREMENT,
run_id char(36) NOT NULL,
kind varchar(16) NOT NULL,
object_id bigint unsigned NOT NULL,
state varchar(16) NOT NULL,
message text NOT NULL,
before_content longtext NOT NULL,
after_content longtext NOT NULL,
updated_utc datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY run_object (run_id,kind,object_id),
KEY run_state (run_id,state)
) " . $wpdb->get_charset_collate() . ';'
		);
	}

	public static function handle(): void {
		Admin::requireAdmin( 'jab_migration' );
		$state = self::request();
		$args  = array(
			'post_type' => Products::TYPE,
			'page'      => 'jab-migration',
			'scope'     => self::viewScope( is_wp_error( $state ) ? sanitize_key( wp_unslash( $_POST['scope'] ?? '' ) ) : ( $state['scope'] ?? 'articles' ) ),
		);
		if ( is_wp_error( $state ) ) {
			set_transient( 'jab_job_notice_' . get_current_user_id(), $state->get_error_message(), 90 );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php' ) ) );
		exit;
	}

	public static function ajax(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'jab_migration', '_wpnonce', false ) ) {
			wp_send_json_error( __( '移行権限またはページの有効期限を確認してください。', 'jimmy-affiliate-box' ), 403 );
		}
		if ( 'list_products' === ( $_POST['task'] ?? '' ) ) {
			$scope = sanitize_key( wp_unslash( $_POST['scope'] ?? '' ) );
			if ( ! in_array( $scope, array( 'products', 'pochipp_products' ), true ) || ! self::sourceAvailable( $scope ) ) {
				wp_send_json_error( __( '移行元を確認してください。', 'jimmy-affiliate-box' ), 400 );
			}
			wp_send_json_success( self::listProducts( $scope, Model::text( wp_unslash( $_POST['query'] ?? '' ) ), absint( $_POST['page_number'] ?? 1 ) ) );
		}
		$job = self::request();
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( $job->get_error_message(), 409 );
		}
		wp_send_json_success(
			array(
				'run'      => $job['token'] ?? $job['id'],
				'done'     => 'done' === $job['phase'],
				'label'    => self::phases()[ $job['phase'] ],
				/* translators: 1: checked products, 2: checked articles. */
				'progress' => sprintf( __( '商品 %1$s件・記事候補 %2$s件を確認しました。', 'jimmy-affiliate-box' ), number_format_i18n( $job['products'] ), number_format_i18n( $job['articles'] ) ),
			)
		);
	}

	private static function listProducts( string $scope, string $term, int $page ): array {
		$pochipp = 'pochipp_products' === $scope;
		$query = new \WP_Query( array(
			'post_type' => $pochipp ? Pochipp::TYPE : StoreLab::TYPE,
			'post_status' => 'publish', 'has_password' => false, 's' => $term, 'search_columns' => array( 'post_title' ),
			'paged' => max( 1, min( 1000, $page ) ), 'posts_per_page' => 12, 'orderby' => 'ID', 'order' => 'DESC',
		) );
		$items = array();
		foreach ( $query->posts as $post ) {
			$id = (int) $post->ID;
			$existing = $pochipp ? Pochipp::find( 'p:' . $id ) : StoreLab::match( $id );
			$status = $existing < 0 ? __( '重複あり', 'jimmy-affiliate-box' )
				: ( $existing > 0 && 'trash' === get_post_status( $existing ) ? __( '商品がゴミ箱にあります', 'jimmy-affiliate-box' ) : '' );
			$items[] = array( 'id' => $id, 'name' => $post->post_title, 'existing' => 0 !== $existing, 'status' => $status );
		}
		return array( 'items' => $items, 'pages' => (int) $query->max_num_pages );
	}

	private static function request(): array|\WP_Error {
		$task     = sanitize_key( wp_unslash( $_POST['task'] ?? '' ) );
		$run      = sanitize_text_field( wp_unslash( $_POST['run'] ?? '' ) );
		$copy_api = '1' === ( $_POST['copy_api'] ?? '' );
		$scope    = sanitize_key( wp_unslash( $_POST['scope'] ?? '' ) );
		if ( in_array( $task, array( 'apply', 'next', 'rollback' ), true ) && ! wp_is_uuid( $run ) ) {
			return new \WP_Error( 'jab_stale', __( 'ページを再読み込みして、現在の処理を確認してください。', 'jimmy-affiliate-box' ) );
		}
		if ( 'dry' === $task && ! in_array( $scope, self::SCOPES, true ) ) {
			return new \WP_Error( 'jab_scope', __( '取り込む対象または差し替えるカードの種類を選んでください。', 'jimmy-affiliate-box' ) );
		}
		$selected = null;
		if ( 'dry' === $task && '1' === ( $_POST['selected_only'] ?? '' ) ) {
			$raw = wp_unslash( $_POST['selected_ids'] ?? '' );
			$selected = is_string( $raw ) && strlen( $raw ) <= 5000 ? wp_parse_id_list( $raw ) : array();
			if ( ! $selected || count( $selected ) > 250 || ! in_array( $scope, array( 'products', 'pochipp_products' ), true ) ) {
				return new \WP_Error( 'jab_selection', __( '取り込む商品を1〜250件選んでください。', 'jimmy-affiliate-box' ) );
			}
		}
		return self::process( $task, $run, $copy_api, $scope, $selected, '1' === ( $_POST['apply_moshimo'] ?? '' ) );
	}

	public static function process( string $task, string $requested_run = '', bool $copy_api = false, string $scope = '', ?array $selected = null, bool $apply_moshimo = false ): array|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'jab_permission', __( '移行権限がありません。', 'jimmy-affiliate-box' ) );
		}
		$lock = DatabaseLock::acquire( 'migration' );
		if ( ! $lock ) {
			return new \WP_Error( 'jab_locked', __( '別のバッチが実行中か、データベースでロックを取得できませんでした。', 'jimmy-affiliate-box' ) );
		}
		try {
			$job = get_option( self::JOB, array() );
			if ( 'next' !== $task && $job && 'done' !== $job['phase'] ) {
				return new \WP_Error( 'jab_active', __( '進行中の処理があります。ページを再読み込みして再開してください。', 'jimmy-affiliate-box' ) );
			}
			if ( $requested_run && in_array( $task, array( 'apply', 'next' ), true ) && $requested_run !== ( $job['token'] ?? $job['id'] ?? '' ) ) {
				return new \WP_Error( 'jab_stale', __( '別の画面で処理が更新されました。ページを再読み込みしてください。', 'jimmy-affiliate-box' ) );
			}
			if ( 'dry' === $task || 'apply' === $task ) {
				if ( 'apply' === $task ) {
					$checked_scope = $job['scope'] ?? 'legacy';
					if ( 'dry' !== ( $job['mode'] ?? '' ) || 'done' !== ( $job['phase'] ?? '' ) || ( $scope && $scope !== $checked_scope ) ) {
						return new \WP_Error( 'jab_prerequisite', __( '同じ種類の移行で先に対象を確認してください。', 'jimmy-affiliate-box' ) );
					}
					$scope = $checked_scope;
					$selected = $job['selected'] ?? null;
				}
				$scope = $scope ?: 'legacy';
				if ( ! self::sourceAvailable( $scope ) ) {
					return new \WP_Error( 'jab_source', __( '移行元の対応バージョンを有効にしてください。', 'jimmy-affiliate-box' ) );
				}
				if ( null !== $selected ) {
					$selected = wp_parse_id_list( $selected );
					sort( $selected, SORT_NUMERIC );
				}
				$dry_run = 'apply' === $task ? $job['id'] : '';
				$job = array(
					'id'       => wp_generate_uuid4(),
					'dry_run'  => $dry_run,
					'selected' => $selected,
					'apply_moshimo' => 'apply' === $task && $apply_moshimo,
					'mode'     => $task,
					'scope'    => $scope,
					'phase'    => in_array( $scope, array( 'articles', 'pochipp_articles', 'moshimo_articles' ), true ) ? 'article' : 'product',
					'cursor'   => 0,
					'products' => 0,
					'articles' => 0,
					'changes'  => 0,
					'errors'   => 0,
					'copy_api' => 'apply' === $task && $copy_api && in_array( $scope, array( 'products', 'pochipp_products', 'legacy' ), true ),
				);
				add_option( 'jab_last_' . $task, $job['id'], '', false ) || update_option( 'jab_last_' . $task, $job['id'], false );
			} elseif ( 'rollback' === $task ) {
				$run = $requested_run ?: get_option( 'jab_last_apply', '' );
				if ( ! wp_is_uuid( $run ) || ( $requested_run && ! in_array( $run, self::rollbackRuns(), true ) ) ) {
					return new \WP_Error( 'jab_prerequisite', __( '戻せる移行履歴がありません。', 'jimmy-affiliate-box' ) );
				}
				$job = array(
					'id'       => $run,
					'token'    => wp_generate_uuid4(),
					'mode'     => 'rollback',
					'scope'    => in_array( $scope, array( 'pochipp_articles', 'moshimo_articles' ), true ) ? $scope : 'articles',
					'phase'    => 'rollback',
					'cursor'   => 0,
					'products' => 0,
					'articles' => 0,
					'changes'  => 0,
					'errors'   => 0,
				);
			} elseif ( 'next' !== $task || empty( $job ) ) {
				return new \WP_Error( 'jab_task', __( '無効な移行操作です。', 'jimmy-affiliate-box' ) );
			}
			update_option( self::JOB, $job, false );
			$job = self::batch( $job );
			if ( ! is_wp_error( $job ) ) {
				update_option( self::JOB, $job, false );
			}
			return $job;
		} finally {
			DatabaseLock::release( $lock );
		}
	}

	private static function sourceAvailable( string $scope ): bool {
		return match ( $scope ) {
			'moshimo_articles' => true,
			'pochipp_products', 'pochipp_articles' => Pochipp::available(),
			default => StoreLab::available(),
		};
	}

	private static function batch( array $job ): array|\WP_Error {
		if ( 'done' === $job['phase'] ) {
			return $job;
		}
		if ( 'rollback' === $job['phase'] ) {
			return self::rollback( $job );
		}
		$scope = $job['scope'] ?? 'legacy';
		if ( ! self::sourceAvailable( $scope ) ) {
			return new \WP_Error( 'jab_source', __( '移行元の対応バージョンが有効ではありません。', 'jimmy-affiliate-box' ) );
		}
		if ( 'api' === $job['phase'] ) {
			$api = StoreLabApi::copy( 'pochipp_products' === $scope );
			if ( is_wp_error( $api ) ) {
				return $api;
			}
			$job['api']   = $api;
			$job['phase'] = 'done';
			return $job;
		}
		$pochipp = str_starts_with( $scope, 'pochipp_' );
		if ( 'product' === $job['phase'] ) {
			$selected = $job['selected'] ?? null;
			$ids = null === $selected
				? ( $pochipp ? Pochipp::candidates( $job['cursor'], self::BATCH ) : StoreLab::candidates( $job['cursor'], self::BATCH ) )
				: array_slice( array_filter( $selected, static fn ( int $id ): bool => $id > $job['cursor'] ), 0, self::BATCH );
			foreach ( $ids as $id ) {
				$job['cursor'] = $id;
				if ( $pochipp ) {
					self::pochippProduct( $job, self::readPochipp( array( 'pid' => $id ) ), $id );
				} else {
					++$job['products'];
					self::runProduct( $job, $id );
				}
			}
			if ( count( $ids ) < self::BATCH ) {
				$job['phase'] = $pochipp && null === $selected ? 'discover' : ( in_array( $scope, array( 'products', 'pochipp_products' ), true ) ? ( empty( $job['copy_api'] ) ? 'done' : 'api' ) : 'article' );
				$job['cursor'] = 0;
			}
			return $job;
		}
		$posts = 'moshimo_articles' === $scope
			? Content::matching( array( MoshimoImport::MARKER ), $job['cursor'], self::BATCH )
			: Content::candidates( $pochipp ? Pochipp::BLOCK : StoreLab::BLOCK, $pochipp ? Pochipp::TAG : StoreLab::TAG, $job['cursor'], self::BATCH );
		$resolved = array();
		foreach ( $posts as $post ) {
			++$job['articles'];
			$job['cursor'] = (int) $post->ID;
			if ( 'moshimo_articles' === $scope ) {
				self::moshimoArticle( $job, $post, $resolved );
			} elseif ( $pochipp ) {
				self::pochippArticle( $job, $post );
			} else {
				self::article( $job, $post, $resolved );
			}
		}
		if ( count( $posts ) < self::BATCH ) {
			$job['phase'] = empty( $job['copy_api'] ) ? 'done' : 'api';
		}
		return $job;
	}

	private static function runProduct( array &$job, int $id ): void {
		try {
			$product_only = 'products' === ( $job['scope'] ?? '' );
			$product = StoreLab::product( $id, $product_only );
			if ( is_wp_error( $product ) ) {
				throw new \RuntimeException( $product->get_error_message() );
			}
			$warnings = $product['warnings'];
			$state    = $warnings ? 'review' : 'ready';
			$message  = implode( ' ', array_merge( array( sprintf( __( '%1$s — 販売ボタン %2$d 件', 'jimmy-affiliate-box' ), $product['data']['name'], count( $product['urls'] ) ) ), $warnings ) );
			if ( 'apply' === $job['mode'] ) {
				$already      = $product_only && StoreLab::match( $id );
				if ( ! empty( $job['apply_moshimo'] ) ) {
					$product['data']['buttons'] = Affiliate::importedButtons( $product['data']['buttons'], Model::settings() );
				} elseif ( $product_only ) {
					foreach ( $product['data']['buttons'] as &$button ) {
						if ( 'normal' === $button['mode'] ) {
							$button['explicitMode'] = true;
						}
					}
					unset( $button );
				}
				$target = StoreLab::import( $id, $product );
				if ( is_wp_error( $target ) ) {
					throw new \RuntimeException( $target->get_error_message() );
				}
				$message = '#' . $target . ' ' . $message;
				if ( $product_only ) {
					$job['changes'] += $already ? 0 : 1;
					$state = $warnings ? 'review' : ( $already ? 'kept' : 'imported' );
				}
			}
			$snapshot = wp_json_encode(
				array(
					'urls'     => $product['urls'],
					'fields'   => $product['data'],
					'warnings' => $warnings,
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			);
			self::log( $job['id'], 'product', $id, $state, $message, (string) $snapshot );
		} catch ( \Throwable $error ) {
			++$job['errors'];
			self::log( $job['id'], 'product', $id, 'blocked', $error instanceof \RuntimeException ? $error->getMessage() : __( '元データの読み出しまたは変換に失敗しました。', 'jimmy-affiliate-box' ) );
		}
	}

	private static function readPochipp( array $attrs ): array|\WP_Error {
		try {
			return Pochipp::card( $attrs );
		} catch ( \Throwable $exception ) {
			return new \WP_Error( 'jab_pochipp_read', __( 'ポチップから商品を読み出せませんでした。', 'jimmy-affiliate-box' ) );
		}
	}

	private static function pochippProduct( array &$job, array|\WP_Error $record, int $source, string $kind = 'product' ): string {
		++$job['products'];
		if ( is_wp_error( $record ) ) {
			++$job['errors'];
			$message = $record->get_error_message();
			if ( 'product' === $kind ) {
				self::log( $job['id'], $kind, $source, 'blocked', $message );
			}
			return $message;
		}
		$target = Pochipp::find( $record['key'] );
		if ( $target < 0 ) {
			--$job['products'];
			return self::pochippProduct( $job, new \WP_Error( 'jab_pochipp_duplicate', __( '移行先の商品が重複しています。商品一覧で確認してください。', 'jimmy-affiliate-box' ) ), $source, $kind );
		}
		$state = $target ? 'kept' : 'ready';
		$message = sprintf( __( '%1$s — 販売ボタン %2$d 件', 'jimmy-affiliate-box' ), $record['data']['name'], count( $record['urls'] ) );
		if ( 'apply' === $job['mode'] && ! $target ) {
			if ( ! empty( $job['apply_moshimo'] ) && ! $record['blocked'] ) {
				$record['data']['buttons'] = Affiliate::importedButtons( $record['data']['buttons'], Model::settings() );
			}
			$target = Products::write( 0, $record['data'], pochipp_source: $record['key'] );
			if ( is_wp_error( $target ) ) {
				--$job['products'];
				return self::pochippProduct( $job, $target, $source, $kind );
			}
			if ( ! $record['blocked'] && ! Affiliate::retainsDestinations( StoreLab::buttonUrls( Renderer::render( $target, array(), 0 ), true ), $record['urls'] ) ) {
				$record['review']['links'] = __( '取り込んだ商品の販売リンクが元のカードと一致しません。商品一覧で確認してください。', 'jimmy-affiliate-box' );
			}
			update_post_meta( $target, '_jab_import_review', wp_slash( $record['review'] ) );
			$terms = str_starts_with( $record['key'], 'p:' ) ? wp_get_object_terms( $source, 'pochipp_cat' ) : array();
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$local = term_exists( $term->slug, Products::CATEGORY ) ?: wp_insert_term( $term->name, Products::CATEGORY, array( 'slug' => $term->slug ) );
					if ( is_array( $local ) ) {
						wp_set_object_terms( $target, (int) $local['term_id'], Products::CATEGORY, true );
					}
				}
			}
			++$job['changes'];
			$state = 'imported';
		}
		if ( $record['review'] ) {
			$state = 'review';
			$message .= ' ' . implode( ' ', $record['review'] );
		}
		$message = $target ? '#' . $target . ' ' . $message : $message;
		if ( 'product' === $kind ) {
			self::log( $job['id'], $kind, $source, $state, $message, (string) wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}
		return $message;
	}

	private static function pochippArticle( array &$job, object $post ): void {
		$id = (int) $post->ID;
		if ( ! current_user_can( 'edit_post', $id ) ) {
			++$job['errors'];
			self::log( $job['id'], 'article', $id, 'blocked', __( '記事の編集権限がありません。', 'jimmy-affiliate-box' ) );
			return;
		}
		$discovery = 'discover' === $job['phase'];
		$index = 0;
		$messages = $seen = array();
		$resolve = static function ( ?array $attrs, ?array $block = null ) use ( &$job, &$index, &$messages, &$seen, $id, $discovery ): ?array {
			if ( null === $attrs || ( $block && ( $block['innerBlocks'] || trim( $block['innerHTML'] ) ) ) ) {
				$messages[] = __( '未対応のブロックの内容またはショートコード属性', 'jimmy-affiliate-box' );
				return null;
			}
			$record = self::readPochipp( $attrs );
			if ( $discovery ) {
				if ( is_wp_error( $record ) || ( str_starts_with( $record['key'], 'i:' ) && ! isset( $seen[ $record['key'] ] ) ) ) {
					$messages[] = self::pochippProduct( $job, $record, $id, 'inline' );
					if ( ! is_wp_error( $record ) ) {
						$seen[ $record['key'] ] = true;
					}
				}
				return null;
			}
			$target = is_wp_error( $record ) ? 0 : Pochipp::verify( $record );
			if ( ! $target ) {
				$messages[] = is_wp_error( $record ) ? $record->get_error_message()
					: ( $record['blocked'] ? implode( ' ', $record['review'] ) : __( '商品を取り込んでから、元カードと移行先の販売リンクを確認してください。', 'jimmy-affiliate-box' ) );
				return null;
			}
			return array( 'productId' => $target, 'instanceId' => 'pochipp-' . $id . '-' . ++$index, 'settingsVersion' => 1 );
		};
		list( $converted, $count ) = Content::convert(
			$post->post_content, Pochipp::BLOCK, Pochipp::TAG, $resolve,
			static function ( array $attrs ) use ( $resolve ): ?string {
				$target = $resolve( Pochipp::shortcodeAttributes( $attrs ) );
				return $target ? '[jimmy_affiliate_box id="' . $target['productId'] . '" instance="' . $target['instanceId'] . '"]' : null;
			}
		);
		if ( $discovery ) {
			if ( $messages ) {
				self::log( $job['id'], 'inline', $id, 'review', implode( ' ', array_unique( $messages ) ) );
			}
			return;
		}
		$has_source = str_contains( $converted, '<!-- wp:' . Pochipp::BLOCK ) || preg_match( '/\[pochipp(?=[\s\]\/_])/', $converted );
		if ( $messages || $has_source ) {
			++$job['errors'];
			self::log( $job['id'], 'article', $id, 'blocked', __( '未変換箇所があります。記事全体を保留。', 'jimmy-affiliate-box' ) . ' ' . implode( ' ', array_unique( $messages ) ) );
			return;
		}
		self::writeArticle( $job, $post, $converted, $count );
	}

	private static function article( array &$job, object $post, array &$map ): void {
		$id                        = (int) $post->ID;
		$blocked                   = array();
		$index                     = 0;
		$apply                     = 'apply' === $job['mode'];
		$resolve                   = static function ( int $source ) use ( &$map, &$blocked, $job, $apply ): int {
			if ( ! $source ) {
				$blocked[] = '#?';
				return 0;
			}
			if ( 'articles' === ( $job['scope'] ?? '' ) ) {
				$map[ $source ] ??= StoreLab::existing( $source );
				if ( is_wp_error( $map[ $source ] ) ) {
					$blocked[] = '#' . $source . ' ' . $map[ $source ]->get_error_message();
					return 0;
				}
				return $map[ $source ];
			}
			if ( ! isset( $map[ $source ] ) ) {
				$entry          = self::row( $job['id'], 'product', $source );
				$map[ $source ] = $entry && in_array( $entry['state'], array( 'ready', 'review' ), true ) ? ( $apply ? max( 0, StoreLab::match( $source ) ) : $source ) : 0;
			}
			if ( ! $map[ $source ] ) {
				$blocked[] = '#' . $source;
			}
			return $map[ $source ];
		};
		$placement                 = static function () use ( &$index, $id ): string {
			return 'storelab-' . $id . '-' . ++$index;
		};
		list( $converted, $count ) = Content::convert(
			$post->post_content,
			StoreLab::BLOCK,
			StoreLab::TAG,
			static function ( array $attrs ) use ( $resolve, $placement ): ?array {
				$target = $resolve( StoreLab::resolve( $attrs ) );
				return $target ? array(
					'productId'       => $target,
					'instanceId'      => $placement(),
					'settingsVersion' => 1,
				) : null;
			},
			static function ( array $attrs ) use ( $resolve, $placement, &$blocked ): ?string {
				if ( array_diff( array_keys( $attrs ), array( 'id' ) ) ) {
					$blocked[] = __( '未対応のショートコード属性', 'jimmy-affiliate-box' );
					return null;
				}
				$target = $resolve( absint( $attrs['id'] ?? 0 ) );
				return $target ? '[jimmy_affiliate_box id="' . $target . '" instance="' . $placement() . '"]' : null;
			}
		);
		// Unknown contexts, escaped forms and static output need owner review.
		$original_has_source = str_contains( $converted, '<!-- wp:' . StoreLab::BLOCK ) || str_contains( $converted, '[' . StoreLab::TAG );
		if ( $blocked || $original_has_source ) {
			++$job['errors'];
			self::log( $job['id'], 'article', $id, 'blocked', __( '未変換箇所があります。記事全体を保留。', 'jimmy-affiliate-box' ) . ' ' . implode( ', ', array_unique( $blocked ) ) );
			return;
		}
		self::writeArticle( $job, $post, $converted, $count );
	}

	private static function moshimoArticle( array &$job, object $post, array &$matched ): void {
		$index = 0;
		list( $converted, $count ) = Content::convertHtml(
			$post->post_content,
			static function ( string $html ) use ( $post, &$index, &$matched ): ?array {
				$hash = MoshimoImport::fingerprint( $html );
				if ( ! $hash ) {
					return null;
				}
				$matched[ $hash ] ??= MoshimoImport::match( $hash );
				return $matched[ $hash ] ? array(
					'productId'       => $matched[ $hash ],
					'instanceId'      => 'moshimo-' . $post->ID . '-' . ++$index,
					'settingsVersion' => 1,
				) : null;
			}
		);
		if ( str_contains( $converted, MoshimoImport::MARKER ) ) {
			++$job['errors'];
			self::log( $job['id'], 'article', (int) $post->ID, 'blocked', __( '元の広告と一致する掲載可能な商品が見つからないか、広告形式が未対応です。先に商品の取り込みと提携設定を確認してください。', 'jimmy-affiliate-box' ) );
			return;
		}
		self::writeArticle( $job, $post, $converted, $count );
	}

	private static function writeArticle( array &$job, object $post, string $converted, int $count ): void {
		if ( ! $count ) {
			return;
		}
		$id = (int) $post->ID;
		$message         = sprintf( __( '掲載箇所 %d 件', 'jimmy-affiliate-box' ), $count );
		$before = hash( 'sha256', $post->post_content );
		$after  = hash( 'sha256', $converted );
		if ( 'apply' !== $job['mode'] ) {
			$job['changes'] += $count;
			self::log( $job['id'], 'article', $id, 'preview', $message, $before, $after );
			return;
		}
		$checked = empty( $job['dry_run'] ) ? null : self::row( $job['dry_run'], 'article', $id );
		if ( 'preview' !== ( $checked['state'] ?? '' ) || $before !== $checked['before_content']
			|| ( 'legacy' !== ( $job['scope'] ?? '' ) && $after !== $checked['after_content'] ) ) {
			++$job['errors'];
			self::log( $job['id'], 'article', $id, 'conflict', __( '確認後に対象または本文が変わりました。もう一度確認してください。', 'jimmy-affiliate-box' ) );
			return;
		}
		if ( ! self::log( $job['id'], 'article', $id, 'backup', $message, $post->post_content, $converted ) ) {
			++$job['errors'];
			return;
		}
		if ( ! Content::replace( $id, $post->post_content, $converted ) ) {
			++$job['errors'];
			self::log( $job['id'], 'article', $id, 'conflict', __( '編集ロックまたは本文変更を検出したため保留しました。', 'jimmy-affiliate-box' ), $post->post_content, $converted );
			return;
		}
		self::log( $job['id'], 'article', $id, 'applied', $message, $post->post_content, $converted );
		$job['changes'] += $count;
	}

	private static function rollbackRuns(): array {
		global $wpdb;
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT run_id FROM %i WHERE kind='article' AND state IN ('applied','backup','rollback_hold') GROUP BY run_id ORDER BY MAX(id) DESC LIMIT 30",
				self::table()
			)
		);
	}

	private static function rollback( array $job ): array {
		global $wpdb;
		$entries = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE run_id=%s AND kind='article' AND state IN ('applied','backup','rollback_hold') AND id>%d ORDER BY id LIMIT %d",
				self::table(),
				$job['id'],
				$job['cursor'],
				self::BATCH
			),
			ARRAY_A
		);
		foreach ( $entries as $entry ) {
			$job['cursor'] = (int) $entry['id'];
			++$job['articles'];
			$id        = (int) $entry['object_id'];
			$current   = get_post( $id );
			$unchanged = $current && $current->post_content === $entry['before_content'];
			$restored  = $unchanged || Content::replace( $id, $entry['after_content'], $entry['before_content'] );
			if ( $restored ) {
				++$job['changes'];
			} else {
				++$job['errors'];
			}
			self::log(
				$job['id'],
				'article',
				$id,
				$restored ? 'restored' : 'rollback_hold',
				$restored ? __( '移行前の本文を確認しました。', 'jimmy-affiliate-box' ) : __( '移行後の編集またはロックを検出したため、本文を更新しませんでした。', 'jimmy-affiliate-box' ),
				$entry['before_content'],
				$entry['after_content']
			);
		}
		if ( count( $entries ) < self::BATCH ) {
			$job['phase'] = 'done';
		}
		return $job;
	}

	private static function row( string $run, string $kind, int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id=%s AND kind=%s AND object_id=%d', self::table(), $run, $kind, $id ), ARRAY_A );
	}

	private static function log( string $run, string $kind, int $id, string $state, string $message, string $before = '', string $after = '' ): bool {
		global $wpdb;
		$row     = array(
			'run_id'         => $run,
			'kind'           => $kind,
			'object_id'      => $id,
			'state'          => $state,
			'message'        => $message,
			'before_content' => $before,
			'after_content'  => $after,
			'updated_utc'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' );
		$current = self::row( $run, $kind, $id );
		if ( $current ) {
			return false !== $wpdb->update( self::table(), $row, array( 'id' => (int) $current['id'] ), $formats, array( '%d' ) );
		}
		return 1 === $wpdb->insert( self::table(), $row, $formats );
	}

	public static function export(): void {
		global $wpdb;
		Admin::requireAdmin( 'jab_migration_export' );
		$run = sanitize_text_field( wp_unslash( $_GET['run'] ?? '' ) );
		if ( ! wp_is_uuid( $run ) ) {
			wp_die( esc_html__( '移行IDが無効です。', 'jimmy-affiliate-box' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/x-ndjson; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="jimmy-affiliate-box-migration.jsonl"' );
		$cursor = 0;
		do {
			$entries = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id=%s AND id>%d ORDER BY id LIMIT 50', self::table(), $run, $cursor ), ARRAY_A );
			foreach ( $entries as $entry ) {
				echo wp_json_encode( $entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
				$cursor = (int) $entry['id'];
			}
		} while ( count( $entries ) === 50 );
		exit;
	}

	private static function phases(): array {
		return array(
			'product'  => __( '商品を確認中', 'jimmy-affiliate-box' ),
			'discover' => __( '記事に直接登録された商品を確認中', 'jimmy-affiliate-box' ),
			'article'  => __( '掲載記事を処理中', 'jimmy-affiliate-box' ),
			'api'      => __( '商品検索APIの設定を引き継ぎ中', 'jimmy-affiliate-box' ),
			'rollback' => __( '記事を復元中', 'jimmy-affiliate-box' ),
			'done'     => __( '処理完了', 'jimmy-affiliate-box' ),
		);
	}

	private static function viewScope( string $scope ): string {
		return 'legacy' === $scope ? 'articles' : ( in_array( $scope, self::SCOPES, true ) ? $scope : 'products' );
	}

	public static function page(): void {
		$job    = get_option( self::JOB, array() );
		$status = get_transient( 'jab_job_notice_' . get_current_user_id() );
		delete_transient( 'jab_job_notice_' . get_current_user_id() );
		$scope = self::viewScope( sanitize_key( wp_unslash( $_GET['scope'] ?? '' ) ) );
		if ( $job && 'done' !== $job['phase'] ) {
			$scope = self::viewScope( $job['scope'] ?? 'legacy' );
		} elseif ( ( $job['scope'] ?? '' ) !== $scope ) {
			$job = array();
		}
		$pochipp        = str_starts_with( $scope, 'pochipp_' );
		$products       = in_array( $scope, array( 'products', 'pochipp_products' ), true );
		$moshimo        = 'moshimo_articles' === $scope;
		$available      = self::sourceAvailable( $scope );
		$phase          = $job['phase'] ?? '';
		$mode           = $job['mode'] ?? '';
		$running        = $phase && 'done' !== $phase;
		$can_resume     = $running && ( $available || 'rollback' === $mode );
		$can_apply      = $available && 'dry' === $mode && 'done' === $phase;
		$only_attention = 'attention' === sanitize_key( wp_unslash( $_GET['log'] ?? '' ) );
		$api            = $can_apply && $products ? StoreLabApi::inspect( $pochipp ) : ( $job['api'] ?? array() );
		$runs           = $running ? array() : self::rollbackRuns();

		if ( $running ) {
			$title = __( '途中から再開できます', 'jimmy-affiliate-box' );
		} elseif ( $can_apply ) {
			$title = __( '移行内容を確認してください', 'jimmy-affiliate-box' );
		} else {
			$title = match ( $mode ) {
				'apply'    => __( '移行結果', 'jimmy-affiliate-box' ),
				'rollback' => __( '記事の復元結果', 'jimmy-affiliate-box' ),
				default    => __( '移行を始める', 'jimmy-affiliate-box' ),
			};
		}
		?>
		<div class="wrap jab-workspace jab-migration-page" data-jab-migration
			data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-return-url="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => $scope ) ) ); ?>"
			data-starting="<?php esc_attr_e( '処理を開始しています。この画面を開いたままお待ちください。', 'jimmy-affiliate-box' ); ?>"
			data-interrupted="<?php esc_attr_e( '処理が中断しました。画面を読み込み直して、続きから再開してください。', 'jimmy-affiliate-box' ); ?>">
			<?php AdminUi::heading( 'jab-migration', AdminUi::labels()['jab-migration'], __( '先に商品を登録し、記事カードの差し替えは必要なときに実行できます。', 'jimmy-affiliate-box' ) ); ?>
			<?php if ( $status ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $status ); ?></p></div>
			<?php endif; ?>
			<nav class="jab-period-nav jab-migration-tabs" aria-label="<?php esc_attr_e( '移行の種類', 'jimmy-affiliate-box' ); ?>">
				<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => $pochipp ? 'pochipp_products' : 'products' ) ) ); ?>"<?php if ( $products ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( '商品を取り込む', 'jimmy-affiliate-box' ); ?></a>
				<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => $pochipp ? 'pochipp_articles' : 'articles' ) ) ); ?>"<?php if ( ! $products ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( '記事カードを差し替える', 'jimmy-affiliate-box' ); ?></a>
			</nav>
			<?php if ( $products && ! $running ) : ?>
				<nav class="jab-period-nav jab-migration-tabs" aria-label="<?php esc_attr_e( '商品の取込元', 'jimmy-affiliate-box' ); ?>">
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'products' ) ) ); ?>"<?php if ( ! $pochipp ) : ?> aria-current="page"<?php endif; ?>>StoreLab</a>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'pochipp_products' ) ) ); ?>"<?php if ( $pochipp ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( 'ポチップ', 'jimmy-affiliate-box' ); ?></a>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'products' ) ) . '#jab-moshimo-import' ); ?>"><?php esc_html_e( 'もしもアフィリエイト', 'jimmy-affiliate-box' ); ?></a>
				</nav>
			<?php endif; ?>
			<?php if ( ! $products ) : ?>
				<nav class="jab-period-nav jab-migration-tabs" aria-label="<?php esc_attr_e( '元のカードの種類', 'jimmy-affiliate-box' ); ?>">
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'articles' ) ) ); ?>"<?php if ( ! $moshimo && ! $pochipp ) : ?> aria-current="page"<?php endif; ?>>StoreLab</a>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'pochipp_articles' ) ) ); ?>"<?php if ( $pochipp ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( 'ポチップ', 'jimmy-affiliate-box' ); ?></a>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => 'moshimo_articles' ) ) ); ?>"<?php if ( $moshimo ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( 'もしもアフィリエイト', 'jimmy-affiliate-box' ); ?></a>
				</nav>
			<?php endif; ?>
			<?php if ( ! $moshimo ) : ?>
				<div class="jab-card jab-migration-source">
					<strong><?php esc_html_e( '移行元', 'jimmy-affiliate-box' ); ?> · <?php echo esc_html( $pochipp ? 'ポチップ ' . Pochipp::VERSION : 'StoreLab ' . StoreLab::VERSION ); ?></strong>
					<span class="jab-badge <?php echo esc_attr( $available ? 'jab-badge-good' : 'jab-badge-warn' ); ?>"><?php echo esc_html( $available ? __( '検出済み', 'jimmy-affiliate-box' ) : __( '対応版を有効にしてください', 'jimmy-affiliate-box' ) ); ?></span>
				</div>
			<?php endif; ?>
			<?php if ( 'rollback' !== $mode ) : ?>
				<ol class="jab-migration-steps" aria-label="<?php esc_attr_e( '移行の手順', 'jimmy-affiliate-box' ); ?>">
					<li<?php if ( ! $mode || ( 'dry' === $mode && $running ) ) : ?> aria-current="step"<?php endif; ?>><strong><?php esc_html_e( '対象を調べる', 'jimmy-affiliate-box' ); ?></strong><span><?php echo esc_html( $products ? __( '商品とAPI設定を確認', 'jimmy-affiliate-box' ) : __( '登録済み商品と記事を照合', 'jimmy-affiliate-box' ) ); ?></span></li>
					<li<?php if ( $can_apply || ( 'apply' === $mode && $running ) ) : ?> aria-current="step"<?php endif; ?>><strong><?php echo esc_html( $products ? __( '商品を取り込む', 'jimmy-affiliate-box' ) : __( 'カードを差し替える', 'jimmy-affiliate-box' ) ); ?></strong><span><?php echo esc_html( $products ? __( '商品一覧に登録', 'jimmy-affiliate-box' ) : __( '本文を保存してカードを変更', 'jimmy-affiliate-box' ) ); ?></span></li>
					<li<?php if ( 'apply' === $mode && 'done' === $phase ) : ?> aria-current="step"<?php endif; ?>><strong><?php esc_html_e( '結果を確認', 'jimmy-affiliate-box' ); ?></strong><span><?php esc_html_e( '移行結果と保留理由を確認', 'jimmy-affiliate-box' ); ?></span></li>
				</ol>
			<?php endif; ?>
			<section class="jab-card" id="jab-storelab-import">
				<div class="jab-card-head">
					<div>
						<h2><?php echo esc_html( $title ); ?></h2>
						<?php if ( $running ) : ?><p class="jab-muted"><?php echo esc_html( self::phases()[ $phase ] ); ?></p><?php endif; ?>
					</div>
					<?php if ( $job && ! $running ) : ?>
						<a class="button" href="<?php echo esc_url( self::exportUrl( $job['id'] ) ); ?>"><?php echo esc_html( 'dry' === $mode ? __( '確認結果を保存', 'jimmy-affiliate-box' ) : __( 'ログ・本文バックアップを保存', 'jimmy-affiliate-box' ) ); ?></a>
					<?php endif; ?>
				</div>
				<?php if ( $job ) : ?>
					<?php
					$stats = array(
						array( 'label' => __( '確認した商品', 'jimmy-affiliate-box' ), 'value' => number_format_i18n( (int) $job['products'] ) ),
						array( 'label' => __( '確認した記事候補', 'jimmy-affiliate-box' ), 'value' => number_format_i18n( (int) $job['articles'] ) ),
						array( 'label' => 'rollback' === $mode ? __( '復元した記事', 'jimmy-affiliate-box' ) : __( '変換対象の掲載箇所', 'jimmy-affiliate-box' ), 'value' => number_format_i18n( (int) $job['changes'] ) ),
						array( 'label' => __( '保留・失敗', 'jimmy-affiliate-box' ), 'value' => number_format_i18n( (int) $job['errors'] ) ),
					);
					if ( $products ) {
						$product_stats = array( $stats[0], $stats[3] );
						if ( 'apply' === $mode ) {
							array_splice( $product_stats, 1, 0, array( array( 'label' => __( '新しく取り込んだ商品', 'jimmy-affiliate-box' ), 'value' => number_format_i18n( (int) $job['changes'] ) ) ) );
						}
						AdminUi::stats( $product_stats );
					} else {
						AdminUi::stats( array_slice( $stats, 1 ) );
					}
					?>
				<?php endif; ?>
				<?php if ( ! $job ) : ?>
					<p><?php echo esc_html( $products ? __( '商品名、画像、販売リンクなどを商品一覧に登録できます。必要に応じて商品検索APIの設定も引き継げます。', 'jimmy-affiliate-box' ) : ( $moshimo ? __( '取り込んだ公式広告と一致する、単独のカスタムHTMLなどを商品カードに差し替えます。先に広告コードを商品として登録してください。', 'jimmy-affiliate-box' ) : __( '取込済みの商品を参照するよう、記事内の商品カードを差し替えます。先に同じ移行元から商品を取り込んでください。', 'jimmy-affiliate-box' ) ) ); ?></p>
				<?php elseif ( ! $products && $can_apply && ! (int) $job['changes'] ) : ?>
					<p class="jab-empty"><?php esc_html_e( '変換できる掲載箇所は0件です。保留の理由は処理ログで確認できます。', 'jimmy-affiliate-box' ); ?></p>
				<?php elseif ( 'apply' === $mode && ! $running ) : ?>
					<p><?php echo esc_html( $products ? __( '商品一覧で登録結果を確認できます。掲載記事も更新する場合は「記事カードを差し替える」を開いてください。', 'jimmy-affiliate-box' ) : __( '差し替えた記事の表示と販売リンクを確認してください。保留された記事はログで理由を確認できます。', 'jimmy-affiliate-box' ) ); ?></p>
				<?php endif; ?>
				<?php if ( $can_resume || ( $available && ! $running ) ) : ?>
					<form class="jab-migration-primary" data-jab-migration-form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php self::formFields(); ?>
						<input type="hidden" name="scope" value="<?php echo esc_attr( $scope ); ?>">
						<?php if ( $can_resume || $can_apply ) : ?>
							<input name="run" type="hidden" value="<?php echo esc_attr( $job['token'] ?? $job['id'] ); ?>">
						<?php endif; ?>
						<?php if ( $can_apply ) : ?>
							<?php if ( $products ) : ?>
								<?php self::apiPanel( $api, true ); ?>
								<label class="jab-control"><span><input type="checkbox" name="apply_moshimo" value="1" checked> <?php esc_html_e( '提携済みのもしも広告を、取り込む商品の通常リンクに適用する', 'jimmy-affiliate-box' ); ?></span></label>
								<?php if ( is_array( $job['selected'] ?? null ) ) : ?>
									<p><?php echo esc_html( sprintf( __( '%d件を選択しました。記事内のカードは別の操作で差し替えます。', 'jimmy-affiliate-box' ), count( $job['selected'] ) ) ); ?></p>
								<?php endif; ?>
							<?php else : ?>
								<p><?php esc_html_e( '実行前に対象記事の本文を保存します。販売リンクの照合ができない記事は保留します。', 'jimmy-affiliate-box' ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( $products && ! $can_resume ) : ?>
							<details class="jab-migration-select" data-jab-select-products>
								<summary><?php esc_html_e( '商品を選んで取り込む', 'jimmy-affiliate-box' ); ?></summary>
								<label class="jab-control"><?php esc_html_e( '商品名で絞り込む', 'jimmy-affiliate-box' ); ?> <input type="search" data-jab-product-search></label>
								<div data-jab-product-options></div>
								<div class="jab-actions">
									<button type="button" class="button" data-jab-page-back><?php esc_html_e( '前へ', 'jimmy-affiliate-box' ); ?></button>
									<button type="button" class="button" data-jab-page-next><?php esc_html_e( '次へ', 'jimmy-affiliate-box' ); ?></button>
									<output data-jab-checked aria-live="polite"></output>
								</div>
								<button class="button button-primary" name="task" value="dry" type="submit" data-jab-preview-selected disabled><?php esc_html_e( '選んだ商品の内容を確認', 'jimmy-affiliate-box' ); ?></button>
							</details>
						<?php endif; ?>
						<div class="jab-actions">
							<?php if ( $can_resume ) : ?>
								<button class="button button-primary" name="task" value="next" type="submit"><?php esc_html_e( '処理を再開', 'jimmy-affiliate-box' ); ?></button>
							<?php elseif ( $can_apply ) : ?>
								<button class="button button-primary" name="task" value="apply" type="submit"><?php echo esc_html( $products ? __( '確認して商品を取り込む', 'jimmy-affiliate-box' ) : __( '確認してカードを差し替える', 'jimmy-affiliate-box' ) ); ?></button>
								<button class="button" name="task" value="dry" type="submit"><?php esc_html_e( '対象を調べ直す', 'jimmy-affiliate-box' ); ?></button>
							<?php else : ?>
								<button class="button <?php echo $job ? '' : 'button-primary'; ?>" name="task" value="dry" type="submit"><?php echo esc_html( $products ? __( '取込対象の商品を確認', 'jimmy-affiliate-box' ) : __( '差し替え対象の記事を確認', 'jimmy-affiliate-box' ) ); ?></button>
							<?php endif; ?>
						</div>
						<noscript><p class="jab-muted"><?php esc_html_e( 'JavaScriptが無効な場合は、完了するまで「処理を再開」を押してください。', 'jimmy-affiliate-box' ); ?></p></noscript>
					</form>
				<?php endif; ?>
				<div class="jab-migration-progress" data-jab-migration-progress hidden>
					<span class="spinner is-active" aria-hidden="true"></span>
					<p role="status" data-jab-migration-status></p>
				</div>
				<div class="jab-migration-error" data-jab-migration-error hidden>
					<p role="alert"></p>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => $scope ) ) ); ?>"><?php esc_html_e( '処理状況を読み込み直す', 'jimmy-affiliate-box' ); ?></a>
				</div>
				<?php if ( ! $can_apply && $api ) : ?>
					<?php self::apiPanel( $api, false ); ?>
				<?php endif; ?>
			</section>
			<?php if ( $job ) : ?>
				<?php self::logPanel( $job['id'], $only_attention, $scope ); ?>
			<?php endif; ?>
			<?php if ( $products && ! $running && ! $pochipp ) : ?>
				<?php MoshimoImport::panel(); ?>
			<?php elseif ( ! $products && ! $running ) : ?>
				<details class="jab-card jab-recovery">
					<summary><?php esc_html_e( '記事を移行前に戻す', 'jimmy-affiliate-box' ); ?></summary>
					<?php if ( $runs ) : ?>
						<p><?php esc_html_e( '選んだ移行の本文を元に戻します。移行後に編集した記事は保留します。登録した商品とAPI設定は保持されます。', 'jimmy-affiliate-box' ); ?></p>
						<form class="jab-control-row" data-jab-migration-form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php self::formFields(); ?>
							<input type="hidden" name="scope" value="<?php echo esc_attr( $scope ); ?>">
							<label class="jab-control"><?php esc_html_e( '戻す移行ID', 'jimmy-affiliate-box' ); ?>
								<select name="run">
									<?php foreach ( $runs as $run ) : ?><option value="<?php echo esc_attr( $run ); ?>"><?php echo esc_html( $run ); ?></option><?php endforeach; ?>
								</select>
							</label>
							<button class="button" name="task" value="rollback" type="submit"><?php esc_html_e( '記事の復元を開始', 'jimmy-affiliate-box' ); ?></button>
						</form>
					<?php else : ?>
						<p><?php esc_html_e( '戻せる移行履歴はまだありません。', 'jimmy-affiliate-box' ); ?></p>
					<?php endif; ?>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function formFields(): void {
		?>
		<input name="action" type="hidden" value="jab_migration">
		<input name="_wpnonce" type="hidden" value="<?php echo esc_attr( wp_create_nonce( 'jab_migration' ) ); ?>">
		<?php
	}

	private static function apiPanel( array $stores, bool $preview ): void {
		$labels = Model::labels();
		$states = array(
			'ready'      => array( __( '引き継ぎ可能', 'jimmy-affiliate-box' ), 'good' ),
			'copied'     => array( __( '引き継ぎ済み・検索オフ', 'jimmy-affiliate-box' ), 'good' ),
			'kept'       => array( __( '入力済みの設定を維持', 'jimmy-affiliate-box' ), '' ),
			'missing'    => array( __( '移行元にキーなし', 'jimmy-affiliate-box' ), '' ),
			'incomplete' => array( __( '移行元のキーを要確認', 'jimmy-affiliate-box' ), 'warn' ),
			'failed'     => array( __( '保存できませんでした', 'jimmy-affiliate-box' ), 'warn' ),
		);
		?>
		<section class="jab-migration-api" aria-labelledby="jab-migration-api-heading">
			<h3 id="jab-migration-api-heading"><?php esc_html_e( '商品検索APIの設定', 'jimmy-affiliate-box' ); ?></h3>
			<ul class="jab-migration-stores">
				<?php foreach ( $stores as $provider => $status ) : ?>
					<?php list( $label, $tone ) = $states[ $status ]; ?>
					<li>
						<strong><?php echo esc_html( $labels[ $provider ] ); ?></strong>
						<span class="jab-badge jab-badge-<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span>
						<?php if ( ! $preview ) : ?>
							<a href="<?php echo esc_url( ApiSettings::url( $provider ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: store name. */ __( '%sのAPI設定を開く', 'jimmy-affiliate-box' ), $labels[ $provider ] ) ); ?>"><?php esc_html_e( '設定を開く', 'jimmy-affiliate-box' ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $preview && in_array( 'ready', $stores, true ) ) : ?>
				<label class="jab-migration-api-choice"><input name="copy_api" type="checkbox" value="1" checked> <?php esc_html_e( '引き継ぎ可能なAPI設定も移行する', 'jimmy-affiliate-box' ); ?></label>
				<p class="jab-muted"><?php esc_html_e( '引き継いだキーは、各ストアのAPI設定で利用条件を確認して商品検索をオンにすると使えます。Amazonは日本向けCreators API 3.3のキーが必要です。', 'jimmy-affiliate-box' ); ?></p>
			<?php elseif ( ! $preview && in_array( 'copied', $stores, true ) ) : ?>
				<p><?php esc_html_e( '使うストアの「設定を開く」から商品検索を有効にして保存し、接続テストを行ってください。', 'jimmy-affiliate-box' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function exportUrl( string $run ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => 'jab_migration_export', 'run' => $run ), admin_url( 'admin-post.php' ) ), 'jab_migration_export' );
	}

	private static function logPanel( string $run, bool $only_attention, string $scope ): void {
		global $wpdb;
		$where  = $only_attention ? " AND state IN ('review','blocked','conflict','rollback_hold')" : '';
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT kind,object_id,state,message FROM %i WHERE run_id=%s $where ORDER BY id DESC LIMIT 80", self::table(), $run ), ARRAY_A );
		$states = array(
			'ready'         => array( __( '確認済み', 'jimmy-affiliate-box' ), 'good' ),
			'imported'      => array( __( '商品登録済み', 'jimmy-affiliate-box' ), 'good' ),
			'kept'          => array( __( '登録済みの商品を再利用', 'jimmy-affiliate-box' ), 'good' ),
			'preview'       => array( __( '移行候補', 'jimmy-affiliate-box' ), '' ),
			'review'        => array( __( '要確認', 'jimmy-affiliate-box' ), 'warn' ),
			'blocked'       => array( __( '保留', 'jimmy-affiliate-box' ), 'warn' ),
			'backup'        => array( __( 'バックアップ済み', 'jimmy-affiliate-box' ), '' ),
			'conflict'      => array( __( '競合・編集あり', 'jimmy-affiliate-box' ), 'warn' ),
			'applied'       => array( __( '移行済み', 'jimmy-affiliate-box' ), 'good' ),
			'restored'      => array( __( '復元済み', 'jimmy-affiliate-box' ), 'good' ),
			'rollback_hold' => array( __( '復元を保留', 'jimmy-affiliate-box' ), 'warn' ),
		);
		?>
		<section class="jab-card" id="jab-migration-log">
			<div class="jab-card-head">
				<h2><?php esc_html_e( '処理ログ', 'jimmy-affiliate-box' ); ?></h2>
				<nav class="jab-period-nav" aria-label="<?php esc_attr_e( 'ログの表示', 'jimmy-affiliate-box' ); ?>">
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => $scope ) ) . '#jab-migration-log' ); ?>"<?php if ( ! $only_attention ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( 'すべて', 'jimmy-affiliate-box' ); ?></a>
					<a class="button" href="<?php echo esc_url( AdminUi::url( 'jab-migration', array( 'scope' => $scope, 'log' => 'attention' ) ) . '#jab-migration-log' ); ?>"<?php if ( $only_attention ) : ?> aria-current="page"<?php endif; ?>><?php esc_html_e( '要確認・保留', 'jimmy-affiliate-box' ); ?></a>
				</nav>
			</div>
			<?php if ( ! $rows ) : ?>
				<p class="jab-empty"><?php esc_html_e( 'この条件に該当するログはありません。', 'jimmy-affiliate-box' ); ?></p>
			<?php else : ?>
				<div class="jab-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( '処理ログ一覧', 'jimmy-affiliate-box' ); ?>">
					<table class="widefat striped jab-data-table jab-migration-table">
						<thead><tr><th scope="col"><?php esc_html_e( '対象', 'jimmy-affiliate-box' ); ?></th><th scope="col"><?php esc_html_e( '状態', 'jimmy-affiliate-box' ); ?></th><th scope="col"><?php esc_html_e( '内容', 'jimmy-affiliate-box' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $rows as $row ) : ?>
								<?php
								list( $label, $tone ) = $states[ $row['state'] ] ?? array( $row['state'], '' );
								$object = ( 'product' === $row['kind'] ? __( '商品', 'jimmy-affiliate-box' ) : __( '記事', 'jimmy-affiliate-box' ) ) . ' #' . $row['object_id'];
								$edit_url = get_edit_post_link( (int) $row['object_id'], 'raw' );
								?>
								<tr>
									<th scope="row"><?php if ( $edit_url ) : ?><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $object ); ?></a><?php else : ?><?php echo esc_html( $object ); ?><?php endif; ?></th>
									<td><span class="jab-badge jab-badge-<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $label ); ?></span></td>
									<td><?php echo esc_html( $row['message'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="jab-muted"><?php esc_html_e( '表示は新しい順に最大80件です。全件はログのダウンロードで確認できます。', 'jimmy-affiliate-box' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}
}
