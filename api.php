<?php
// Planning du service technique : enregistrement des données dans MySQL.
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function sortie($x, int $code = 200): void {
    http_response_code($code);
    echo json_encode($x, JSON_UNESCAPED_UNICODE);
    exit;
}

function telecharger(string $url): ?string {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => 'planning-tech']);
        $r = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($r !== false && $code === 200) ? (string)$r : null;
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 25, 'header' => "User-Agent: planning-tech\r\n"]]));
    return $r === false ? null : $r;
}

if (!is_file(__DIR__ . '/config.php')) sortie(['erreur' => 'config.php manquant'], 500);
$cfg = require __DIR__ . '/config.php';

session_name('planning_tech');
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30,
    'path' => dirname($_SERVER['SCRIPT_NAME']) ?: '/',
    'httponly' => true,
    'samesite' => 'Strict',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

try {
    $pdo = new PDO(
        'mysql:host=' . $cfg['db_hote'] . ';dbname=' . $cfg['db_nom'] . ';charset=utf8mb4',
        $cfg['db_utilisateur'], $cfg['db_mot_de_passe'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("CREATE TABLE IF NOT EXISTS planning_docs (
        coll VARCHAR(40) NOT NULL,
        id VARCHAR(120) NOT NULL,
        data MEDIUMTEXT NOT NULL,
        maj TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (coll, id)
    ) DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    sortie(['erreur' => 'base de données injoignable'], 500);
}

$action = $_GET['a'] ?? '';
$methode = $_SERVER['REQUEST_METHOD'];
$role = $_SESSION['role'] ?? null;

// Les écritures doivent venir de la page elle-même.
if ($methode === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'planning') {
    sortie(['erreur' => 'requête refusée'], 403);
}
$corps = [];
if ($methode === 'POST') {
    $brut = file_get_contents('php://input') ?: '';
    if (strlen($brut) > 300000) sortie(['erreur' => 'trop volumineux'], 413);
    $corps = json_decode($brut, true);
    if (!is_array($corps)) sortie(['erreur' => 'données illisibles'], 400);
}

switch ($action) {
    case 'etat':
        sortie(['role' => $role]);

    case 'login':
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        $mdp = (string)($corps['mdp'] ?? '');
        $nouveau = null;
        if ($cfg['mdp_modification'] !== '' && hash_equals((string)$cfg['mdp_modification'], $mdp)) $nouveau = 'modif';
        elseif ($cfg['mdp_lecture'] !== '' && hash_equals((string)$cfg['mdp_lecture'], $mdp)) $nouveau = 'lecture';
        if (!$nouveau) { sleep(1); sortie(['erreur' => 'mot de passe'], 403); }
        session_regenerate_id(true);
        $_SESSION['role'] = $nouveau;
        sortie(['role' => $nouveau]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        sortie(['ok' => true]);
}

if (!$role) sortie(['erreur' => 'non connecté'], 401);

$collections = ['config', 'taches', 'absences', 'prog', 'days', 'type'];

switch ($action) {
    case 'tout':
        $n = (int)$pdo->query('SELECT COUNT(*) FROM planning_docs')->fetchColumn();
        $fichier = __DIR__ . '/donnees_initiales.php';
        if ($n === 0 && is_file($fichier)) {
            $docs = require $fichier;
            $st = $pdo->prepare('REPLACE INTO planning_docs (coll, id, data) VALUES (?, ?, ?)');
            foreach ($docs as $d) {
                if (in_array($d['c'], $collections, true)) {
                    $st->execute([$d['c'], (string)$d['id'], json_encode($d['d'], JSON_UNESCAPED_UNICODE)]);
                }
            }
            @rename($fichier, $fichier . '.importe');
        }
        $res = [];
        foreach ($pdo->query('SELECT coll, id, data FROM planning_docs') as $r) {
            $res[] = ['c' => $r['coll'], 'id' => $r['id'], 'd' => json_decode($r['data'], true)];
        }
        sortie(['docs' => $res]);

    case 'diatomee':
        // Lit les diatomées enregistrées dans les relevés du matin (application « conso »).
        $chemins = array_filter([
            (string)($cfg['conso_sqlite'] ?? ''),
            dirname(__DIR__) . '/public_html/conso/data/releves.sqlite',
            dirname(__DIR__) . '/conso/data/releves.sqlite',
            __DIR__ . '/../conso/data/releves.sqlite',
        ]);
        $fichier = null;
        foreach ($chemins as $c) { if (is_file($c)) { $fichier = $c; break; } }
        if (!$fichier) sortie(['erreur' => 'relevés introuvables']);
        try {
            $s = new PDO('sqlite:' . $fichier, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $jours = (int)($s->query("SELECT v FROM params WHERE k='dia_jours'")->fetchColumn() ?: 28);
            $f = [];
            foreach (['sportif' => 'bassin sportif', 'ludique' => 'bassin ludique', 'patau' => 'pataugeoire'] as $k => $nom) {
                $q = $s->query('SELECT d FROM r WHERE dia_' . $k . ' > 0 ORDER BY d DESC LIMIT 60');
                $f[$k] = ['nom' => $nom, 'dates' => $q->fetchAll(PDO::FETCH_COLUMN)];
            }
            $rel = $s->query("SELECT d, heure, deb_sportif, deb_ludique, deb_patau FROM r WHERE heure IS NOT NULL AND heure <> '' ORDER BY d DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
            sortie(['jours' => $jours, 'filtres' => $f, 'releves' => $rel]);
        } catch (Throwable $e) {
            sortie(['erreur' => 'lecture des relevés impossible'], 500);
        }
    case 'ecrire':
    case 'suppr':
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        if ($role !== 'modif') sortie(['erreur' => 'lecture seule'], 403);
        $c = (string)($corps['c'] ?? '');
        $id = (string)($corps['id'] ?? '');
        if (!in_array($c, $collections, true) || !preg_match('/^[A-Za-z0-9_.:@+~-]{1,120}$/', $id)) {
            sortie(['erreur' => 'chemin invalide'], 400);
        }
        if ($action === 'suppr') {
            $pdo->prepare('DELETE FROM planning_docs WHERE coll = ? AND id = ?')->execute([$c, $id]);
            sortie(['ok' => true]);
        }
        if (!isset($corps['d']) || !is_array($corps['d'])) sortie(['erreur' => 'données manquantes'], 400);
        $pdo->prepare('REPLACE INTO planning_docs (coll, id, data) VALUES (?, ?, ?)')
            ->execute([$c, $id, json_encode($corps['d'], JSON_UNESCAPED_UNICODE)]);
        sortie(['ok' => true]);

    case 'verif':
    case 'maj':
        if ($role !== 'modif') sortie(['erreur' => 'réservé à la modification'], 403);
        $depot = (string)($cfg['maj_depot'] ?? '');
        $locale = is_file(__DIR__ . '/version.txt') ? trim((string)file_get_contents(__DIR__ . '/version.txt')) : '?';
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $depot)) {
            sortie(['locale' => $locale, 'erreur' => 'dépôt de mise à jour non configuré dans config.php']);
        }
        $base = (string)($cfg['maj_base'] ?? ('https://raw.githubusercontent.com/' . $depot . '/main/'));
        $man = json_decode((string)telecharger($base . 'version.json?t=' . time()), true);
        if (!is_array($man) || empty($man['version'])) sortie(['locale' => $locale, 'erreur' => 'version en ligne illisible'], 502);
        if ($action === 'verif') sortie(['locale' => $locale, 'enligne' => $man['version'], 'notes' => $man['notes'] ?? '']);
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        $permis = ['index.html', 'api.php'];
        $nouveaux = [];
        foreach (($man['fichiers'] ?? []) as $f) {
            if (!in_array($f, $permis, true)) continue;
            $c = telecharger($base . $f . '?t=' . time());
            if ($c === null) sortie(['erreur' => 'téléchargement impossible : ' . $f], 502);
            if ($f === 'index.html' && strncmp($c, '<!DOCTYPE html>', 15) !== 0) sortie(['erreur' => 'index.html invalide'], 502);
            if ($f === 'api.php' && (strncmp($c, '<?php', 5) !== 0 || strpos($c, "case 'maj'") === false)) sortie(['erreur' => 'api.php invalide'], 502);
            $nouveaux[$f] = $c;
        }
        foreach ($nouveaux as $f => $c) {
            $cible = __DIR__ . '/' . $f;
            if (file_put_contents($cible . '.nouveau', $c) === false) sortie(['erreur' => 'écriture impossible : ' . $f], 500);
            if (is_file($cible)) @copy($cible, $cible . '.ancien');
            if (!@rename($cible . '.nouveau', $cible)) sortie(['erreur' => 'remplacement impossible : ' . $f], 500);
        }
        file_put_contents(__DIR__ . '/version.txt', (string)$man['version']);
        sortie(['ok' => true, 'version' => $man['version'], 'fichiers' => array_keys($nouveaux)]);
    case 'sauvegarde':
        // Téléchargement de toutes les données (sauvegarde manuelle).
        header('Content-Disposition: attachment; filename="planning_sauvegarde_' . date('Y-m-d') . '.json"');
        $res = [];
        foreach ($pdo->query('SELECT coll, id, data FROM planning_docs') as $r) {
            $res[] = ['c' => $r['coll'], 'id' => $r['id'], 'd' => json_decode($r['data'], true)];
        }
        sortie($res);
}
sortie(['erreur' => 'action inconnue'], 404);
