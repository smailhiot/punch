<?php
/* Punch — fonctions communes de l'API (PHP 8.0+, PDO MySQL) */
declare(strict_types=1);

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'config.php manquant : copiez config.sample.php en config.php et remplissez-le.']);
    exit;
}
require __DIR__ . '/config.php';

function cfg(string $k, $default = null) { return defined($k) ? constant($k) : $default; }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = cfg('DB_DSN') ?: ('mysql:host=' . cfg('DB_HOST', 'localhost') . ';dbname=' . cfg('DB_NAME') . ';charset=utf8mb4');
    $pdo = new PDO($dsn, cfg('DB_USER'), cfg('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

/* ---------- Réponses ---------- */
function cors(): void {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, X-Auth-Token, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Max-Age: 86400');
}
function out($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400): never { out(['error' => $msg], $code); }

function body(): array {
    static $b = null;
    if ($b !== null) return $b;
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 12 * 1024 * 1024) fail('Requête trop volumineuse', 413);
    $b = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($b)) fail('JSON invalide');
    return $b;
}
function str(array $a, string $k, int $max = 255): string {
    $v = isset($a[$k]) ? trim((string)$a[$k]) : '';
    return mb_substr($v, 0, $max);
}

/* ---------- Temps (ms) strictement croissant pour la synchro ---------- */
function now_ms(): int {
    static $last = 0;
    $t = (int) floor(microtime(true) * 1000);
    if ($t <= $last) $t = $last + 1;
    return $last = $t;
}

/* ---------- Authentification ---------- */
function bearer(): string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!$h && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) if (strcasecmp($k, 'Authorization') === 0) $h = $v;
    }
    if (preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) return $m[1];
    return $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
}

function new_token(int $userId, string $device = ''): string {
    $tok = bin2hex(random_bytes(32));
    q('INSERT INTO tokens (token_hash, user_id, device) VALUES (?,?,?)', [hash('sha256', $tok), $userId, mb_substr($device, 0, 120)]);
    return $tok;
}

/** Utilisateur connecté (ou erreur 401). */
function auth(): array {
    static $u = null;
    if ($u) return $u;
    $tok = bearer();
    if (!$tok) fail('Non connecté', 401);
    $u = q('SELECT u.*, t.token_hash FROM tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ?', [hash('sha256', $tok)])->fetch();
    if (!$u || !$u['active']) fail('Session expirée, reconnectez-vous', 401);
    if ($u['company_id']) company_gate((int)$u['company_id']);
    q('UPDATE tokens SET last_used = NOW() WHERE token_hash = ?', [$u['token_hash']]);
    $u['id'] = (int)$u['id'];
    $u['company_id'] = $u['company_id'] === null ? null : (int)$u['company_id'];
    return $u;
}
/** Bloque l'accès tant que l'entreprise n'est pas approuvée et active. */
function company_gate(int $cid): void {
    $c = q('SELECT active, status FROM companies WHERE id = ?', [$cid])->fetch();
    if (!$c) fail('Entreprise introuvable', 403);
    if ($c['status'] === 'pending') fail('Votre inscription est en attente d\'approbation. Vous recevrez un courriel dès qu\'elle sera acceptée.', 403);
    if ($c['status'] === 'refused') fail('Votre demande d\'inscription n\'a pas été acceptée.', 403);
    if (!$c['active'] || $c['status'] === 'suspended') fail('Ce compte d\'entreprise est suspendu', 403);
}

/* Mise à jour automatique de la base (installations existantes) */
function migrate(): void {
    $flag = rtrim(cfg('UPLOAD_DIR', __DIR__ . '/uploads'), '/') . '/.schema-v2';
    if (is_file($flag)) return;
    $cols = array_column(q('SHOW COLUMNS FROM companies')->fetchAll(), 'Field');
    $add = [
        'status' => "ADD COLUMN status VARCHAR(12) NOT NULL DEFAULT 'active'",
        'team_size' => 'ADD COLUMN team_size INT UNSIGNED NOT NULL DEFAULT 0',
        'plan' => "ADD COLUMN plan VARCHAR(20) NOT NULL DEFAULT ''",
        'lang' => "ADD COLUMN lang CHAR(2) NOT NULL DEFAULT 'fr'",
        'signup_note' => 'ADD COLUMN signup_note TEXT NULL',
    ];
    foreach ($add as $col => $sql) if (!in_array($col, $cols, true)) db()->exec('ALTER TABLE companies ' . $sql);
    db()->exec("UPDATE companies SET status = 'suspended' WHERE active = 0 AND status = 'active'");
    @mkdir(dirname($flag), 0750, true);
    @file_put_contents($flag, date('c'));
}

/* Courriels (fonction mail() de l'hébergement) */
function send_mail(string $to, string $subject, string $text): void {
    if (!$to || !valid_email($to)) return;
    $from = cfg('MAIL_FROM', 'Punch <no-reply@' . preg_replace('/^www\./', '', $_SERVER['HTTP_HOST'] ?? 'localhost') . '>');
    $headers = "From: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    if (cfg('MAIL_DISABLED')) { error_log("[punch mail] to=$to subject=$subject"); return; }
    @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $text, $headers);
}

function need_company(array $u): int { if (!$u['company_id']) fail('Aucune entreprise liée à ce compte', 403); return $u['company_id']; }
function need_owner(array $u): int { $c = need_company($u); if ($u['role'] !== 'owner') fail('Réservé à l\'administrateur de l\'entreprise', 403); return $c; }
function need_superadmin(array $u): void { if (!$u['is_superadmin']) fail('Réservé à l\'administrateur de Punch', 403); }

function too_many_attempts(string $email): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    q('DELETE FROM login_attempts WHERE at < (NOW() - INTERVAL 1 DAY)');
    $n = (int) q('SELECT COUNT(*) FROM login_attempts WHERE (ip = ? OR email = ?) AND at > (NOW() - INTERVAL 15 MINUTE)', [$ip, $email])->fetchColumn();
    return $n >= 10;
}
function note_attempt(string $email): void { q('INSERT INTO login_attempts (ip, email) VALUES (?,?)', [$_SERVER['REMOTE_ADDR'] ?? '', $email]); }

function valid_email(string $e): bool { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
function check_password(string $p): void { if (mb_strlen($p) < 8) fail('Le mot de passe doit contenir au moins 8 caractères'); }

/* ---------- Représentations publiques ---------- */
function user_public(array $u): array {
    return ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'],
            'isSuperadmin' => (bool)$u['is_superadmin'], 'active' => (bool)$u['active'], 'companyId' => $u['company_id'] === null ? null : (int)$u['company_id']];
}
function company_public(?int $id): ?array {
    if (!$id) return null;
    $c = q('SELECT * FROM companies WHERE id = ?', [$id])->fetch();
    if (!$c) return null;
    return ['id' => (int)$c['id'], 'name' => $c['name'], 'addr' => $c['addr'], 'phone' => $c['phone'], 'email' => $c['email'],
            'showRates' => (bool)$c['show_rates'], 'settings' => $c['settings'] ? json_decode($c['settings'], true) : new stdClass(), 'active' => (bool)$c['active']];
}
