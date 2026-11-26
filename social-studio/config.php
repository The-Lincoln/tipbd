<?php
// Social Studio configuration and SQLite bootstrap. Set secrets in the PHP process environment.
declare(strict_types=1);

const STUDIO_DIR = __DIR__;
function studio_env(string $key, string $fallback = ''): string { $value = getenv($key); return $value === false ? $fallback : $value; }
function studio_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('tipbd_studio');
    session_set_cookie_params(['httponly'=>true, 'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite'=>'Lax', 'path'=>'/']);
    session_start();
}
function studio_db(): PDO {
    static $db = null;
    if ($db instanceof PDO) return $db;
    $path = studio_env('STUDIO_DB_PATH', __DIR__ . '/data/studio.sqlite');
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0750, true);
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec("CREATE TABLE IF NOT EXISTS posts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, content TEXT NOT NULL,
        platform TEXT NOT NULL DEFAULT 'LinkedIn', status TEXT NOT NULL DEFAULT 'draft',
        scheduled_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, reminder_sent_at TEXT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS integrations (
        provider TEXT PRIMARY KEY, access_token TEXT NOT NULL, refresh_token TEXT NULL,
        expires_at INTEGER NULL, metadata TEXT NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    return $db;
}
function studio_json(array $data, int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store'); echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit;
}
function studio_require_post(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') studio_json(['error'=>'POST required'], 405);
    studio_session();
    $given = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!$given || !hash_equals($_SESSION['studio_csrf'] ?? '', $given)) studio_json(['error'=>'Invalid session token. Refresh and try again.'], 403);
}
function studio_encrypt(string $plain): string {
    $key = hash('sha256', studio_env('STUDIO_APP_KEY'), true);
    if (studio_env('STUDIO_APP_KEY') === '') throw new RuntimeException('Configure STUDIO_APP_KEY before connecting accounts.');
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
}
function studio_decrypt(string $encoded): string {
    $raw = base64_decode($encoded, true); if ($raw === false) throw new RuntimeException('Invalid encrypted integration token.');
    $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = sodium_crypto_secretbox_open($cipher, $nonce, hash('sha256', studio_env('STUDIO_APP_KEY'), true));
    if ($plain === false) throw new RuntimeException('Cannot decrypt integration token. Check STUDIO_APP_KEY.');
    return $plain;
}
function studio_store_integration(string $provider, string $access, ?string $refresh, ?int $expires, array $metadata = []): void {
    $stmt = studio_db()->prepare('INSERT INTO integrations(provider,access_token,refresh_token,expires_at,metadata) VALUES(?,?,?,?,?) ON CONFLICT(provider) DO UPDATE SET access_token=excluded.access_token,refresh_token=COALESCE(excluded.refresh_token,integrations.refresh_token),expires_at=excluded.expires_at,metadata=excluded.metadata,updated_at=CURRENT_TIMESTAMP');
    $stmt->execute([$provider, studio_encrypt($access), $refresh ? studio_encrypt($refresh) : null, $expires, json_encode($metadata)]);
}
function studio_integration(string $provider): ?array {
    $stmt = studio_db()->prepare('SELECT * FROM integrations WHERE provider=?'); $stmt->execute([$provider]); $row = $stmt->fetch();
    if (!$row) return null;
    $row['access_token'] = studio_decrypt($row['access_token']);
    $row['refresh_token'] = $row['refresh_token'] ? studio_decrypt($row['refresh_token']) : null;
    $row['metadata'] = json_decode($row['metadata'] ?: '{}', true) ?: [];
    return $row;
}
function studio_http(string $url, string $method = 'GET', array $headers = [], ?string $body = null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL extension is required.');
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>25,CURLOPT_CONNECTTIMEOUT=>8]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $result = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $error = curl_error($ch); curl_close($ch);
    if ($result === false) throw new RuntimeException('Connection failed: ' . $error);
    $decoded = json_decode($result, true);
    if ($code < 200 || $code >= 300) throw new RuntimeException('Provider returned HTTP ' . $code . ': ' . substr((string)($decoded['error_description'] ?? $decoded['message'] ?? $result), 0, 300));
    return ['status'=>$code,'body'=>$decoded ?? $result];
}
function studio_google_token(array $row): string {
    if (($row['expires_at'] ?? 0) > time() + 60) return $row['access_token'];
    if (!$row['refresh_token']) return $row['access_token'];
    $response = studio_http('https://oauth2.googleapis.com/token','POST',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['client_id'=>studio_env('GOOGLE_CLIENT_ID'),'client_secret'=>studio_env('GOOGLE_CLIENT_SECRET'),'refresh_token'=>$row['refresh_token'],'grant_type'=>'refresh_token']));
    $data = $response['body']; $access = $data['access_token'] ?? ''; if (!$access) throw new RuntimeException('Gmail token refresh failed. Reconnect Gmail.');
    studio_store_integration('gmail',$access,$row['refresh_token'],time()+(int)($data['expires_in'] ?? 3600),$row['metadata']); return $access;
}
function studio_csrf(): string { studio_session(); if (empty($_SESSION['studio_csrf'])) $_SESSION['studio_csrf'] = bin2hex(random_bytes(32)); return $_SESSION['studio_csrf']; }
