# RPGゲーム用 期間限定・在庫管理つきショップ売買 Web API

## 1. 概要・制作目的（一番アピールしたいポイント）
RPGゲーム内の「所持インベントリ確認」「アイテム購入」「アイテム売却」を管理するサーバーサイド Web API です。
単なるデータの取得・更新にとどまらず、実務のゲーム開発で起こりやすい **「連打や通信エラーによる二重課金・アイテム増殖バグ」を防ぐための堅牢な設計**（トランザクション制御、行ロック、冪等性キー）をゼロから企画・実装した点を一番のアピールポイントとしています。

## 2. 使用技術・開発環境
- 言語：PHP 8.x
- データベース：MySQL / MariaDB（文字コード：utf8mb4 / InnoDB）
- ローカル環境：XAMPP / VSCode / PowerShell

## 3. データベース設計（ER図・テーブル構成）
<img width="1186" height="706" alt="スクリーンショット 2026-12-26 214250" src="https://github.com/user-attachments/assets/0ffad17d-c611-445f-b4a3-1db9aeabd170" />


- **users**：ユーザー情報管理（`id` 主キー、所持ゴールドがマイナスにならないよう `CHECK (gold >= 0)` を設定）
- **items**：商品マスタ管理（`id` 主キー、全体在庫 `stock`、購入上限 `buy_limit`、販売期間 `start_at` / `end_at` を保持）
- **user_items**：所持アイテム管理（`user_id`, `item_id` 外部キー / 同一ユーザーの同一アイテム行が重複しないよう複合 `UNIQUE` 制約を設定）
- **trade_logs**：売買の取引履歴ログ（`user_id`, `item_id` 外部キー / 二重リクエスト防止の冪等性キー `request_id` に `UNIQUE` 制約を設定）

## 4. API仕様一覧

### ① 所持情報・インベントリ取得 API（GET `/api/get_inventory.php?user_id=1`）
- **処理内容**：指定したユーザーの所持ゴールドと所持アイテム一覧を取得する
- **リクエスト例**：`GET /api/get_inventory.php?user_id=1`
- **レスポンス例**：`{"status": "ok", "user": {"id": 1, "name": "勇者タロウ", "gold": 5000}, "inventory": [{"item_id": 1, "item_name": "回復ポーション", "quantity": 3, "buy_price": 100, "sell_price": 50}]}`

### ② アイテム購入 API（POST `/api/buy_item.php`）
- **処理内容**：販売期間・全体在庫・購入上限・所持ゴールドを検証し、ゴールド減算・在庫減算・アイテム付与・履歴保存を一連のトランザクションで実行する
- **リクエスト例**：`{"request_id": "buy-001", "user_id": 1, "item_id": 2, "quantity": 1}`
- **レスポンス例（初回）**：`{"status": "ok", "duplicated": false, "item_id": 2, "item_name": "伝説の剣（限定・在庫5）", "quantity": 1, "total_price": 1500, "remain_gold": 3500}`
- **レスポンス例（同じ `request_id` で再送信時）**：`{"status": "ok", "duplicated": true, "message": "すでに処理済みのリクエストです。", "trade_log": {"id": 1, "user_id": 1, "item_id": 2, "quantity": 1, "total_price": 1500}}`

### ③ アイテム売却 API（POST `/api/sell_item.php`）
- **処理内容**：所持アイテムの個数を検証し、所持数減算・ゴールド加算・履歴保存を一連のトランザクションで実行する
- **リクエスト例**：`{"request_id": "sell-001", "user_id": 1, "item_id": 1, "quantity": 1}`
- **レスポンス例**：`{"status": "ok", "duplicated": false, "item_id": 1, "item_name": "回復ポーション", "sold_quantity": 1, "earned_gold": 50, "remain_item_quantity": 2, "remain_gold": 3550}`

## 5. セキュリティ・データ整合性の工夫
- **SQLインジェクション対策**：すべてのSQLでPDOのプリペアドステートメント（`prepare` / `execute`）を使用し、`PDO::ATTR_EMULATE_PREPARES => false` で静的プレースホルダを有効化。
- **トランザクション制御**：残高・在庫・所持品・履歴の複数テーブル更新を `beginTransaction()` / `commit()` / `rollBack()` で保護し、途中のエラーやバリデーション違反時のデータ不整合を防止。
- **排他制御（行ロック）**：更新対象の行を `SELECT ... FOR UPDATE` でロックし、ボタン連打や同時アクセスによる残高・在庫マイナスやアイテム増殖バグを防止。
- **冪等性キーの導入**：`trade_logs.request_id` に `UNIQUE` 制約を設定し、通信エラー等で同じリクエストが2回届いても2回目は処理せず、1回目の処理結果を返す安全な仕様を実現。
- **バリデーションとエラー隠蔽**：HTTPステータスコード（成功：`200`、入力異常：`400`、未存在：`404`、在庫/残高不足：`409`、サーバーエラー：`500`）を厳密に使い分け、内部エラー詳細はクライアントに返さないよう例外処理を実装。

## 6. 動作確認スクリーンショット
<img width="377" height="330" alt="スクリーンショット 2026-12-26 212333" src="https://github.com/user-attachments/assets/843ba2f3-c838-45e5-aee8-f87a7e7a9ae6" />
<img width="1102" height="247" alt="スクリーンショット 2026-12-26 212845" src="https://github.com/user-attachments/assets/d7d3adba-ae15-443e-ad55-368ec2e7ffbe" />
<img width="1110" height="311" alt="スクリーンショット 2026-12-26 213131" src="https://github.com/user-attachments/assets/aedc3e08-e749-4dd8-b241-5aff9a3c0c8e" />
<img width="1117" height="266" alt="スクリーンショット 2026-12-26 213305" src="https://github.com/user-attachments/assets/b26e4f84-b371-44f8-973d-88271512e996" />


1. **所持インベントリ取得（`get_inventory.php`）**
2. **アイテム購入 初回（`buy_item.php` / `duplicated: false`）**
3. **アイテム購入 2回目・二重購入防止（`buy_item.php` / `duplicated: true`）**
4. **アイテム売却（`sell_item.php`）**


## 7. セットアップ手順

ローカル環境（XAMPP）で動作させる手順は以下の通りです。

1. 本リポジトリを `C:\xampp\htdocs\theme_c` に配置します。
2. XAMPPコントロールパネルで **Apache** と **MySQL** を起動します。
3. phpMyAdmin（またはMySQLクライアント）を開き、`sql/schema.sql` をインポートしてデータベース `game_shop` とテストデータを作成します。
4. `api/db.php` を開き、環境に合わせてデータベースの接続情報（ホスト名・ユーザー名・パスワード・DB名）を確認・変更します。
   ```php
   $host = 'localhost';$dbname = 'game_shop';
   $user = 'root';$pass = '';
   ```


## 8. 改善履歴（レビュー反映）

### 2026-12-27
* **1062エラー対策**：同時リクエスト時の `request_id` 重複（一意制約違反 `1062`）を `catch (PDOException $e)` で捕捉し、既存ログを返すよう改善（`buy_item.php` / `sell_item.php`）。
* **エラーログ記録**：クライアントに詳細を隠したまま原因調査ができるよう、全APIの `catch` ブロックに `error_log($e->getMessage());` を追加。
* **削除ポリシー見直し**：`trade_logs` の外部キーを `ON DELETE CASCADE` から `ON DELETE RESTRICT` に変更し、取引履歴の誤削除を防止（`sql/schema.sql`）。


## 9. 今後の課題・展望

* **認証・認可の実装**：現在はリクエストパラメータで `user_id` を受け取っていますが、JWT やセッション管理を導入し、サーバー側でログインユーザーを厳密に特定・検証する仕組みへ移行する。
* **レートリミット（アクセス制限）**：同一IP・同一ユーザーからの短時間の過剰リクエストを制限し、負荷対策・不正対策を強化する。
* **自動テストの導入**：PHPUnit 等を用いた単体テスト・結合テストを整備し、改修時のデグレードを防止する。
