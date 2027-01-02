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

// Mail au responsable quand un agent fait une demande (si 'mail_admin' est rempli dans config.php).
function prevenir(array $cfg, array $d): bool {
    $dest = trim((string)($cfg['mail_admin'] ?? ''));
    if ($dest === '' || !filter_var($dest, FILTER_VALIDATE_EMAIL)) return false;
    $exp = trim((string)($cfg['mail_expediteur'] ?? ''));
    if ($exp === '' || !filter_var($exp, FILTER_VALIDATE_EMAIL)) $exp = 'planning@' . preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $fr = fn($x) => implode('/', array_reverse(explode('-', $x)));
    $quoi = ($d['type'] ?? '') === 'horaire'
        ? 'changement d\'horaire le ' . $fr($d['du']) . ' : ' . $d['debut'] . '–' . $d['fin']
        : 'absence ' . ($d['du'] === $d['au'] ? 'le ' . $fr($d['du']) : 'du ' . $fr($d['du']) . ' au ' . $fr($d['au']));
    $lien = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/#demandes';
    $sujet = 'Planning : demande de ' . $d['agent'] . ' (' . $quoi . ')';
    $corps = "Bonjour,\n\n" . $d['agent'] . " demande un " . $quoi . ".\n"
        . (($d['motif'] ?? '') !== '' ? "Motif : " . $d['motif'] . "\n" : '')
        . "\nPour valider ou refuser : " . $lien . "\n\n-- Planning du service technique\n";
    $entetes = 'From: Planning technique <' . $exp . ">\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    return @mail($dest, mb_encode_mimeheader($sujet, 'UTF-8'), $corps, $entetes, '-f' . $exp);
}

function consoFichier(array $cfg): ?string {
    $chemins = array_filter([
        (string)($cfg['conso_sqlite'] ?? ''),
        dirname(__DIR__) . '/public_html/conso/data/releves.sqlite',
        dirname(__DIR__) . '/conso/data/releves.sqlite',
        __DIR__ . '/../conso/data/releves.sqlite',
    ]);
    foreach ($chemins as $c) { if (is_file($c)) return $c; }
    return null;
}

function prevenirSignal(array $cfg, array $d): bool {
    $dest = trim((string)($cfg['mail_admin'] ?? ''));
    if ($dest === '' || !filter_var($dest, FILTER_VALIDATE_EMAIL)) return false;
    $exp = trim((string)($cfg['mail_expediteur'] ?? ''));
    if ($exp === '' || !filter_var($exp, FILTER_VALIDATE_EMAIL)) $exp = 'planning@' . preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $lien = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/#signal';
    $sujet = ($d['urgent'] ? 'URGENT - ' : '') . 'Signalement technique : ' . ($d['lieu'] !== '' ? $d['lieu'] : 'problème') . ' (' . $d['qui'] . ')';
    $corps = "Bonjour,\n\n" . $d['qui'] . " signale un problème technique" . ($d['urgent'] ? " URGENT" : "") . ".\n\n"
        . "Date : " . implode('/', array_reverse(explode('-', $d['date']))) . "\n"
        . ($d['lieu'] !== '' ? "Lieu / équipement : " . $d['lieu'] . "\n" : '')
        . "Depuis : " . $d['depuis'] . "\n\n" . $d['detail'] . "\n\nPour le suivre : " . $lien . "\n\n-- Planning du service technique\n";
    $entetes = 'From: Planning technique <' . $exp . ">\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    return @mail($dest, mb_encode_mimeheader($sujet, 'UTF-8'), $corps, $entetes, '-f' . $exp);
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS planning_comptes (
        agent VARCHAR(80) NOT NULL PRIMARY KEY,
        hash VARCHAR(255) NOT NULL
    ) DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    sortie(['erreur' => 'base de données injoignable'], 500);
}

$action = $_GET['a'] ?? '';
$methode = $_SERVER['REQUEST_METHOD'];
$role = $_SESSION['role'] ?? null;
$moi = $_SESSION['agent'] ?? null;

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
        sortie(['role' => $role, 'agent' => $moi]);

    case 'login':
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        $mdp = (string)($corps['mdp'] ?? '');
        $nouveau = null;
        if ($cfg['mdp_modification'] !== '' && hash_equals((string)$cfg['mdp_modification'], $mdp)) $nouveau = 'modif';
        elseif ($cfg['mdp_lecture'] !== '' && hash_equals((string)$cfg['mdp_lecture'], $mdp)) $nouveau = 'lecture';
        $agent = null;
        if (!$nouveau && $mdp !== '') {
            foreach ($pdo->query('SELECT agent, hash FROM planning_comptes') as $c) {
                if (password_verify($mdp, $c['hash'])) {
                    // les comptes « mns:Nom » sont ceux des maîtres-nageurs (onglet Signalements seulement)
                    if (strncmp($c['agent'], 'mns:', 4) === 0) { $nouveau = 'mns'; $agent = substr($c['agent'], 4); }
                    // les comptes « dir:Nom » sont ceux de la direction (lecture seule : tableau de bord, horaires, semaine, travaux)
                    elseif (strncmp($c['agent'], 'dir:', 4) === 0) { $nouveau = 'direction'; $agent = substr($c['agent'], 4); }
                    else { $nouveau = 'agent'; $agent = $c['agent']; }
                    break;
                }
            }
        }
        if (!$nouveau) { sleep(1); sortie(['erreur' => 'mot de passe'], 403); }
        session_regenerate_id(true);
        $_SESSION['role'] = $nouveau;
        $_SESSION['agent'] = $agent;
        sortie(['role' => $nouveau, 'agent' => $agent]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        sortie(['ok' => true]);
}

if (!$role) sortie(['erreur' => 'non connecté'], 401);

$collections = ['config', 'taches', 'absences', 'prog', 'days', 'type', 'demandes', 'travaux', 'signalements', 'vus'];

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
            $d = json_decode($r['data'], true);
            // un agent ne voit que ses propres demandes de congés
            if ($r['coll'] === 'demandes' && $role === 'agent' && (($d['agent'] ?? '') !== $moi)) continue;
            // un MNS ne reçoit que les signalements
            // « vus » : ce que chaque agent a déjà vu de son planning ; un agent ne reçoit que le sien
            if ($r['coll'] === 'vus' && ($role !== 'agent' || $r['id'] !== 'v_' . md5((string)$moi))) continue;
            if ($role === 'direction' && in_array($r['coll'], ['demandes', 'vus'], true)) continue;
            if ($role === 'mns' && $r['coll'] === 'config') { $res[] = ['c' => 'config', 'id' => $r['id'], 'd' => ['mns' => $d['mns'] ?? []]]; continue; }
            if ($role === 'mns' && $r['coll'] !== 'signalements') continue;
            $res[] = ['c' => $r['coll'], 'id' => $r['id'], 'd' => $d];
        }
        sortie(['docs' => $res]);

    case 'demande':
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        if ($role !== 'agent' || !$moi) sortie(['erreur' => 'réservé aux agents'], 403);
        $du = (string)($corps['du'] ?? ''); $au = (string)($corps['au'] ?? $du);
        $ok = fn($x) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $x);
        if (!$ok($du) || !$ok($au) || $au < $du) sortie(['erreur' => 'dates invalides'], 400);
        $id = 'd' . date('YmdHis') . bin2hex(random_bytes(3));
        $doc = ['agent' => $moi, 'du' => $du, 'au' => $au, 'motif' => mb_substr((string)($corps['motif'] ?? ''), 0, 200),
                'statut' => 'attente', 'cree' => date('Y-m-d H:i'), 'type' => 'conge'];
        if (($corps['type'] ?? '') === 'horaire') {
            $h = fn($x) => (bool)preg_match('/^\d{1,2}:\d{2}$/', (string)$x);
            $deb = (string)($corps['debut'] ?? ''); $fin = (string)($corps['fin'] ?? '');
            if (!$h($deb) || !$h($fin) || strcmp(str_pad($fin, 5, '0', STR_PAD_LEFT), str_pad($deb, 5, '0', STR_PAD_LEFT)) <= 0) sortie(['erreur' => 'horaire invalide'], 400);
            $doc['type'] = 'horaire'; $doc['debut'] = $deb; $doc['fin'] = $fin;
        }
        $pdo->prepare('INSERT INTO planning_docs (coll, id, data) VALUES (?, ?, ?)')->execute(['demandes', $id, json_encode($doc, JSON_UNESCAPED_UNICODE)]);
        $mail = prevenir($cfg, $doc);
        sortie(['ok' => true, 'id' => $id, 'mail' => $mail]);

    case 'vu':
        // l'agent confirme avoir vu son planning (on garde l'empreinte de ses 6 prochaines semaines)
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        if ($role !== 'agent' || !$moi) sortie(['erreur' => 'non autorisé'], 403);
        $sig = $corps['sig'] ?? null;
        if (!is_array($sig) || count($sig) > 120) sortie(['erreur' => 'données'], 400);
        $propre = [];
        foreach ($sig as $k => $v) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$k)) $propre[$k] = mb_substr((string)$v, 0, 120); }
        $doc = ['agent' => (string)$moi, 'sig' => $propre, 'le' => date('Y-m-d H:i')];
        $pdo->prepare('REPLACE INTO planning_docs (coll, id, data) VALUES (?, ?, ?)')->execute(['vus', 'v_' . md5((string)$moi), json_encode($doc, JSON_UNESCAPED_UNICODE)]);
        sortie(['ok' => true]);

    case 'signal':
        // signalement d'un problème technique (MNS, techniciens ou responsable)
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        if (!in_array($role, ['mns', 'agent', 'modif'], true)) sortie(['erreur' => 'non autorisé'], 403);
        $date = (string)($corps['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
        $detail = trim(mb_substr((string)($corps['detail'] ?? ''), 0, 2000));
        $qui = trim(mb_substr((string)($corps['qui'] ?? ''), 0, 60));
        if ($detail === '' || $qui === '') sortie(['erreur' => 'nom et détail obligatoires'], 400);
        $doc = ['date' => $date, 'qui' => $qui, 'lieu' => trim(mb_substr((string)($corps['lieu'] ?? ''), 0, 120)),
                'depuis' => mb_substr((string)($corps['depuis'] ?? ''), 0, 60), 'urgent' => !empty($corps['urgent']),
                'detail' => $detail, 'cree' => date('Y-m-d H:i'), 'par' => ($role === 'modif' ? 'responsable' : (string)$moi)];
        $id = 'g' . date('YmdHis') . bin2hex(random_bytes(3));
        $pdo->prepare('INSERT INTO planning_docs (coll, id, data) VALUES (?, ?, ?)')->execute(['signalements', $id, json_encode($doc, JSON_UNESCAPED_UNICODE)]);
        $mail = $role === 'modif' ? false : prevenirSignal($cfg, $doc);
        sortie(['ok' => true, 'id' => $id, 'mail' => $mail]);

    case 'demande_suppr':
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        if ($role !== 'agent' || !$moi) sortie(['erreur' => 'réservé aux agents'], 403);
        $q = $pdo->prepare("SELECT data FROM planning_docs WHERE coll = 'demandes' AND id = ?");
        $q->execute([(string)($corps['id'] ?? '')]);
        $d = json_decode((string)$q->fetchColumn(), true);
        if (!$d || ($d['agent'] ?? '') !== $moi || ($d['statut'] ?? '') !== 'attente') sortie(['erreur' => 'demande non modifiable'], 403);
        $pdo->prepare("DELETE FROM planning_docs WHERE coll = 'demandes' AND id = ?")->execute([(string)$corps['id']]);
        sortie(['ok' => true]);

    case 'comptes':
        if ($role !== 'modif') sortie(['erreur' => 'réservé à la modification'], 403);
        sortie(['agents' => $pdo->query('SELECT agent FROM planning_comptes')->fetchAll(PDO::FETCH_COLUMN)]);

    case 'compte':
        if ($methode !== 'POST') sortie(['erreur' => 'méthode'], 405);
        if ($role !== 'modif') sortie(['erreur' => 'réservé à la modification'], 403);
        $agent = trim((string)($corps['agent'] ?? ''));
        $mdp = (string)($corps['mdp'] ?? '');
        if ($agent === '' || mb_strlen($agent) > 80) sortie(['erreur' => 'agent invalide'], 400);
        if ($mdp === '') {
            $pdo->prepare('DELETE FROM planning_comptes WHERE agent = ?')->execute([$agent]);
            sortie(['ok' => true]);
        }
        if (mb_strlen($mdp) < 6) sortie(['erreur' => 'mot de passe trop court (6 caractères minimum)'], 400);
        if (hash_equals((string)$cfg['mdp_modification'], $mdp) || hash_equals((string)$cfg['mdp_lecture'], $mdp)) sortie(['erreur' => 'mot de passe déjà utilisé'], 400);
        foreach ($pdo->query('SELECT agent, hash FROM planning_comptes') as $c) {
            if ($c['agent'] !== $agent && password_verify($mdp, $c['hash'])) sortie(['erreur' => 'mot de passe déjà utilisé par un autre agent'], 400);
        }
        $pdo->prepare('REPLACE INTO planning_comptes (agent, hash) VALUES (?, ?)')->execute([$agent, password_hash($mdp, PASSWORD_DEFAULT)]);
        sortie(['ok' => true]);

    case 'bord':
        // Tableau de bord : tous les relevés de conso, ses paramètres et ses prix (lecture seule, jamais d'écriture dans conso)
        if (!in_array($role, ['modif', 'lecture', 'direction'], true)) sortie(['erreur' => 'non autorisé'], 403);
        $fichier = consoFichier($cfg);
        if (!$fichier) sortie(['erreur' => 'relevés introuvables']);
        try {
            $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
            if (defined('PDO::SQLITE_ATTR_OPEN_FLAGS')) $opt[constant('PDO::SQLITE_ATTR_OPEN_FLAGS')] = constant('PDO::SQLITE_OPEN_READONLY');
            $s = new PDO('sqlite:' . $fichier, null, null, $opt);
            $rows = $s->query('SELECT * FROM r ORDER BY d')->fetchAll(PDO::FETCH_ASSOC);
            $par = [];
            foreach ($s->query('SELECT k, v FROM params') as $x) $par[$x['k']] = $x['v'];
            $prix = [];
            try { $prix = $s->query("SELECT k, d, prix FROM prix_hist WHERE k NOT LIKE 'e:%' ORDER BY k, d, id")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
            sortie(['releves' => $rows, 'params' => $par, 'prix' => $prix, 'maj' => date('Y-m-d H:i')]);
        } catch (Throwable $e) {
            sortie(['erreur' => 'lecture des relevés impossible'], 500);
        }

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
        // la direction ne peut changer que les horaires du planning type : le reste de la configuration est conservé tel quel
        if ($role === 'direction' && $action === 'ecrire' && ($corps['c'] ?? '') === 'config' && ($corps['id'] ?? '') === 'main'
            && isset($corps['d']['horaires']) && is_array($corps['d']['horaires'])) {
            $st = $pdo->prepare('SELECT data FROM planning_docs WHERE coll = ? AND id = ?');
            $st->execute(['config', 'main']);
            $actuel = json_decode((string)$st->fetchColumn(), true);
            if (!is_array($actuel)) sortie(['erreur' => 'configuration absente'], 400);
            $actuel['horaires'] = $corps['d']['horaires'];
            $pdo->prepare('REPLACE INTO planning_docs (coll, id, data) VALUES (?, ?, ?)')
                ->execute(['config', 'main', json_encode($actuel, JSON_UNESCAPED_UNICODE)]);
            sortie(['ok' => true]);
        }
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
