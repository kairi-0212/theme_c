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

if ($requestId === '' || strlen($requestId) > 64) {
    sendJson(400, ['status' => 'error', 'error_code' => 'INVALID_REQUEST_ID', 'message' => 'request_id は1〜64文字で指定してください。']);
}
if (!$userId || $userId <= 0 || !$itemId || $itemId <= 0 || !$quantity || $quantity <= 0) {
    sendJson(400, ['status' => 'error', 'error_code' => 'INVALID_PARAMETER', 'message' => 'user_id, item_id, quantity は正の整数で指定してください。']);
}

try {
    $pdo = getDbConnection();
    $pdo->beginTransaction();

    // 1. 冪等性チェック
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

    // 2. ユーザー行ロック
    $stmt = $pdo->prepare('SELECT id, gold FROM users WHERE id = :user_id FOR UPDATE');
    $stmt->execute([':user_id' => $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        $pdo->rollBack();
        sendJson(404, ['status' => 'error', 'error_code' => 'USER_NOT_FOUND', 'message' => 'ユーザーが見つかりません。']);
    }

    // 3. アイテム情報取得
    $stmt = $pdo->prepare('SELECT id, name, sell_price FROM items WHERE id = :item_id');
    $stmt->execute([':item_id' => $itemId]);
    $item = $stmt->fetch();
    if (!$item) {
        $pdo->rollBack();
        sendJson(404, ['status' => 'error', 'error_code' => 'ITEM_NOT_FOUND', 'message' => 'アイテムが見つかりません。']);
    }

    // 4. 所持アイテムを行ロックして所持数チェック（二重売却防止）
    $stmt = $pdo->prepare('SELECT quantity FROM user_items WHERE user_id = :user_id AND item_id = :item_id FOR UPDATE');
    $stmt->execute([':user_id' => $userId, ':item_id' => $itemId]);
    $userItem = $stmt->fetch();

    if (!$userItem || (int)$userItem['quantity'] < $quantity) {
        $pdo->rollBack();
        sendJson(409, ['status' => 'error', 'error_code' => 'INSUFFICIENT_ITEM', 'message' => '売却するアイテムの所持数が不足しています。']);
    }

    // 5. 所持数減算
    $newQty = (int)$userItem['quantity'] - $quantity;
    $stmt = $pdo->prepare('UPDATE user_items SET quantity = :qty WHERE user_id = :user_id AND item_id = :item_id');
    $stmt->execute([':qty' => $newQty, ':user_id' => $userId, ':item_id' => $itemId]);

    // 6. ゴールド加算
    $totalPrice = (int)$item['sell_price'] * $quantity;
    $newGold = (int)$user['gold'] + $totalPrice;
    $stmt = $pdo->prepare('UPDATE users SET gold = :gold WHERE id = :user_id');
    $stmt->execute([':gold' => $newGold, ':user_id' => $userId]);

    // 7. 取引履歴保存
    $stmt = $pdo->prepare('
        INSERT INTO trade_logs (request_id, user_id, item_id, trade_type, quantity, total_price)
        VALUES (:request_id, :user_id, :item_id, "sell", :qty, :total_price)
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
        'sold_quantity' => $quantity,
        'earned_gold' => $totalPrice,
        'remain_item_quantity' => $newQty,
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