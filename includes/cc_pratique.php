<?php
/**
 * Grilles CC pratique (cc_pratique_notes) : constantes et helpers partagés
 * (admin/gestion_impression.php, admin/simulateur.php).
 */
require_once __DIR__ . '/functions.php';

const CC_CELLS = ['p1q1','p1q2','p2q1','p2q2','p3q1','p3q2','p4'];
const CC_MAX   = ['p1q1'=>2.5,'p1q2'=>2.5,'p2q1'=>2.5,'p2q2'=>2.5,'p3q1'=>2.5,'p3q2'=>2.5,'p4'=>5.0];
const STEP     = 0.5;
function distribuer(float $total): array {
    $unit = (int)round($total / STEP);
    $maxU = array_map(fn($m) => (int)round($m / STEP), CC_MAX);
    $order = CC_CELLS; shuffle($order);
    $res = array_fill_keys(CC_CELLS, 0.0); $rem = $unit; $n = count($order);
    for ($i = 0; $i < $n; $i++) {
        $c = $order[$i];
        if ($i === $n - 1) { $val = max(0, min($rem, $maxU[$c])); }
        else {
            $fut = 0; foreach (array_slice($order, $i+1) as $x) $fut += $maxU[$x];
            $val = mt_rand(max(0, $rem-$fut), min($maxU[$c], $rem));
        }
        $res[$c] = round($val * STEP, 2); $rem -= $val;
    }
    if ($rem) $res['p4'] = round(min(5.0, max(0.0, $res['p4'] + $rem * STEP)), 2);
    return $res;
}
function snapNote(float $n): float { return max(0.0, min(20.0, round($n * 2) / 2)); }
const CATEG_SQL = [
    'cc_pratique'  => "e.type = 'cc' AND e.mode = 'pratique'",
    'cc_theorique' => "e.type = 'cc' AND e.mode = 'theorique'",
    'efm'          => "e.type = 'efm'",
];
function findEvalCC(PDO $pdo, int $mid, int $gid, int $num): ?int {
    $s = $pdo->prepare("SELECT e.id FROM evaluations e WHERE e.module_id=? AND " . CATEG_SQL['cc_pratique'] . " AND e.numero=? AND JSON_UNQUOTE(JSON_EXTRACT(e.meta_json,'$.groupe_id'))=? LIMIT 1");
    $s->execute([$mid, $num, (string)$gid]);
    $id = $s->fetchColumn();
    return $id ? (int)$id : null;
}
function getOrCreateEvalCC(PDO $pdo, int $mid, int $gid, int $num): int {
    return findEvalCC($pdo, $mid, $gid, $num) ?? creerEvaluation([
        'module_id' => $mid, 'type' => 'cc', 'mode' => 'pratique', 'numero' => $num,
        'duree_minutes' => 60, 'note_max' => 20, 'actif' => true,
        'meta' => ['numero' => $num, 'groupe_id' => $gid],
    ]);
}
