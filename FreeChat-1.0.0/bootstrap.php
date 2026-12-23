<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
foreach ([STORAGE_ROOT, IMPORT_ROOT, UPLOAD_ROOT] as $directory) {
    if (!is_dir($directory)) @mkdir($directory, 0775, true);
}
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
if (session_status() !== PHP_SESSION_ACTIVE) { session_name(SESSION_COOKIE); session_start(); }

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('FreeChat 需要启用 PHP PDO SQLite 扩展（pdo_sqlite）。');
    }
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('PRAGMA journal_mode=WAL'); $pdo->exec('PRAGMA synchronous=NORMAL'); $pdo->exec('PRAGMA foreign_keys=ON'); migrate($pdo); return $pdo;
}
function migrate(PDO $pdo): void {
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, display_name TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS friend_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, from_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, to_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, status TEXT NOT NULL DEFAULT 'pending', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(from_user_id, to_user_id));
CREATE INDEX IF NOT EXISTS idx_requests_to ON friend_requests(to_user_id, status);
CREATE TABLE IF NOT EXISTS friendships (user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, friend_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(user_id, friend_id));
CREATE TABLE IF NOT EXISTS conversations (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, peer_user_id INTEGER REFERENCES users(id) ON DELETE CASCADE, import_source_key TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE UNIQUE INDEX IF NOT EXISTS idx_conversation_peer ON conversations(owner_id, peer_user_id) WHERE peer_user_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_conversation_import ON conversations(owner_id, import_source_key) WHERE import_source_key IS NOT NULL;
CREATE TABLE IF NOT EXISTS messages (id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE, sender_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, body TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT 'text', attachment_path TEXT, attachment_name TEXT, attachment_mime TEXT, attachment_size INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, client_id TEXT);
CREATE INDEX IF NOT EXISTS idx_messages_conversation ON messages(conversation_id, id);
CREATE TABLE IF NOT EXISTS import_contacts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, source_key TEXT NOT NULL, root_path TEXT NOT NULL, username TEXT, display_name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT '聊天', avatar_path TEXT, message_count INTEGER NOT NULL DEFAULT 0, imported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, archive_id TEXT, UNIQUE(user_id, source_key));
CREATE INDEX IF NOT EXISTS idx_import_contacts_user ON import_contacts(user_id, display_name);
CREATE INDEX IF NOT EXISTS idx_import_contacts_archive ON import_contacts(user_id, archive_id);
CREATE TABLE IF NOT EXISTS history_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, import_contact_id INTEGER NOT NULL REFERENCES import_contacts(id) ON DELETE CASCADE, external_id TEXT, sender_key TEXT, sender_name TEXT, body TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT 'text', media_path TEXT, occurred_at INTEGER NOT NULL, raw_json TEXT, UNIQUE(import_contact_id, external_id));
CREATE INDEX IF NOT EXISTS idx_history_contact_time ON history_messages(import_contact_id, occurred_at, id);
CREATE TABLE IF NOT EXISTS conversation_history_links (conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE, import_contact_id INTEGER NOT NULL REFERENCES import_contacts(id) ON DELETE CASCADE, linked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(conversation_id, import_contact_id));
CREATE INDEX IF NOT EXISTS idx_history_links_contact ON conversation_history_links(import_contact_id);
CREATE TABLE IF NOT EXISTS import_archives (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, archive_id TEXT NOT NULL UNIQUE, original_name TEXT NOT NULL DEFAULT '', total_bytes INTEGER NOT NULL DEFAULT 0, total_chunks INTEGER NOT NULL DEFAULT 0, zip_path TEXT NOT NULL, extract_path TEXT, status TEXT NOT NULL DEFAULT 'uploading', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, completed_at TEXT);
CREATE INDEX IF NOT EXISTS idx_import_archives_user ON import_archives(user_id, created_at DESC);
SQL);
    $columns = $pdo->query('PRAGMA table_info(import_contacts)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('archive_id', $columns, true)) $pdo->exec('ALTER TABLE import_contacts ADD COLUMN archive_id TEXT');
}
function json_response(array $payload, int $status = 200): never { http_response_code($status); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function request_data(): array { if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) { $data = json_decode(file_get_contents('php://input') ?: '{}', true); return is_array($data) ? $data : []; } return $_POST; }
function csrf_token(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24)); return $_SESSION['csrf']; }
function require_csrf(): void { $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? ''); if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)$token)) json_response(['ok'=>false,'error'=>'请求已过期，请刷新页面后重试'], 419); }
function current_user(): ?array { if (empty($_SESSION['user_id'])) return null; $s=db()->prepare('SELECT id,username,display_name,created_at FROM users WHERE id=?'); $s->execute([(int)$_SESSION['user_id']]); return $s->fetch() ?: null; }
function require_auth(): array { $u=current_user(); if (!$u) json_response(['ok'=>false,'error'=>'请先登录'],401); return $u; }
function clean_text(mixed $value, int $max=4000): string { $v=trim((string)$value); if(function_exists('mb_strlen')) return mb_strlen($v)>$max ? mb_substr($v,0,$max) : $v; return strlen($v)>$max ? substr($v,0,$max) : $v; }
function relative_import_path(string $input): ?string { $input=trim(str_replace(['\\',"\0"],['/',''],$input)); if ($input===''||str_starts_with($input,'/')||preg_match('/^[A-Za-z]:\//',$input)) return null; $candidate=realpath(IMPORT_ROOT.DIRECTORY_SEPARATOR.$input); $root=realpath(IMPORT_ROOT); if ($candidate===false||$root===false) return null; $prefix=rtrim(str_replace('\\','/',$root),'/').'/'; $normal=str_replace('\\','/',$candidate); if ($normal!==rtrim($prefix,'/')&&!str_starts_with($normal.'/',$prefix)) return null; return $candidate; }
function safe_relative(string $path): ?string { $path=str_replace('\\','/',trim($path)); $path=ltrim($path,'/'); if ($path===''||str_contains($path,"\0")||preg_match('#(^|/)\.\.?(/|$)#',$path)) return null; return $path; }
function detect_mime(string $path): string { if (class_exists('finfo')) { $finfo=new finfo(FILEINFO_MIME_TYPE); return (string)($finfo->file($path) ?: 'application/octet-stream'); } return 'application/octet-stream'; }
function delete_tree(string $path): bool {
    if (is_link($path) || is_file($path)) return @unlink($path);
    if (!is_dir($path)) return true;
    $it = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
    foreach ($it as $item) {
        if (!delete_tree($item->getPathname())) return false;
    }
    return @rmdir($path);
}
function remove_empty_import_parents(string $path): void {
    $root = realpath(IMPORT_ROOT); $current = realpath($path);
    if (!$root || !$current || strcasecmp($current, $root) === 0 || !path_under($root, $current)) return;
    while ($current && strcasecmp($current, $root) !== 0 && @rmdir($current)) {
        $current = realpath(dirname($current));
    }
}


