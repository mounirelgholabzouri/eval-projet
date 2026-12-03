<?php
/**
 * Liaison avec le simulateur externe.
 * Jeton = base64url(payload JSON) . "." . base64url(HMAC-SHA256), clé config.simulateur_secret.
 * payload : sid (stagiaire), gid (groupe), nom, exp (timestamp).
 */
require_once __DIR__ . '/functions.php';

const SIMULATEUR_TOKEN_DUREE = 4 * 3600;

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
    $payload = _b64u(json_encode([
        'sid' => (int)$stagiaire['id'],
        'gid' => (int)$stagiaire['groupe_id'],
        'nom' => trim($stagiaire['prenom'] . ' ' . $stagiaire['nom']),
        'exp' => time() + SIMULATEUR_TOKEN_DUREE,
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
    $st = $pdo->prepare("INSERT INTO simulateur_resultats
        (stagiaire_id, groupe_id, exercice, score, total, duree_sec, details_json, ip)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([
        (int)$payload['sid'],
        !empty($payload['gid']) ? (int)$payload['gid'] : null,
        mb_substr(trim((string)($d['exercice'] ?? '')), 0, 150),
        (float)($d['score'] ?? 0),
        (float)($d['total'] ?? 0),
        isset($d['duree_sec']) ? (int)$d['duree_sec'] : null,
        isset($d['details']) ? json_encode($d['details'], JSON_UNESCAPED_UNICODE) : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
    return (int)$pdo->lastInsertId();
}
