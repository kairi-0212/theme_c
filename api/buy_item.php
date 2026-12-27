<?php
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(405, [
        'status' => 'error',
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message' => 'POSTメソッドでアクセスしてください。'
    ]);
}

$input = getJsonInput();
$requestId = isset($input['request_id']) ? trim((string)$input['request_id']) : '';
$userId    = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
$itemId    = filter_var($input['item_id'] ?? null, FILTER_VALIDATE_INT);
$quantity  = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT);

// 入力値バリデーション
if ($requestId === '' || strlen($requestId) > 64) {
    sendJson(400, ['status' => 'error', 'error_code' => 'INVALID_REQUEST_ID', 'message' => 'request_id は1〜64文字で指定してください。']);
}
if (!$userId || $userId <= 0 || !$itemId || $itemId <= 0 || !$quantity || $quantity <= 0) {
    sendJson(400, ['status' => 'error', 'error_code' => 'INVALID_PARAMETER', 'message' => 'user_id, item_id, quantity は正の整数で指定してください。']);
}

try {
    $pdo = getDbConnection();
    $pdo->beginTransaction();

    // 1. 冪等性チェック（すでに同じ request_id で処理済みか確認）
    $stmt = $pdo->prepare('SELECT id, user_id, item_id, quantity, total_price FROM trade_logs WHERE request_id = :request_id');
    $stmt->execute([':request_id' => $requestId]);
    $existingLog = $stmt->fetch();
    if ($existingLog) {
        $pdo->rollBack();
        sendJson(200, [
            'status' => 'ok',
            'duplicated' => true,
            'message' => 'すでに処理済みのリクエストです。',
            'trade_log' => $existingLog
        ]);
    }

    // 2. ユーザー情報を行ロックして取得（連打による残高不整合を防止）
    $stmt = $pdo->prepare('SELECT id, gold FROM users WHERE id = :user_id FOR UPDATE');
    $stmt->execute([':user_id' => $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        $pdo->rollBack();
        sendJson(404, ['status' => 'error', 'error_code' => 'USER_NOT_FOUND', 'message' => 'ユーザーが見つかりません。']);
    }

    // 3. アイテム情報を行ロックして取得（在庫マイナスを防止）
    $stmt = $pdo->prepare('SELECT * FROM items WHERE id = :item_id FOR UPDATE');
    $stmt->execute([':item_id' => $itemId]);
    $item = $stmt->fetch();
    if (!$item) {
        $pdo->rollBack();
        sendJson(404, ['status' => 'error', 'error_code' => 'ITEM_NOT_FOUND', 'message' => 'アイテムが見つかりません。']);
    }

    // 4. 販売期間チェック
    $now = new DateTimeImmutable('now');
    if ($item['start_at'] !== null && $now < new DateTimeImmutable($item['start_at'])) {
        $pdo->rollBack();
        sendJson(409, ['status' => 'error', 'error_code' => 'NOT_ON_SALE_YET', 'message' => 'このアイテムはまだ販売期間前です。']);
    }
    if ($item['end_at'] !== null && $now > new DateTimeImmutable($item['end_at'])) {
        $pdo->rollBack();
        sendJson(409, ['status' => 'error', 'error_code' => 'SALE_ENDED', 'message' => 'このアイテムの販売期間は終了しています。']);
    }

    // 5. 全体在庫チェック
    if ($item['stock'] !== null && $item['stock'] < $quantity) {
        $pdo->rollBack();
        sendJson(409, ['status' => 'error', 'error_code' => 'OUT_OF_STOCK', 'message' => '在庫が不足しています。']);
    }

    // 6. お一人様購入上限チェック
    if ($item['buy_limit'] !== null) {
        $stmt = $pdo->prepare('
            SELECT COALESCE(SUM(quantity), 0) AS bought_qty
            FROM trade_logs
            WHERE user_id = :user_id AND item_id = :item_id AND trade_type = "buy"
        ');
        $stmt->execute([':user_id' => $userId, ':item_id' => $itemId]);
        $boughtQty = (int)$stmt->fetchColumn();

        if ($boughtQty + $quantity > (int)$item['buy_limit']) {
            $pdo->rollBack();
            sendJson(409, ['status' => 'error', 'error_code' => 'BUY_LIMIT_EXCEEDED', 'message' => '購入上限数を超えています。']);
        }
    }

    // 7. 所持ゴールドチェック
    $totalPrice = (int)$item['buy_price'] * $quantity;
    if ((int)$user['gold'] < $totalPrice) {
        $pdo->rollBack();
        sendJson(409, ['status' => 'error', 'error_code' => 'INSUFFICIENT_GOLD', 'message' => '所持ゴールドが不足しています。']);
    }

    // 8. ゴールド減算
    $newGold = (int)$user['gold'] - $totalPrice;
    $stmt = $pdo->prepare('UPDATE users SET gold = :gold WHERE id = :user_id');
    $stmt->execute([':gold' => $newGold, ':user_id' => $userId]);

    // 9. 在庫減算（在庫管理されているアイテムのみ）
    if ($item['stock'] !== null) {
        $stmt = $pdo->prepare('UPDATE items SET stock = stock - :qty WHERE id = :item_id');
        $stmt->execute([':qty' => $quantity, ':item_id' => $itemId]);
    }

    // 10. 所持アイテム加算（INSERT ... ON DUPLICATE KEY UPDATE）
    $stmt = $pdo->prepare('
        INSERT INTO user_items (user_id, item_id, quantity)
        VALUES (:user_id, :item_id, :qty)
        ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)
    ');
    $stmt->execute([':user_id' => $userId, ':item_id' => $itemId, ':qty' => $quantity]);

    // 11. 取引履歴保存
    $stmt = $pdo->prepare('
        INSERT INTO trade_logs (request_id, user_id, item_id, trade_type, quantity, total_price)
        VALUES (:request_id, :user_id, :item_id, "buy", :qty, :total_price)
    ');
    $stmt->execute([
        ':request_id' => $requestId,
        ':user_id' => $userId,
        ':item_id' => $itemId,
        ':qty' => $quantity,
        ':total_price' => $totalPrice
    ]);

    $pdo->commit();

    sendJson(200, [
        'status' => 'ok',
        'duplicated' => false,
        'item_id' => $itemId,
        'item_name' => $item['name'],
        'quantity' => $quantity,
        'total_price' => $totalPrice,
        'remain_gold' => $newGold
    ]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // MySQLのエラーコード 1062（一意制約違反：request_id重複）をキャッチ
    if (isset($e->errorInfo[1]) && $e->errorInfo[1] === 1062) {
        $stmt = $pdo->prepare('SELECT id, user_id, item_id, quantity, total_price FROM trade_logs WHERE request_id = :request_id');
        $stmt->execute([':request_id' => $requestId]);
        $existingLog = $stmt->fetch();
        sendJson(200, [
            'status' => 'ok',
            'duplicated' => true,
            'message' => 'すでに処理済みのリクエストです。',
            'trade_log' => $existingLog
        ]);
    }
    error_log($e->getMessage());
    sendJson(500, [
        'status' => 'error',
        'error_code' => 'INTERNAL_SERVER_ERROR',
        'message' => '処理中にエラーが発生しました。'
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    sendJson(500, [
        'status' => 'error',
        'error_code' => 'INTERNAL_SERVER_ERROR',
        'message' => '処理中にエラーが発生しました。'
    ]);
}