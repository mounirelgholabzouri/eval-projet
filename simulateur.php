<?php
// Lance le simulateur externe avec un jeton signé identifiant le stagiaire connecté.
require_once __DIR__ . '/includes/functions.php';
session_name(SESSION_EVAL_NAME ?? 'eval_stagiaire');
session_start();
require_once __DIR__ . '/includes/simulateur.php';

if (empty($_SESSION['stagiaire_id'])) redirect('login_stagiaire.php');
$stag = getStagiaire((int)$_SESSION['stagiaire_id']);
if (!$stag) redirect('logout_stagiaire.php');

$url = simuConfig('simulateur_url', 'http://simulateur.test/');
$url .= (str_contains($url, '?') ? '&' : '?') . http_build_query([
    'token' => simuCreerToken($stag),
    'api'   => (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
               . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\')
               . '/api/simulateur_resultat.php',
]);
redirect($url);
