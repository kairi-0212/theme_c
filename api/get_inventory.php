<?php
require_once __DIR__ . '/db.php';

// GETメソッドのみ許可
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(405, [
        'status' => 'error',
        'error_code' => 'METHOD_NOT_ALLOWED',
        'message' => 'GETメソッドでアクセスしてください。'
    ]);
}

// user_id のバリデーション（正の整数のみ許可）
$userId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
if (!$userId || $userId <= 0) {
    sendJson(400, [
        'status' => 'error',
        'error_code' => 'INVALID_USER_ID',
        'message' => '有効な user_id（正の整数）を指定してください。'
    ]);
}

try {
    $pdo = getDbConnection();

    // 1. ユーザー情報を取得（プリペアドステートメント）
    $stmt = $pdo->prepare('SELECT id, name, gold FROM users WHERE id = :user_id');
    $stmt->execute([':user_id' => $userId]);
    $user = $stmt->fetch();

    if (!$user) {
        sendJson(404, [
            'status' => 'error',
            'error_code' => 'USER_NOT_FOUND',
            'message' => '指定されたユーザーが見つかりません。'
        ]);
    }

    // 2. 所持アイテム一覧を取得（itemsマスタとJOIN）
    $stmt = $pdo->prepare('
        SELECT
            ui.item_id,
            i.name AS item_name,
            ui.quantity,
            i.buy_price,
            i.sell_price
        FROM user_items ui
        INNER JOIN items i ON ui.item_id = i.id
        WHERE ui.user_id = :user_id AND ui.quantity > 0
        ORDER BY ui.item_id ASC
    ');
    $stmt->execute([':user_id' => $userId]);
    $items = $stmt->fetchAll();

    sendJson(200, [
        'status' => 'ok',
        'user' => $user,
        'inventory' => $items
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