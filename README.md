# shop-chaga.com（チャーガ健康園）

- `site/` … サイトの中身。ここを main に入れると、1時間以内に Xserver の
  `/shop-chaga.com/public_html` へ自動で上書きされます。
- `deploy/deploy.php` … Xserver 側で cron 実行する反映スクリプトの原本。
  サーバーには `/shop-chaga.com/deploy/deploy.php` として置きます（public_html の外）。

反映のきまり：サーバーのファイルは消さない／.php などは受け取らない／
上書き前の控えを `deploy/backup/` に10回分残す。

注意：このリポジトリは公開です。パスワードや顧客情報などは絶対に入れないこと。
