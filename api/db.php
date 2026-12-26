<?php
// 全API共通：JSONレスポンスヘッダー設定
header('Content-Type: application/json; charset=utf-8');

/**
 * PDOによるデータベース接続を取得
 */
function getDbConnection(): PDO {
    $host = '127.0.0.1';
    $dbname = 'game_shop';
    $user = 'root';     // XAMPPのデフォルト
    $pass = '';         // XAMPPのデフォルト（パスワードがある場合は変更）
    $charset = 'utf8mb4';

    $dsn = "mysql:host={$host};dbname={$dbname};charset={$charset}";
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // エラー時に例外を投げる
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // 連想配列で取得
        PDO::ATTR_EMULATE_PREPARES   => false,                  // 静的プレースホルダ（SQLi対策強化）
    ];

    return new PDO($dsn, $user, $pass, $options);
}

/**
 * 共通JSONレスポンスを返して終了する
 */
function sendJson(int $statusCode, array $payload): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * POSTリクエストのJSONボディを安全に取得する
 */
function getJsonInput(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        sendJson(400, [
            'status' => 'error',
            'error_code' => 'INVALID_JSON',
            'message' => 'リクエストボディが正しいJSON形式ではありません。'
        ]);
    }
    return $data;
}