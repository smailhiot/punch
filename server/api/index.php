<?php
/* Punch — API (PHP 8.1+). Toutes les réponses sont en JSON. */
declare(strict_types=1);
require __DIR__ . '/lib.php';

cors();
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

set_exception_handler(function (Throwable $e) {
    error_log('[punch] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    out(['error' => 'Erreur du serveur'] + (cfg('DEBUG') ? ['detail' => $e->getMessage()] : []), 500);
});

migrate();

$route = $_GET['r'] ?? ($_SERVER['PATH_INFO'] ?? '');
$route = trim((string)$route, '/');
$method = $_SERVER['REQUEST_METHOD'];
$parts = $route === '' ? [] : explode('/', $route);

function route(string $m, string $pattern): ?array {
    global $method, $parts;
    if ($m !== $method) return null;
    $p = $pattern === '' ? [] : explode('/', $pattern);
    if (count($p) !== count($parts)) return null;
    $args = [];
    foreach ($p as $i => $seg) {
        if ($seg !== '' && $seg[0] === ':') { $args[] = $parts[$i]; continue; }
        if ($seg !== $parts[$i]) return null;
    }
    return $args;
}

/* =================== Santé =================== */
if (route('GET', '') !== null || route('GET', 'health') !== null) {
    out(['ok' => true, 'app' => 'Punch', 'version' => 2, 'signup' => (bool) cfg('ALLOW_SIGNUP', true), 'time' => now_ms()]);
}

/* =================== Connexion =================== */
if (route('POST', 'auth/login') !== null) {
    $b = body();
    $email = mb_strtolower(str($b, 'email', 160));
    $pass = (string)($b['password'] ?? '');
    if (too_many_attempts($email)) fail('Trop d\'essais. Réessayez dans 15 minutes.', 429);
    $u = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
    if (!$u || !password_verify($pass, $u['pass_hash'])) { note_attempt($email); fail('Courriel ou mot de passe incorrect', 401); }
    if (!$u['active']) fail('Ce compte est désactivé', 403);
    if ($u['company_id']) company_gate((int)$u['company_id']);
    if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
    $tok = new_token((int)$u['id'], str($b, 'device', 120));
    out(['token' => $tok, 'user' => user_public($u), 'company' => company_public($u['company_id'] ? (int)$u['company_id'] : null)]);
}

/* Demande d'inscription (site web ou app) : entreprise ou travailleur autonome.
   Le compte reste « en attente » jusqu'à l'approbation par l'administrateur de Punch. */
if (route('POST', 'auth/signup') !== null) {
    if (!cfg('ALLOW_SIGNUP', true)) fail('Les inscriptions sont fermées', 403);
    $b = body();
    if (!empty($b['website'])) out(['pending' => true], 201);          // piège à robots
    $email = mb_strtolower(str($b, 'email', 160));
    $name = str($b, 'name', 160);
    $cname = str($b, 'company', 160) ?: $name;
    $pass = (string)($b['password'] ?? '');
    $lang = ($b['lang'] ?? 'fr') === 'en' ? 'en' : 'fr';
    $en = $lang === 'en';
    if (!valid_email($email)) fail($en ? 'Invalid email' : 'Courriel invalide');
    if ($name === '') fail($en ? 'Enter your name' : 'Entrez votre nom');
    if (mb_strlen($pass) < 8) fail($en ? 'Password must be at least 8 characters' : 'Le mot de passe doit contenir au moins 8 caractères');
    if (too_many_attempts($email)) fail($en ? 'Too many attempts. Try again in 15 minutes.' : 'Trop d\'essais. Réessayez dans 15 minutes.', 429);
    note_attempt($email);
    if (q('SELECT id FROM users WHERE email = ?', [$email])->fetch()) fail($en ? 'This email already has an account' : 'Ce courriel a déjà un compte');
    $team = max(1, min(10000, (int)($b['teamSize'] ?? 1)));
    $plan = in_array($b['plan'] ?? '', ['solo', 'team'], true) ? $b['plan'] : ($team > 1 ? 'team' : 'solo');
    db()->beginTransaction();
    q('INSERT INTO companies (name, email, phone, active, status, team_size, plan, lang, signup_note) VALUES (?,?,?,0,"pending",?,?,?,?)',
      [$cname, $email, str($b, 'phone', 60), $team, $plan, $lang, str($b, 'message', 2000)]);
    $cid = (int) db()->lastInsertId();
    q('INSERT INTO users (company_id, email, name, pass_hash, role) VALUES (?,?,?,?,?)', [$cid, $email, $name, password_hash($pass, PASSWORD_DEFAULT), 'owner']);
    db()->commit();
    send_mail(cfg('ADMIN_EMAIL', ''), "Punch : nouvelle inscription à approuver — $cname",
        "Entreprise : $cname\nResponsable : $name\nCourriel : $email\nTéléphone : " . str($b, 'phone', 60) . "\nEmployés : $team\nForfait : $plan\nLangue : $lang\n\n" . str($b, 'message', 2000) . "\n\nApprouvez-la dans l'app : Réglages › Administration de Punch.");
    send_mail($email, $en ? 'Punch: we received your request' : 'Punch : nous avons bien reçu votre demande', $en
        ? "Hello $name,\n\nThanks for signing up for Punch. We review every request by hand; you will get an email as soon as your account is active (usually within one business day).\n\nThe Punch team"
        : "Bonjour $name,\n\nMerci de votre inscription à Punch. Nous validons chaque demande; vous recevrez un courriel dès que votre compte sera activé (habituellement en moins d'un jour ouvrable).\n\nL'équipe Punch");
    out(['pending' => true], 201);
}

if (route('POST', 'auth/logout') !== null) {
    $u = auth();
    q('DELETE FROM tokens WHERE token_hash = ?', [$u['token_hash']]);
    out(['ok' => true]);
}

/* =================== Mon compte =================== */
if (route('GET', 'me') !== null) {
    $u = auth();
    out(['user' => user_public($u), 'company' => company_public($u['company_id'])]);
}
if (route('PUT', 'me/password') !== null) {
    $u = auth(); $b = body();
    if (!password_verify((string)($b['old'] ?? ''), $u['pass_hash'])) fail('Mot de passe actuel incorrect', 403);
    check_password((string)($b['new'] ?? ''));
    q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash((string)$b['new'], PASSWORD_DEFAULT), $u['id']]);
    q('DELETE FROM tokens WHERE user_id = ? AND token_hash <> ?', [$u['id'], $u['token_hash']]);   // déconnecte les autres appareils
    out(['ok' => true]);
}

/* =================== Entreprise (administrateur de l'entreprise) =================== */
if (route('PUT', 'company') !== null) {
    $u = auth(); $cid = need_owner($u); $b = body();
    $c = q('SELECT * FROM companies WHERE id = ?', [$cid])->fetch();
    $name = array_key_exists('name', $b) ? str($b, 'name', 160) : $c['name'];
    if ($name === '') fail('Le nom de l\'entreprise est requis');
    $settings = array_key_exists('settings', $b) && is_array($b['settings']) ? json_encode($b['settings'], JSON_UNESCAPED_UNICODE) : $c['settings'];
    q('UPDATE companies SET name=?, addr=?, phone=?, email=?, show_rates=?, settings=? WHERE id=?', [
        $name,
        array_key_exists('addr', $b) ? str($b, 'addr') : $c['addr'],
        array_key_exists('phone', $b) ? str($b, 'phone', 60) : $c['phone'],
        array_key_exists('email', $b) ? str($b, 'email', 160) : $c['email'],
        array_key_exists('showRates', $b) ? (int)(bool)$b['showRates'] : (int)$c['show_rates'],
        $settings, $cid]);
    out(['company' => company_public($cid)]);
}

/* =================== Équipe =================== */
if (route('GET', 'team') !== null) {
    $u = auth(); $cid = need_owner($u);
    $users = q('SELECT * FROM users WHERE company_id = ? ORDER BY role, name', [$cid])->fetchAll();
    $act = [];
    foreach (q('SELECT user_id, data, ts FROM actives WHERE company_id = ? AND data IS NOT NULL', [$cid])->fetchAll() as $a) $act[(int)$a['user_id']] = json_decode($a['data'], true);
    out(['users' => array_map(fn($x) => user_public($x) + ['active_punch' => $act[(int)$x['id']] ?? null], $users)]);
}
if (route('POST', 'team') !== null) {
    $u = auth(); $cid = need_owner($u); $b = body();
    $email = mb_strtolower(str($b, 'email', 160)); $name = str($b, 'name', 160);
    $role = ($b['role'] ?? 'employee') === 'owner' ? 'owner' : 'employee';
    if (!valid_email($email)) fail('Courriel invalide');
    if ($name === '') fail('Entrez le nom');
    check_password((string)($b['password'] ?? ''));
    if (q('SELECT id FROM users WHERE email = ?', [$email])->fetch()) fail('Ce courriel a déjà un compte');
    q('INSERT INTO users (company_id, email, name, pass_hash, role) VALUES (?,?,?,?,?)', [$cid, $email, $name, password_hash((string)$b['password'], PASSWORD_DEFAULT), $role]);
    out(['user' => user_public(q('SELECT * FROM users WHERE id = ?', [db()->lastInsertId()])->fetch())], 201);
}
if (($a = route('PUT', 'team/:id')) !== null) {
    $u = auth(); $cid = need_owner($u); $b = body();
    $t = q('SELECT * FROM users WHERE id = ? AND company_id = ?', [(int)$a[0], $cid])->fetch();
    if (!$t) fail('Utilisateur introuvable', 404);
    $self = (int)$t['id'] === $u['id'];
    $role = array_key_exists('role', $b) ? (($b['role'] === 'owner') ? 'owner' : 'employee') : $t['role'];
    $active = array_key_exists('active', $b) ? (int)(bool)$b['active'] : (int)$t['active'];
    if ($self && ($role !== 'owner' || !$active)) fail('Vous ne pouvez pas retirer vos propres droits');
    q('UPDATE users SET name = ?, role = ?, active = ? WHERE id = ?', [array_key_exists('name', $b) ? (str($b, 'name', 160) ?: $t['name']) : $t['name'], $role, $active, $t['id']]);
    if (!empty($b['password'])) { check_password((string)$b['password']); q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash((string)$b['password'], PASSWORD_DEFAULT), $t['id']]); q('DELETE FROM tokens WHERE user_id = ?', [$t['id']]); }
    if (!$active) q('DELETE FROM tokens WHERE user_id = ?', [$t['id']]);
    out(['user' => user_public(q('SELECT * FROM users WHERE id = ?', [$t['id']])->fetch())]);
}

/* =================== Administration de Punch =================== */
if (route('GET', 'admin/companies') !== null) {
    $u = auth(); need_superadmin($u);
    $rows = q('SELECT c.*, (SELECT COUNT(*) FROM users x WHERE x.company_id = c.id) AS users,
                      (SELECT COUNT(*) FROM entries e WHERE e.company_id = c.id AND e.deleted = 0) AS entries,
                      (SELECT MAX(t.last_used) FROM tokens t JOIN users x ON x.id = t.user_id WHERE x.company_id = c.id) AS last_seen,
                      (SELECT x.email FROM users x WHERE x.company_id = c.id AND x.role = "owner" ORDER BY x.id LIMIT 1) AS owner_email
               FROM companies c ORDER BY (c.status = "pending") DESC, c.created_at DESC')->fetchAll();
    out(['companies' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'active' => (bool)$c['active'], 'status' => $c['status'], 'users' => (int)$c['users'],
        'entries' => (int)$c['entries'], 'lastSeen' => $c['last_seen'], 'ownerEmail' => $c['owner_email'], 'createdAt' => $c['created_at'],
        'phone' => $c['phone'], 'teamSize' => (int)$c['team_size'], 'plan' => $c['plan'], 'lang' => $c['lang'], 'note' => $c['signup_note']], $rows)]);
}
if (route('POST', 'admin/companies') !== null) {
    $u = auth(); need_superadmin($u); $b = body();
    $cname = str($b, 'company', 160); $name = str($b, 'name', 160); $email = mb_strtolower(str($b, 'email', 160));
    if ($cname === '' || $name === '') fail('Nom de l\'entreprise et du responsable requis');
    if (!valid_email($email)) fail('Courriel invalide');
    check_password((string)($b['password'] ?? ''));
    if (q('SELECT id FROM users WHERE email = ?', [$email])->fetch()) fail('Ce courriel a déjà un compte');
    db()->beginTransaction();
    q('INSERT INTO companies (name, email, status, active) VALUES (?,?,"active",1)', [$cname, $email]);
    $cid = (int) db()->lastInsertId();
    q('INSERT INTO users (company_id, email, name, pass_hash, role) VALUES (?,?,?,?,?)', [$cid, $email, $name, password_hash((string)$b['password'], PASSWORD_DEFAULT), 'owner']);
    db()->commit();
    out(['company' => company_public($cid)], 201);
}
if (($a = route('PUT', 'admin/companies/:id')) !== null) {
    $u = auth(); need_superadmin($u); $b = body();
    $cid = (int)$a[0];
    if (!q('SELECT id FROM companies WHERE id = ?', [$cid])->fetch()) fail('Entreprise introuvable', 404);
    $cur = q('SELECT * FROM companies WHERE id = ?', [$cid])->fetch();
    $status = $b['status'] ?? (array_key_exists('active', $b) ? ($b['active'] ? 'active' : 'suspended') : null);
    if ($status !== null) {
        if (!in_array($status, ['active', 'suspended', 'refused'], true)) fail('Statut invalide');
        if ($status !== 'active' && $u['company_id'] === $cid) fail('Vous ne pouvez pas suspendre votre propre entreprise');
        q('UPDATE companies SET status = ?, active = ? WHERE id = ?', [$status, (int)($status === 'active'), $cid]);
        if ($status !== 'active') q('DELETE t FROM tokens t JOIN users x ON x.id = t.user_id WHERE x.company_id = ?', [$cid]);
        if ($cur['status'] === 'pending') {
            $o = q('SELECT name, email FROM users WHERE company_id = ? AND role = "owner" ORDER BY id LIMIT 1', [$cid])->fetch();
            $en = $cur['lang'] === 'en';
            $app = cfg('APP_URL', 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . '/app/');
            if ($o && $status === 'active') send_mail($o['email'], $en ? 'Punch: your account is active' : 'Punch : votre compte est activé', $en
                ? "Hello {$o['name']},

Your Punch account is active. Sign in with your email and password:
$app

Then add your clients and your employees in Settings.

The Punch team"
                : "Bonjour {$o['name']},

Votre compte Punch est activé. Connectez-vous avec votre courriel et votre mot de passe :
$app

Ajoutez ensuite vos clients et vos employés dans Réglages.

L'équipe Punch");
            if ($o && $status === 'refused') send_mail($o['email'], $en ? 'Punch: your request' : 'Punch : votre demande', $en
                ? "Hello {$o['name']},

We could not accept your Punch request at this time. Reply to this email if you have questions.

The Punch team"
                : "Bonjour {$o['name']},

Nous ne pouvons pas accepter votre demande Punch pour le moment. Répondez à ce courriel si vous avez des questions.

L'équipe Punch");
        }
    }
    if (!empty($b['name'])) q('UPDATE companies SET name = ? WHERE id = ?', [str($b, 'name', 160), $cid]);
    out(['company' => company_public($cid)]);
}
if (($a = route('PUT', 'admin/companies/:id/owner-password')) !== null) {
    $u = auth(); need_superadmin($u); $b = body();
    check_password((string)($b['password'] ?? ''));
    $o = q('SELECT id FROM users WHERE company_id = ? AND role = "owner" ORDER BY id LIMIT 1', [(int)$a[0]])->fetch();
    if (!$o) fail('Aucun responsable', 404);
    q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash((string)$b['password'], PASSWORD_DEFAULT), $o['id']]);
    q('DELETE FROM tokens WHERE user_id = ?', [$o['id']]);
    out(['ok' => true]);
}

/* =================== Synchronisation =================== */
function show_rates(int $cid): bool { return (bool) q('SELECT show_rates FROM companies WHERE id = ?', [$cid])->fetchColumn(); }

/** Ce que l'appareil a le droit de voir, modifié depuis $since. */
function sync_payload(array $u, int $since): array {
    $cid = $u['company_id'];
    $owner = $u['role'] === 'owner';
    $hide = !$owner && !show_rates($cid);
    $since = max(0, $since - 5000);   // chevauchement : la fusion côté appareil est idempotente
    $clients = [];
    foreach (q('SELECT id, data, deleted, ts FROM clients WHERE company_id = ? AND ts > ? ORDER BY ts', [$cid, $since])->fetchAll() as $r) {
        $d = json_decode($r['data'], true) ?: [];
        if ($hide) unset($d['rate']);
        $clients[] = ['id' => $r['id'], 'data' => $d, 'deleted' => (bool)$r['deleted'], 'ts' => (int)$r['ts']];
    }
    $names = [];
    foreach (q('SELECT id, name FROM users WHERE company_id = ?', [$cid])->fetchAll() as $x) $names[(int)$x['id']] = $x['name'];
    $sql = 'SELECT id, user_id, data, deleted, ts FROM entries WHERE company_id = ? AND ts > ?' . ($owner ? '' : ' AND user_id = ?') . ' ORDER BY ts';
    $entries = [];
    foreach (q($sql, $owner ? [$cid, $since] : [$cid, $since, $u['id']])->fetchAll() as $r) {
        $d = json_decode($r['data'], true) ?: [];
        if ($hide) unset($d['rate']);
        $d['userId'] = (int)$r['user_id']; $d['userName'] = $names[(int)$r['user_id']] ?? '';
        $entries[] = ['id' => $r['id'], 'data' => $d, 'deleted' => (bool)$r['deleted'], 'ts' => (int)$r['ts']];
    }
    $res = ['now' => now_ms(), 'clients' => $clients, 'entries' => $entries, 'company' => company_public($cid), 'user' => user_public($u)];
    if ($owner) {
        $res['team'] = [];
        foreach (q('SELECT u.id, u.name, u.role, u.active, a.data FROM users u LEFT JOIN actives a ON a.user_id = u.id WHERE u.company_id = ?', [$cid])->fetchAll() as $x)
            $res['team'][] = ['id' => (int)$x['id'], 'name' => $x['name'], 'role' => $x['role'], 'active' => (bool)$x['active'], 'punch' => $x['data'] ? json_decode($x['data'], true) : null];
    }
    return $res;
}

function valid_id($id): bool { return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,48}$/', $id) === 1; }
function clean_data($d): array {
    if (!is_array($d)) return [];
    unset($d['id'], $d['userId'], $d['userName']);
    return $d;
}

if (route('GET', 'sync') !== null) {
    $u = auth(); need_company($u);
    out(sync_payload($u, (int)($_GET['since'] ?? 0)));
}

if (route('POST', 'sync') !== null) {
    $u = auth(); $cid = need_company($u); $b = body();
    $owner = $u['role'] === 'owner';
    $hide = !$owner && !show_rates($cid);
    $rejected = [];
    db()->beginTransaction();

    // Clients : seul l'administrateur de l'entreprise les modifie
    foreach (($b['clients'] ?? []) as $c) {
        if (!is_array($c) || !valid_id($c['id'] ?? null)) continue;
        if (!$owner) { $rejected[] = ['type' => 'client', 'id' => $c['id'], 'why' => 'lecture seule']; continue; }
        $data = json_encode(clean_data($c['data'] ?? []), JSON_UNESCAPED_UNICODE);
        q('INSERT INTO clients (id, company_id, data, deleted, ts) VALUES (?,?,?,?,?)
           ON DUPLICATE KEY UPDATE data = VALUES(data), deleted = VALUES(deleted), ts = VALUES(ts)',
          [$c['id'], $cid, $data, (int)!empty($c['deleted']), now_ms()]);
    }

    // Entrées
    foreach (($b['entries'] ?? []) as $e) {
        if (!is_array($e) || !valid_id($e['id'] ?? null)) continue;
        $cur = q('SELECT user_id, data, deleted FROM entries WHERE company_id = ? AND id = ?', [$cid, $e['id']])->fetch();
        $curData = $cur ? (json_decode($cur['data'], true) ?: []) : [];
        $data = clean_data($e['data'] ?? []);
        $del = !empty($e['deleted']);
        if ($owner) {
            $uid = $cur ? (int)$cur['user_id'] : $u['id'];
        } else {
            // Employé : seulement ses propres entrées, jamais une entrée déjà facturée
            if ($cur && (int)$cur['user_id'] !== $u['id']) { $rejected[] = ['type' => 'entry', 'id' => $e['id'], 'why' => 'pas à vous']; continue; }
            if ($cur && !empty($curData['billed'])) { $rejected[] = ['type' => 'entry', 'id' => $e['id'], 'why' => 'déjà facturée']; continue; }
            $uid = $u['id'];
            // Facturé / payé : décidé par l'entreprise. Taux : gardé ou pris du client si l'employé ne le voit pas.
            $data['billed'] = !empty($curData['billed']); $data['paid'] = !empty($curData['paid']);
            if ($hide) {
                if (isset($curData['rate'])) $data['rate'] = $curData['rate'];
                else {
                    $cl = q('SELECT data FROM clients WHERE company_id = ? AND id = ?', [$cid, (string)($data['clientId'] ?? '')])->fetchColumn();
                    $data['rate'] = $cl ? (json_decode($cl, true)['rate'] ?? 0) : 0;
                }
            }
        }
        q('INSERT INTO entries (id, company_id, user_id, data, deleted, ts) VALUES (?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE data = VALUES(data), deleted = VALUES(deleted), ts = VALUES(ts)',
          [$e['id'], $cid, $uid, json_encode($data, JSON_UNESCAPED_UNICODE), (int)$del, now_ms()]);
    }

    // Punch en cours
    if (array_key_exists('active', $b)) {
        $a = is_array($b['active']) ? $b['active'] : null;
        if ($a) unset($a['materials']);
        q('INSERT INTO actives (user_id, company_id, data, ts) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE data = VALUES(data), ts = VALUES(ts)',
          [$u['id'], $cid, $a ? json_encode($a, JSON_UNESCAPED_UNICODE) : null, now_ms()]);
    }
    db()->commit();
    $res = sync_payload($u, (int)($b['since'] ?? 0));
    // Changements refusés : renvoyer la version du serveur pour que l'appareil se corrige
    $force = ['clients' => [], 'entries' => []];
    foreach ($rejected as $r) {
        if ($r['type'] === 'client') {
            $row = q('SELECT id, data, deleted, ts FROM clients WHERE company_id = ? AND id = ?', [$cid, $r['id']])->fetch();
            $d = $row ? (json_decode($row['data'], true) ?: []) : [];
            if ($hide) unset($d['rate']);
            $force['clients'][] = ['id' => $r['id'], 'data' => $d, 'deleted' => !$row || (bool)$row['deleted'], 'ts' => $row ? (int)$row['ts'] : 0];
        } else {
            $row = q('SELECT id, user_id, data, deleted, ts FROM entries WHERE company_id = ? AND id = ?', [$cid, $r['id']])->fetch();
            $mine = $row && ((int)$row['user_id'] === $u['id'] || $owner);
            $d = $mine ? (json_decode($row['data'], true) ?: []) : [];
            if ($hide) unset($d['rate']);
            if ($mine) $d['userId'] = (int)$row['user_id'];
            $force['entries'][] = ['id' => $r['id'], 'data' => $d, 'deleted' => !$mine || (bool)$row['deleted'], 'ts' => $mine ? (int)$row['ts'] : 0];
        }
    }
    out($res + ['rejected' => $rejected, 'force' => $force]);
}

/* =================== Photos du matériel =================== */
function photo_path(int $cid, string $id): string {
    $dir = rtrim(cfg('UPLOAD_DIR', __DIR__ . '/uploads'), '/') . '/' . $cid;
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    return $dir . '/' . $id . '.jpg';
}
if (route('POST', 'photos') !== null) {
    $u = auth(); $cid = need_company($u); $b = body();
    $id = (string)($b['id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('Identifiant de photo invalide');
    $raw = base64_decode(preg_replace('#^data:image/\w+;base64,#', '', (string)($b['data'] ?? '')), true);
    if ($raw === false || strlen($raw) < 100) fail('Photo illisible');
    if (strlen($raw) > 6 * 1024 * 1024) fail('Photo trop lourde (6 Mo max)', 413);
    $info = @getimagesizefromstring($raw);
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) fail('Format de photo non accepté');
    $ex = q('SELECT company_id FROM photos WHERE id = ?', [$id])->fetch();
    if ($ex && (int)$ex['company_id'] !== $cid) fail('Identifiant déjà utilisé', 409);
    file_put_contents(photo_path($cid, $id), $raw);
    q('INSERT INTO photos (id, company_id, user_id, size) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE size = VALUES(size)', [$id, $cid, $u['id'], strlen($raw)]);
    out(['ok' => true, 'id' => $id], 201);
}
if (($a = route('GET', 'photos/:id')) !== null) {
    $u = auth(); $cid = need_company($u);
    $id = $a[0];
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('Identifiant invalide');
    $p = q('SELECT company_id, user_id FROM photos WHERE id = ?', [$id])->fetch();
    if (!$p || (int)$p['company_id'] !== $cid) fail('Photo introuvable', 404);
    if ($u['role'] !== 'owner' && (int)$p['user_id'] !== $u['id']) fail('Photo introuvable', 404);
    $f = photo_path($cid, $id);
    if (!is_file($f)) fail('Photo introuvable', 404);
    out(['id' => $id, 'data' => 'data:image/jpeg;base64,' . base64_encode(file_get_contents($f))]);
}

fail('Route inconnue : ' . $method . ' /' . $route, 404);
