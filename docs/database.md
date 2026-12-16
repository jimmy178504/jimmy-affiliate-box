# データベース設計

0.1.33で `jab_events.campaign`（varchar(12)、既定は空文字）を追加します。impression行だけに standard、sale、coupon、both を保存します。既存行と未判定は空文字のまま維持します。Free 0.5.35の互換判定用に `jab_schema` は3のままです。管理者が管理画面を開いたとき、または有効化時にdbDeltaで列を追加し、存在確認後に `jab_campaign_schema` を1にします。更新前の計測も従来形式で継続します。Monitorの集計値や訪問識別子の複製は保存しません。

AliExpressのApp Key、App Secret、Tracking IDは自動読み込み無効のサイトオプション `jab_aliexpress_credentials` に保存します。選択した商品のID `aliexpressId` は商品データに、通常の商品URLと発行済み広告URLは商品ボタン設定に保存します。画像URL・価格は既存のカタログ用キャッシュを利用します。

| 保存先 | 用途 |
|---|---|
| WordPress posts | `jab_product`。投稿ID、商品名、ステータス、作成・更新日時 |
| WordPress postmeta | `_jab_product` の商品メタ配列、管理検索用 `_jab_search`、移行元ID `_jab_storelab_source` |
| WordPress terms | `jab_category` 商品カテゴリ |
| WordPress options | `jab_settings`、検索認証情報 `jab_search_credentials`、移行ジョブ・スキーマ版 |
| `{prefix}jab_events` | 設置位置・商品・記事・日付・デバイス・流入種別ごとのイベント |
| `{prefix}jab_migration` | 実行ID、対象、状態、ログ、記事の変換前後の本文 |

`jab_events` は重複排除用の `event_id` を主キーに持ちます。発生時刻はUTCで、ダッシュボードはWordPressタイムゾーンの日境界で集計します。主なディメンションは `product_id`、`article_id`、`placement`、`variant`、`device`、`source`、`store_key` です。表示はページビュー識別子と設置位置からイベントIDを決めます。タブの仮名識別子は保存時に鍵付きハッシュへ変換します。関連レビューをサイト内記事へ解決できる場合、レビューイベントに `review_target` を付けます。IPアドレス、ユーザーエージェント、完全な参照元URL、購入先URL、クーポンコードを計測表へ保存しません。IPアドレスの鍵付き短縮ハッシュを短命のレート制限キーに使用します。

A/Bテストは既存の `variant` 列に `jab-ab-standard` または `jab-ab-flyer` を記録します。テスト対象かどうかを署名済みのカード属性で検証します。割り当てはブラウザにデザイン名だけを保存し、表示したデザインと同じ記録をクリックに関連付けます。商品・記事の分析とCSV・Markdownの出力は、同じ集計処理を使います。

商品保存は投稿、商品メタ、商品カテゴリをトランザクションで更新します。保存と状態遷移を確認してから新規商品を公開し、失敗時は書き戻します。既存商品への並行した保存には、商品単位のデータベースロックを使います。

カラー表示は従来の `colorFormat`（`dot`、`name`、`both`）を使用します。商品ごとに指定した色は `variantSwatches` に、選択肢の色名と6桁のHEXの組で保存します。商品メタと記事専用カードに同じ検証を適用します。色を登録していない旧カードでは、基本色に既定の色見本を使います。

`jab_migration` は `(run_id, kind, object_id)` を一意とします。元の本文と変換予定本文を保存した後に記事を更新します。更新時は本文が依然として一致するかをSQLで確認し、ロールバックにも同じ制約を適用します。WordPressの投稿編集ロックがある記事も保留します。履歴には管理者しかアクセスできません。投稿の編集履歴と移行台帳の両方をステージングのバックアップ対象に含めてください。

`jab_migration_job` は進行位置、件数、API設定コピーの選択とストアごとの結果を保持します。移行した検索キーは `jab_search_credentials` に格納します。JSONL出力は移行台帳を参照します。

公開用のAPI価格、画像URL、取得時刻と確認済みのセール期間は、取得から最長24時間の WordPress Transients に保存します。商品には選択したストアと識別子を保持します。WP-Cronは期限切れのキャッシュを定期処理し、同じECサイト・商品識別子の更新をまとめます。

日次のWP-Cronが保持期間外の計測を削除します。初期値90日、設定可能範囲7〜365日です。無効化で保存データは削除されません。アンインストールの削除設定を有効にした場合、Affiliate Boxの商品のほか設定・集計・移行履歴を削除します。記事ソースや元のStoreLabデータ、既存メディアは、WordPress側に残ります。ネットワーク有効化には対応していません。


## 0.1.7 の移行・価格確認

`_jab_pochipp_source` は元の商品IDまたは記事内データの指紋です。`_jab_import_review` は商品取り込みで確認が必要だった内容です。`_jab_offer_status` は、ECサイトごとに確認時刻、商品コード、取得の成否、価格・セール情報の有無を保持します。日次処理のカーソルと件数は `jab_offer_job` に保存します。公式データの公開用一時キャッシュは従来の期限付きデータを使用します。

0.1.17は `_jab_product` に `libraryPhotoSource` を追加します。同じ商品のメディア画像を持つ公開済み商品への任意の参照です。画像IDや販売価格の複製、テーブルやカラムの追加はありません。参照元の公開状態と商品識別子は表示時に再照合します。

## 0.1.18 の記事専用カード

「この記事だけに追加」を選んだカードは WordPress 記事本文のブロック属性 `inlineProduct` に保存します。商品の表示情報、カスタムボタン、クーポン、商品識別子を保持します。API認証情報と、APIから取得した価格や画像URLの一時キャッシュは含みません。共通商品と違い、商品一覧のレコードを作成しません。計測上は `product_id=0` を使い、記事IDとブロック固有IDで掲載箇所を識別します。手動登録の価格と表示設定は `manualPrice` と `manualPriceVisible` に、ボタン下の補足文は各ボタンの `caption` に保持します。

## 0.1.19 の更新予約と商品名

商品一覧用の名前は既存の投稿タイトル、記事用の上書きは既存の商品メタ `displayName` を使います。ECサイト別の告知設定は `storeSaleVisibility` に保存します。公式APIの価格・画像URL・セール情報の保存先は引き続き有効期限付きのキャッシュです。

`jab_catalog_watch_amazon`、`jab_catalog_watch_rakuten`、`jab_catalog_watch_yahoo` の更新予約には、商品識別子、期限、次回時刻、試行回数だけを保持します。認証情報は既存のAPI設定にあり、予約には書き込みません。予約は商品登録、日次確認や閲覧を起点にし、24時間以内に利用された商品を対象にします。

## 0.1.34

- サイト接頭辞付き jab_earnings はInnoDB。entry_hash（HMAC-SHA256、主キー）、network、merchant、occurred、approved（任意）、state、amount（整数円）、article_id、product_id を保存します。日付はサイトの日付、未割当IDは0です。発生日と承認日にインデックスがあります。
- 同じASP・アカウント区別名・成果IDで同じキーを生成します。照合用の秘密値 jab_earnings_key とテーブルは一緒にバックアップしてください。jab_earnings_schema は初期化状態、jab_earnings_undo は最後に変更した取り込みの前後です。確認用データはユーザーと一時トークン単位で最大15分有効です。
- jab_growth_goal、jab_growth_notes、jab_growth_projects は目標、直近100件の記録、PR案件です。jab_growth_scan、jab_growth_work、jab_growth_ranks は点検結果、進行状態、順位です。これらは自動読み込みを無効にしています。
- 追加のテストは既存の jab_events.variant に jab-x-{order|label|coupon|sticky}-{a|b} を記録します。既存の表示履歴を上書きしません。計測データの保持期間はイベントに適用します。収益明細と案件は別に保持し、無効化では削除しません。削除設定を有効にしたアンインストールで削除します。
