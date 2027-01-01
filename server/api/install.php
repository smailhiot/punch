<?php
/* Punch — installation : crée les tables et le compte administrateur de Punch.
   À ouvrir une seule fois dans le navigateur, puis SUPPRIMER ce fichier. */
declare(strict_types=1);
if (!is_file(__DIR__ . '/config.php')) { echo 'Créez d\'abord config.php (copie de config.sample.php).'; exit; }
require __DIR__ . '/config.php';
$dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
try { $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
catch (Throwable $e) { echo 'Connexion à la base impossible : vérifiez config.php.'; exit; }

foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__ . '/schema.sql')))) as $sql) {
    if (preg_match('/^\s*(--.*\n\s*)*$/', $sql)) continue;
    $pdo->exec($sql);
}
$hasAdmin = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE is_superadmin = 1')->fetchColumn() > 0;
$msg = '';
if (!$hasAdmin && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $name = trim((string)($_POST['name'] ?? ''));
    $company = trim((string)($_POST['company'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || mb_strlen($pass) < 8) $msg = 'Courriel, nom et mot de passe (8 caractères min.) requis.';
    else {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO companies (name, email) VALUES (?,?)')->execute([$company ?: $name, $email]);
        $cid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO users (company_id, email, name, pass_hash, role, is_superadmin) VALUES (?,?,?,?,?,1)')
            ->execute([$cid, $email, $name, password_hash($pass, PASSWORD_DEFAULT), 'owner']);
        $pdo->commit();
        $hasAdmin = true;
        $msg = 'Compte créé.';
    }
}
?><!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Installation de Punch</title>
<style>body{font:16px system-ui;max-width:460px;margin:40px auto;padding:0 16px}input{display:block;width:100%;padding:10px;margin:6px 0 14px;font:inherit}button{padding:12px 18px;font:inherit}.ok{color:#15803d}.err{color:#b91c1c}</style>
<h1>Installation de Punch</h1>
<p class="ok">✓ Tables de la base prêtes.</p>
<?php if ($msg): ?><p class="<?= $hasAdmin ? 'ok' : 'err' ?>"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
<?php if ($hasAdmin): ?>
  <p class="ok">✓ Le compte administrateur de Punch existe.</p>
  <p><b>Supprimez maintenant le fichier <code>install.php</code></b> du serveur (Gestionnaire de fichiers de cPanel).</p>
<?php else: ?>
  <p>Créez votre compte : administrateur de Punch, et responsable de votre propre entreprise.</p>
  <form method="post">
    <label>Votre nom<input name="name" required></label>
    <label>Nom de votre entreprise<input name="company"></label>
    <label>Courriel<input name="email" type="email" required></label>
    <label>Mot de passe (8 caractères min.)<input name="password" type="password" minlength="8" required></label>
    <button>Créer le compte</button>
  </form>
<?php endif; ?>
