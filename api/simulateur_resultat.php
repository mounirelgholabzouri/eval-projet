<?php
/**
 * Réception d'un résultat du simulateur.
 * POST JSON : { "token": "...", "exercice": "...", "score": 14, "total": 20, "duree_sec": 600, "details": {...} }
 * Réponse   : { "ok": true, "id": 12 } ou { "ok": false, "erreur": "..." }
 */
require_once __DIR__ . '/../includes/simulateur.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function repondre(int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') repondre(405, ['ok' => false, 'erreur' => 'POST attendu']);

$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)) $d = $_POST;

$payload = simuVerifierToken((string)($d['token'] ?? ''));
if (!$payload) repondre(401, ['ok' => false, 'erreur' => 'Jeton invalide ou expiré']);
if (!getStagiaire((int)$payload['sid'])) repondre(404, ['ok' => false, 'erreur' => 'Stagiaire inconnu']);

if (!isset($d['score']) || !is_numeric($d['score'])) repondre(422, ['ok' => false, 'erreur' => 'score manquant']);
$score = (float)$d['score'];
$total = is_numeric($d['total'] ?? null) ? (float)$d['total'] : 20;
if ($score < 0 || $total <= 0 || $score > $total) repondre(422, ['ok' => false, 'erreur' => 'score/total incohérents']);
$d['total'] = $total;

try {
    $id = simuEnregistrerResultat($payload, $d);
} catch (Throwable $e) {
    repondre(500, ['ok' => false, 'erreur' => 'Erreur enregistrement']);
}
repondre(200, ['ok' => true, 'id' => $id]);
