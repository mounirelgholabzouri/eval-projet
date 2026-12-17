<?php
// Participant d'un quiz en direct : rejoindre, suivre, répondre.
// Sans session ni compte : le participant est identifié par un jeton propre à la partie.
require_once __DIR__ . '/../includes/live.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$action = $_POST['action'] ?? '';
$jeton  = (string)($_POST['jeton'] ?? '');

$res = livePartie((string)($_POST['pin'] ?? ''), function (&$g) use ($action, $jeton) {
    if ($action === 'rejoindre') return liveRejoindre($g, (string)($_POST['pseudo'] ?? ''));
    if ($action === 'repondre') liveRepondre($g, $jeton, (int)($_POST['numero'] ?? -1), (array)($_POST['choix'] ?? []));
    return liveVueJoueur($g, $jeton) ?? ['erreur' => 'Vous ne faites plus partie de ce quiz.', 'sorti' => true];
});

echo json_encode($res ?? ['erreur' => 'Aucune partie avec ce code PIN.', 'sorti' => true], JSON_UNESCAPED_UNICODE);
