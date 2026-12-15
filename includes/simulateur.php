<?php
/**
 * Liaison avec le simulateur externe.
 * Jeton = base64url(payload JSON) . "." . base64url(HMAC-SHA256), clé config.simulateur_secret.
 * payload : sid (stagiaire), gid (groupe), nom, exp (timestamp).
 */
require_once __DIR__ . '/functions.php';

const SIMULATEUR_TOKEN_DUREE = 4 * 3600;

/** Labs connus : clé envoyée par le simulateur => libellé + fichier où lire la liste des exercices. */
const SIMULATEUR_LABS = [
    'openstack-lab' => ['label' => 'OpenStack (M203)', 'chemin' => 'openstack/', 'fichier' => 'C:/laragon/www/openstack-lab/index.html'],
    'azure-lab'     => ['label' => 'Azure (M204)',     'chemin' => 'azure/',     'fichier' => 'C:/laragon/www/azure-lab/index.html'],
];
const SIMULATEUR_NIVEAUX = [1 => 'Fondamentaux', 2 => 'Intermédiaire', 3 => 'Avancé', 4 => 'Diagnostic'];

/** Catalogue lu dans les pages des labs : [lab => [id => ['lvl'=>n, 'title'=>...]]] (ordre du lab). */
function simuCatalogue(): array {
    static $cat = null;
    if ($cat !== null) return $cat;
    $cat = [];
    foreach (SIMULATEUR_LABS as $lab => $l) {
        $cat[$lab] = [];
        $html = is_file($l['fichier']) ? file_get_contents($l['fichier']) : '';
        if (preg_match_all('/\{id:"([\w-]+)",lvl:(\d+),title:"((?:[^"\\\\]|\\\\.)*)"/u', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $cat[$lab][$x[1]] = ['lvl' => (int)$x[2], 'title' => stripcslashes($x[3])];
        }
    }
    return $cat;
}

/** Exercices activés pour un groupe : [lab => [ids]] (vide = aucun réglage → tout est ouvert). */
function simuActivationsGroupe(int $groupeId): array {
    $st = getDB()->prepare("SELECT lab, exercice_id FROM simulateur_activations WHERE groupe_id = ?");
    $st->execute([$groupeId]);
    $r = [];
    foreach ($st->fetchAll() as $a) $r[$a['lab']][] = $a['exercice_id'];
    return $r;
}

function simuSetActivationsGroupe(int $groupeId, array $parLab): void {
    $pdo = getDB();
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM simulateur_activations WHERE groupe_id = ?")->execute([$groupeId]);
    $ins = $pdo->prepare("INSERT IGNORE INTO simulateur_activations (groupe_id, lab, exercice_id) VALUES (?, ?, ?)");
    $cat = simuCatalogue();
    foreach ($parLab as $lab => $ids) {
        foreach ((array)$ids as $id) {
            if (isset($cat[$lab][$id])) $ins->execute([$groupeId, $lab, $id]);
        }
    }
    $pdo->commit();
}

/**
 * Notes d'un groupe : meilleur score de chaque stagiaire sur chaque exercice activé (non fait = 0),
 * note /20 = moyenne des scores /100 ramenée sur 20, au demi-point.
 * Retour : ['exos' => [[lab,id,title]], 'lignes' => [stagiaire + scores[lab|id] + note]]
 */
function simuNotesGroupe(int $groupeId, ?int $ccId = null): array {
    $pdo = getDB();
    $act = $ccId ? simuExercicesCC($ccId) : simuActivationsGroupe($groupeId);
    $cat = simuCatalogue();
    $exos = [];
    foreach ($act as $lab => $ids) foreach ($cat[$lab] ?? [] as $id => $e) {
        if (in_array($id, $ids, true)) $exos[] = ['lab' => $lab, 'id' => $id, 'title' => $e['title']];
    }
    $st = $pdo->prepare("SELECT id, nom, prenom FROM stagiaires WHERE groupe_id = ? ORDER BY numero_classe IS NULL, numero_classe, nom, prenom");
    $st->execute([$groupeId]);
    $stag = $st->fetchAll();
    $best = [];
    $sb = $pdo->prepare("SELECT r.stagiaire_id, r.lab, r.exercice_id, MAX(r.score / r.total * 100) AS pct
                         FROM simulateur_resultats r JOIN stagiaires s ON s.id = r.stagiaire_id
                         WHERE s.groupe_id = ? AND r.lab IS NOT NULL AND r.total > 0
                           AND " . ($ccId ? "r.cc_id = " . (int)$ccId : "1=1") . "
                         GROUP BY r.stagiaire_id, r.lab, r.exercice_id");
    $sb->execute([$groupeId]);
    foreach ($sb->fetchAll() as $b) $best[$b['stagiaire_id']][$b['lab'] . '|' . $b['exercice_id']] = (float)$b['pct'];
    $lignes = [];
    foreach ($stag as $s) {
        $scores = []; $somme = 0; $nbFaits = 0;
        foreach ($exos as $e) {
            $k = $e['lab'] . '|' . $e['id'];
            $v = $best[$s['id']][$k] ?? null;
            $scores[$k] = $v;
            $somme += $v ?? 0;
            if ($v !== null) $nbFaits++;
        }
        $note = $exos ? round($somme / count($exos) / 100 * 20 * 2) / 2 : null;
        $lignes[] = $s + ['scores' => $scores, 'nb_faits' => $nbFaits, 'note' => $note];
    }
    return ['exos' => $exos, 'lignes' => $lignes];
}

// ── CC simulateur : créneau daté + exercices propres ──────────
function simuExercicesCC(int $ccId): array {
    $st = getDB()->prepare("SELECT lab, exercice_id FROM simulateur_cc_exercices WHERE cc_id = ?");
    $st->execute([$ccId]);
    $r = [];
    foreach ($st->fetchAll() as $a) $r[$a['lab']][] = $a['exercice_id'];
    return $r;
}

function simuGetCC(int $ccId): ?array {
    $st = getDB()->prepare("SELECT * FROM simulateur_cc WHERE id = ?");
    $st->execute([$ccId]);
    return $st->fetch() ?: null;
}

/** Condition SQL « CC ouvert maintenant » (alias c), marge en minutes après la fin. */
function _simuSqlCCOuvert(int $margeMin = 0): string {
    return "c.actif = 1 AND (c.debut IS NULL OR c.debut <= NOW())
            AND (c.fin IS NULL OR c.fin + INTERVAL $margeMin MINUTE >= NOW())";
}

/** Tous les CC (groupe = 0) ou ceux visibles par un groupe (les siens + « tous les groupes »). */
function simuListeCC(int $groupeId = 0): array {
    $sql = "SELECT c.*, g.nom AS groupe_nom,
                   (SELECT COUNT(*) FROM simulateur_cc_exercices x WHERE x.cc_id = c.id) AS nb_exos,
                   (SELECT COUNT(DISTINCT r.stagiaire_id) FROM simulateur_resultats r WHERE r.cc_id = c.id) AS nb_stag
            FROM simulateur_cc c LEFT JOIN groupes g ON g.id = c.groupe_id";
    $params = [];
    if ($groupeId) { $sql .= " WHERE c.groupe_id IS NULL OR c.groupe_id = ?"; $params[] = $groupeId; }
    $st = getDB()->prepare($sql . " ORDER BY c.actif DESC, COALESCE(c.debut, c.created_at) DESC");
    $st->execute($params);
    return $st->fetchAll();
}

/** CC ouvert pour le groupe (actif, dans ses dates, pour ce groupe ou tous), sinon null. */
function simuCCEnCours(int $groupeId): ?array {
    $st = getDB()->prepare("SELECT c.* FROM simulateur_cc c
        WHERE (c.groupe_id IS NULL OR c.groupe_id = ?) AND " . _simuSqlCCOuvert() . "
        ORDER BY c.groupe_id IS NULL, COALESCE(c.debut, c.created_at) DESC LIMIT 1");
    $st->execute([$groupeId]);
    return $st->fetch() ?: null;
}

/** Crée ou modifie un CC ; renvoie son id. $groupeId null = tous les groupes, dates null = sans limite. */
function simuEnregistrerCC(?int $ccId, ?int $groupeId, string $titre, ?string $debut, ?string $fin, array $parLab, bool $actif = true): int {
    $pdo = getDB();
    $pdo->beginTransaction();
    if ($ccId) {
        $pdo->prepare("UPDATE simulateur_cc SET groupe_id = ?, titre = ?, actif = ?, debut = ?, fin = ? WHERE id = ?")
            ->execute([$groupeId, $titre, (int)$actif, $debut, $fin, $ccId]);
        $pdo->prepare("DELETE FROM simulateur_cc_exercices WHERE cc_id = ?")->execute([$ccId]);
    } else {
        $pdo->prepare("INSERT INTO simulateur_cc (groupe_id, titre, actif, debut, fin) VALUES (?, ?, ?, ?, ?)")
            ->execute([$groupeId, $titre, (int)$actif, $debut, $fin]);
        $ccId = (int)$pdo->lastInsertId();
    }
    $ins = $pdo->prepare("INSERT IGNORE INTO simulateur_cc_exercices (cc_id, lab, exercice_id) VALUES (?, ?, ?)");
    $cat = simuCatalogue();
    foreach ($parLab as $lab => $ids) foreach ((array)$ids as $id) {
        if (isset($cat[$lab][$id])) $ins->execute([$ccId, $lab, $id]);
    }
    $pdo->commit();
    return $ccId;
}
/** Lien direct vers un exercice du lab (aperçu formateur, sans jeton : rien n'est noté). */
function simuLienExercice(string $lab, string $exerciceId): string {
    $base = preg_replace('#^(https?://[^/]+).*#', '$1/', simuConfig('simulateur_url', 'http://simulateur.test/'));
    return $base . (SIMULATEUR_LABS[$lab]['chemin'] ?? '') . '#ex=' . rawurlencode($exerciceId);
}

function simuConfig(string $cle, string $defaut = ''): string {
    $st = getDB()->prepare("SELECT valeur FROM config WHERE cle = ? LIMIT 1");
    $st->execute([$cle]);
    $v = $st->fetchColumn();
    return $v === false ? $defaut : (string)$v;
}

function _b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function _b64uDecode(string $s): string|false { return base64_decode(strtr($s, '-_', '+/'), true); }

function simuCreerToken(array $stagiaire): string {
    $secret = simuConfig('simulateur_secret');
    if ($secret === '') throw new RuntimeException('simulateur_secret absent : lancer db/migrations/simulateur.php');
    $cc = simuCCEnCours((int)$stagiaire['groupe_id']);
    $payload = _b64u(json_encode([
        'sid' => (int)$stagiaire['id'],
        'gid' => (int)$stagiaire['groupe_id'],
        'nom' => trim($stagiaire['prenom'] . ' ' . $stagiaire['nom']),
        'exp' => time() + SIMULATEUR_TOKEN_DUREE,
        'ex'  => (object)($cc ? simuExercicesCC((int)$cc['id']) : simuActivationsGroupe((int)$stagiaire['groupe_id'])),
        'cc'  => $cc ? (int)$cc['id'] : null,
    ], JSON_UNESCAPED_UNICODE));
    return $payload . '.' . _b64u(hash_hmac('sha256', $payload, $secret, true));
}

/** Renvoie le payload si le jeton est valide et non expiré, sinon null. */
function simuVerifierToken(string $token): ?array {
    $secret = simuConfig('simulateur_secret');
    $parts = explode('.', $token);
    if ($secret === '' || count($parts) !== 2) return null;
    $attendu = _b64u(hash_hmac('sha256', $parts[0], $secret, true));
    if (!hash_equals($attendu, $parts[1])) return null;
    $json = _b64uDecode($parts[0]);
    $p = $json === false ? null : json_decode($json, true);
    if (!is_array($p) || empty($p['sid']) || (int)($p['exp'] ?? 0) < time()) return null;
    return $p;
}

function simuEnregistrerResultat(array $payload, array $d): int {
    $pdo = getDB();
    $ccId = null;
    if (!empty($payload['cc'])) {
        $st = $pdo->prepare("SELECT c.id FROM simulateur_cc c JOIN simulateur_cc_exercices x ON x.cc_id = c.id
                               WHERE c.id = ? AND " . _simuSqlCCOuvert(2) . " AND x.lab = ? AND x.exercice_id = ?");
        $st->execute([(int)$payload['cc'], (string)($d['lab'] ?? ''), (string)($d['exercice_id'] ?? '')]);
        $ccId = $st->fetchColumn() ?: null;
    }
    $st = $pdo->prepare("INSERT INTO simulateur_resultats
        (stagiaire_id, groupe_id, cc_id, lab, exercice_id, exercice, score, total, duree_sec, details_json, ip)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([
        (int)$payload['sid'],
        !empty($payload['gid']) ? (int)$payload['gid'] : null,
        $ccId,
        isset(SIMULATEUR_LABS[$d['lab'] ?? '']) ? $d['lab'] : null,
        preg_match('/^[\w-]{1,60}$/', (string)($d['exercice_id'] ?? '')) ? $d['exercice_id'] : null,
        mb_substr(trim((string)($d['exercice'] ?? '')), 0, 150),
        (float)($d['score'] ?? 0),
        (float)($d['total'] ?? 0),
        isset($d['duree_sec']) ? (int)$d['duree_sec'] : null,
        isset($d['details']) ? json_encode($d['details'], JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
    return (int)$pdo->lastInsertId();
}
