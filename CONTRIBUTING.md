# 開発と検証

## 不具合の報告

[Issues](https://github.com/jimmy178504/jimmy-affiliate-box/issues) で、Affiliate Box・WordPress・PHPのバージョン、テーマ、ブラウザ、再現手順、期待した動作と実際の動作をお知らせください。商品編集画面・記事エディター・公開ページのどこで発生したかも添えてください。

APIキー、パスワード、アフィリエイトID、広告コード、記事の下書き、成果CSV、個人情報を含む画像は投稿しないでください。セキュリティ上の問題は、詳細を公開する前にリポジトリ管理者へ非公開でご連絡ください。

## 開発環境

WordPress 6.7以上、PHP 8.3以上の使い捨ての検証環境を用意し、リポジトリを `wp-content/plugins/jimmy-affiliate-box` に置いて有効化します。PHP・JavaScript・CSSのソースをそのまま読み込む構成です。

- 起動処理は `jimmy-affiliate-box.php`、機能別の処理は `src/` にあります。
- 管理画面と記事に使うスクリプトやスタイルは `assets/`、ブロックの定義は `blocks/` にあります。
- 変更前に [設計](docs/architecture.md) と [保存データ](docs/database.md) を確認し、機能を変更したらテストとガイドも更新してください。

## 検証の例

```sh
find . -name '*.php' -exec php -l {} \;
for file in assets/*.js; do node --check "$file" || exit 1; done
```

**テストは設定や商品、記事、集計データを書き換えます。** 本番サイトや実データを含む環境では実行しないでください。以下は独立したWordPressにインストールした同一バージョンを使う例です。パスはテスト用の `wp-load.php` があるディレクトリに置き換えます。

```sh
php tests/flyer.php /path/to/disposable-wordpress
```

テストごとに必要な外部プラグインが異なります。StoreLabなど連携先のソースは含みません。画面の変更時はPC・スマホの両方で、商品編集プレビューと記事に表示される内容、ボタンのリンク先を照合してください。

## 配布用ZIP

リポジトリのルートでPython 3を使って作成できます。利用者によるビルドは不要です。

```sh
python3 tools/package.py
```

出力先は `dist/jimmy-affiliate-box-<バージョン>.zip` です。実行ファイル、説明書、画像とライセンスを格納します。リリース前にはZIPのインストール、旧版からの更新、再有効化、既存商品の保持をテストしてください。
