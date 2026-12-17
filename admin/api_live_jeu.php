<?php
// Écran formateur d'une partie en direct : état et actions.
require_once __DIR__ . '/../includes/admin_auth.php';   // vérifie le CSRF sur les POST
require_once __DIR__ . '/../includes/live.php';
$hote = currentAdminId();
session_write_close();                                   // interrogé chaque seconde : pas de verrou de session
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = $_POST['action'] ?? '';
$res = livePartie((string)($_REQUEST['pin'] ?? ''), function (&$g) use ($hote, $action) {
    if ($g['hote'] !== $hote) return null;
    // « attendu » évite qu'un double-clic saute une étape
    if ($action === 'suivant' && ($_POST['attendu'] ?? '') === $g['phase'] . ':' . $g['q']) liveSuivant($g);
    if ($action === 'exclure' && $g['phase'] === 'salon') {
        foreach ($g['joueurs'] as $jeton => $j) if ($j['nom'] === ($_POST['nom'] ?? '')) unset($g['joueurs'][$jeton]);
    }
    if ($action === 'fermer') { $g = false; return ['ferme' => true]; }
    return liveVueHote($g) + ['q' => $g['q']];
});

echo json_encode($res ?? ['erreur' => 'Partie introuvable.'], JSON_UNESCAPED_UNICODE);
