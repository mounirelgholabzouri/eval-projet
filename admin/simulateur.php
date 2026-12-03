<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/simulateur.php';

$pdo = getDB();
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    if (isset($_POST['simulateur_url'])) {
        $url = trim($_POST['simulateur_url']);
        if (filter_var($url, FILTER_VALIDATE_URL)) {
            $pdo->prepare("REPLACE INTO config (cle, valeur) VALUES ('simulateur_url', ?)")->execute([$url]);
            $msg = 'URL du simulateur enregistrée.';
        } else {
            $msg = 'URL invalide.';
        }
    } elseif (isset($_POST['supprimer'])) {
        $pdo->prepare("DELETE FROM simulateur_resultats WHERE id = ?")->execute([(int)$_POST['supprimer']]);
        $msg = 'Résultat supprimé.';
    }
}

$groupeId = (int)($_GET['groupe_id'] ?? 0);
$sql = "SELECT r.*, s.nom, s.prenom, g.nom AS groupe_nom
        FROM simulateur_resultats r
        JOIN stagiaires s ON s.id = r.stagiaire_id
        LEFT JOIN groupes g ON g.id = r.groupe_id";
$params = [];
if ($groupeId) { $sql .= " WHERE r.groupe_id = ?"; $params[] = $groupeId; }
$sql .= " ORDER BY r.created_at DESC LIMIT 500";
$st = $pdo->prepare($sql);
$st->execute($params);
$resultats = $st->fetchAll();
$groupes = getGroupes();
$apiUrl = 'http://' . $_SERVER['HTTP_HOST'] . dirname(dirname($_SERVER['SCRIPT_NAME'])) . '/api/simulateur_resultat.php';
$apiUrl = str_replace('//api', '/api', $apiUrl);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Simulateur — Résultats</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/partials/navbar.php'; ?>
<div class="container py-4">
    <h4 class="mb-3"><i class="bi bi-controller me-2"></i>Simulateur</h4>
    <?php if ($msg): ?><div class="alert alert-info"><?= sanitize($msg) ?></div><?php endif; ?>

    <div class="card mb-4"><div class="card-body">
        <form method="post" class="row g-2 align-items-end">
            <?= csrfField() ?>
            <div class="col-md-8">
                <label class="form-label small">URL du simulateur</label>
                <input type="url" name="simulateur_url" class="form-control" value="<?= sanitize(simuConfig('simulateur_url')) ?>">
            </div>
            <div class="col-md-4"><button class="btn btn-primary w-100">Enregistrer</button></div>
        </form>
        <div class="small text-muted mt-2">
            API de retour : <code><?= sanitize($apiUrl) ?></code> — le stagiaire lance le simulateur depuis sa page d'accueil.
        </div>
    </div></div>

    <form method="get" class="mb-3 d-flex gap-2">
        <select name="groupe_id" class="form-select w-auto" onchange="this.form.submit()">
            <option value="0">Tous les groupes</option>
            <?php foreach ($groupes as $g): ?>
            <option value="<?= (int)$g['id'] ?>" <?= $groupeId === (int)$g['id'] ? 'selected' : '' ?>><?= sanitize($g['nom']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>

    <table class="table table-sm table-hover align-middle">
        <thead><tr><th>Date</th><th>Stagiaire</th><th>Groupe</th><th>Exercice</th><th class="text-end">Note /20</th><th>Score</th><th>Durée</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($resultats as $r): ?>
            <tr>
                <td class="small"><?= sanitize(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td>
                <td><?= sanitize($r['nom'] . ' ' . $r['prenom']) ?></td>
                <td><?= sanitize((string)$r['groupe_nom']) ?></td>
                <td><?= sanitize($r['exercice']) ?></td>
                <td class="text-end fw-bold"><?= number_format(arrondiNote((float)$r['score'], (float)$r['total']), 1, ',', '') ?></td>
                <td class="small"><?= (float)$r['score'] ?> / <?= (float)$r['total'] ?></td>
                <td class="small"><?= $r['duree_sec'] !== null ? formatDuration((int)ceil($r['duree_sec'] / 60)) : '' ?></td>
                <td>
                    <form method="post" onsubmit="return confirm('Supprimer ce résultat ?')">
                        <?= csrfField() ?>
                        <button name="supprimer" value="<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$resultats): ?><tr><td colspan="8" class="text-muted text-center">Aucun résultat.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
