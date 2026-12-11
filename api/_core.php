<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

function data_root(): string {
    // Goes in the domain directory BESIDE public_html, not inside the public website.
    $root = dirname(dirname(__DIR__)) . '/.stickerhaven-private';
    if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
        throw new RuntimeException('Order storage is not writable.');
    }
    if (!is_writable($root)) throw new RuntimeException('Order storage is not writable.');
    if (!is_dir($root . '/orders') && !mkdir($root . '/orders', 0700, true) && !is_dir($root . '/orders')) {
        throw new RuntimeException('Cannot initialize orders folder.');
    }
    return $root;
}
function json_response(int $status, array $data): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    exit;
}
function safe_text(mixed $raw, int $max = 250): string {
    if (!is_string($raw)) return '';
    $s = trim(strip_tags($raw));
    $s = str_replace(["\0", "\r"], '', $s);
    return substr($s, 0, $max);
}
function allowed(string $value, array $options): bool { return in_array($value, $options, true); }
function valid_order_id(string $id): bool { return (bool)preg_match('/^SH-\d{8}-[A-F0-9]{10}$/', $id); }
function order_path(string $id): string { return data_root() . '/orders/' . $id . '.json'; }
function read_order(string $id): ?array {
    if (!valid_order_id($id)) return null;
    $path = order_path($id);
    if (!is_file($path)) return null;
    $handle = fopen($path, 'r');
    if (!$handle) return null;
    flock($handle, LOCK_SH);
    $raw = stream_get_contents($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    $result = json_decode($raw ?: '', true);
    return is_array($result) ? $result : null;
}
function write_order(string $id, array $record): void {
    if (!valid_order_id($id)) throw new RuntimeException('Invalid ID');
    $path = order_path($id);
    $handle = fopen($path, 'c+');
    if (!$handle) throw new RuntimeException('Cannot save order');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('Unable to lock order');
        ftruncate($handle, 0);rewind($handle);
        if (fwrite($handle, json_encode($record, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES)) === false) throw new RuntimeException('Unable to write order');
        fflush($handle);flock($handle, LOCK_UN);
    } finally { fclose($handle); }
    @chmod($path, 0600);
}
function order_upload(array $file, string $basepath, string $prefix, int $maxBytes, array $allowedMimes): ?array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new InvalidArgumentException('There was an error uploading your artwork.');
    if (!is_uploaded_file($file['tmp_name'] ?? '')) throw new InvalidArgumentException('Invalid upload.');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) throw new InvalidArgumentException('The artwork file exceeds the size limit.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!array_key_exists($mime, $allowedMimes)) throw new InvalidArgumentException('Please use a PNG, JPG, WEBP or PDF file.');
    $ext = $allowedMimes[$mime];
    $original = safe_text(basename((string)($file['name'] ?? 'artwork')), 130);
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($extension, $mime === 'image/jpeg' ? ['jpg','jpeg'] : [$ext], true)) {
        throw new InvalidArgumentException('File name extension does not match the uploaded file.');
    }
    if ($mime !== 'application/pdf' && @getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('The uploaded image could not be verified.');
    }
    $stored = $prefix . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $basepath . '/' . $stored)) throw new RuntimeException('Could not save the uploaded file.');
    @chmod($basepath . '/' . $stored, 0600);
    return ['name' => $original, 'stored' => $stored, 'type' => $mime, 'bytes' => $size];
}
function same_site_origin(): bool {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') return true;
    $originHost = parse_url($origin, PHP_URL_HOST);
    $serverHost = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    return is_string($originHost) && strcasecmp($originHost, $serverHost) === 0;
}
function api_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('stickerhaven_admin');
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
    session_start();
}
function current_password_hash(): string {
    $override = data_root() . '/admin-password.json';
    if (is_file($override)) {
        $json = json_decode((string)file_get_contents($override), true);
        if (is_array($json) && !empty($json['hash'])) return $json['hash'];
    }
    return INITIAL_ADMIN_PASSWORD_HASH;
}
