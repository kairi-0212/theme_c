-- データベース作成（すでに作成済みの場合は適宜調整してください）
CREATE DATABASE IF NOT EXISTS game_shop
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;

USE game_shop;

-- 外部キー制約を一時的に無効化して再作成できるようにする
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS trade_logs;
DROP TABLE IF EXISTS user_items;
DROP TABLE IF EXISTS items;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. ユーザーテーブル
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL COMMENT 'プレイヤー名',
    gold INT NOT NULL DEFAULT 0 COMMENT '所持ゴールド',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK (gold >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='プレイヤー情報';

-- 2. アイテムマスタテーブル（期間限定・在庫・購入上限対応）
CREATE TABLE items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL COMMENT 'アイテム名',
    buy_price INT NOT NULL COMMENT '購入価格',
    sell_price INT NOT NULL COMMENT '売却価格',
    stock INT NULL COMMENT '全体在庫（NULLは無制限）',
    buy_limit INT NULL COMMENT '1人あたりの購入上限（NULLは無制限）',
    start_at DATETIME NULL COMMENT '販売開始日時（NULLは制限なし）',
    end_at DATETIME NULL COMMENT '販売終了日時（NULLは制限なし）',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (buy_price >= 0),
    CHECK (sell_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='ショップ商品マスタ';

-- 3. ユーザー所持アイテムテーブル
CREATE TABLE user_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    item_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 0 COMMENT '所持数',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_user_item (user_id, item_id),
    CONSTRAINT fk_ui_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ui_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
    CHECK (quantity >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='所持インベントリ';

-- 4. 取引履歴テーブル（冪等性キー request_id 対応）
CREATE TABLE trade_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_id VARCHAR(64) NOT NULL COMMENT '冪等性キー（二重リクエスト防止）',
    user_id INT NOT NULL,
    item_id INT NOT NULL,
    trade_type ENUM('buy', 'sell') NOT NULL COMMENT '取引種別（購入/売却）',
    quantity INT NOT NULL COMMENT '取引個数',
    total_price INT NOT NULL COMMENT '合計金額',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_request_id (request_id),
    CONSTRAINT fk_tl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_tl_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='売買履歴ログ';

-- ==========================================
-- 動作確認用テストデータ
-- ==========================================
INSERT INTO users (id, name, gold) VALUES
(1, '勇者タロウ', 5000),
(2, '魔法使いハナコ', 300);

INSERT INTO items (id, name, buy_price, sell_price, stock, buy_limit, start_at, end_at) VALUES
(1, '回復ポーション', 100, 50, NULL, NULL, NULL, NULL),
(2, '伝説の剣（限定・在庫5）', 1500, 750, 5, 1, '2026-01-01 00:00:00', '2027-12-31 23:59:59'),
(3, '昨年の記念盾（販売終了）', 500, 250, 10, 1, '2025-01-01 00:00:00', '2025-12-31 23:59:59');

INSERT INTO user_items (user_id, item_id, quantity) VALUES
(1, 1, 3);