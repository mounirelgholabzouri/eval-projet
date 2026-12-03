<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/simulateur.php';
require_once __DIR__ . '/../includes/cc_pratique.php';

$pdo = getDB();
$msg = ''; $erreur = '';
$groupeId = (int)($_GET['groupe_id'] ?? $_POST['groupe_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    if (isset($_POST['simulateur_url'])) {
        $url = trim($_POST['simulateur_url']);
        if (filter_var($url, FILTER_VALIDATE_URL)) {
            $pdo->prepare("REPLACE INTO config (cle, valeur) VALUES ('simulateur_url', ?)")->execute([$url]);
            $msg = 'URL du simulateur enregistrée.';
        } else $erreur = 'URL invalide.';
    } elseif (isset($_POST['save_activations']) && $groupeId) {
        simuSetActivationsGroupe($groupeId, $_POST['ex'] ?? []);
        $n = array_sum(array_map('count', simuActivationsGroupe($groupeId)));
        $msg = $n ? "$n exercice(s) activé(s) pour le groupe." : "Aucun exercice coché : tous les exercices sont ouverts au groupe (et rien n'est noté).";
    } elseif (isset($_POST['injecter']) && $groupeId) {
        $moduleId = (int)($_POST['module_id'] ?? 0);
        $numero   = (int)($_POST['numero'] ?? 0);
        $notes    = simuNotesGroupe($groupeId);
        if (!$moduleId || !in_array($numero, [1, 2, 3], true)) $erreur = 'Choisissez le module et le numéro de CC pratique.';
        elseif (!$notes['exos']) $erreur = "Aucun exercice activé pour ce groupe : rien à noter.";
        else {
            $eid = getOrCreateEvalCC($pdo, $moduleId, $groupeId, $numero);
            $up = $pdo->prepare("INSERT INTO cc_pratique_notes (evaluation_id,stagiaire_id,p1q1,p1q2,p2q1,p2q2,p3q1,p3q2,p4,total,absent)
                VALUES (?,?,?,?,?,?,?,?,?,?,0) ON DUPLICATE KEY UPDATE p1q1=VALUES(p1q1),p1q2=VALUES(p1q2),p2q1=VALUES(p2q1),
                p2q2=VALUES(p2q2),p3q1=VALUES(p3q1),p3q2=VALUES(p3q2),p4=VALUES(p4),total=VALUES(total),absent=0");
            $nb = 0;
            foreach ($notes['lignes'] as $l) {
                $note = snapNote((float)$l['note']);
                $c = distribuer($note);
                $up->execute(array_merge([$eid, $l['id']], array_values($c), [$note]));
                $nb++;
            }
            $msg = "$nb note(s) injectée(s) dans la grille CC$numero pratique. Vérifiez-la dans « Notes par groupe ».";
        }
    } elseif (isset($_POST['supprimer'])) {
        $pdo->prepare("DELETE FROM simulateur_resultats WHERE id = ?")->execute([(int)$_POST['supprimer']]);
        $msg = 'Résultat supprimé.';
    }
}

$groupes  = getGroupes();
$modules  = getAllModules();
$catalogue = simuCatalogue();
$actives  = $groupeId ? simuActivationsGroupe($groupeId) : [];
$notes    = $groupeId ? simuNotesGroupe($groupeId) : null;

$sql = "SELECT r.*, s.nom, s.prenom, g.nom AS groupe_nom FROM simulateur_resultats r
        JOIN stagiaires s ON s.id = r.stagiaire_id LEFT JOIN groupes g ON g.id = r.groupe_id";
$params = [];
if ($groupeId) { $sql .= " WHERE r.groupe_id = ?"; $params[] = $groupeId; }
$st = $pdo->prepare($sql . " ORDER BY r.created_at DESC LIMIT 300");
$st->execute($params);
$resultats = $st->fetchAll();

$fmt = fn($v) => $v === null ? '' : rtrim(rtrim(number_format((float)$v, 1, ',', ''), '0'), ',');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Simulateur — Labs</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        .exo-col{writing-mode:vertical-rl;transform:rotate(180deg);white-space:nowrap;font-size:.75rem;max-height:180px;overflow:hidden}
        .lvl-title{font-size:.8rem;text-transform:uppercase;letter-spacing:.04em;color:#6c757d;margin-top:.5rem}
    </style>
</head>
<body>
<?php include __DIR__ . '/partials/navbar.php'; ?>
<div class="container-fluid py-4" style="max-width:1400px">
    <h4 class="mb-3"><i class="bi bi-controller me-2"></i>Simulateur (labs)</h4>
    <?php if ($msg): ?><div class="alert alert-success"><?= sanitize($msg) ?></div><?php endif; ?>
    <?php if ($erreur): ?><div class="alert alert-danger"><?= sanitize($erreur) ?></div><?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <form method="get" class="card card-body h-100">
                <label class="form-label small fw-semibold">Groupe</label>
                <select name="groupe_id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choisir un groupe —</option>
                    <?php foreach ($groupes as $g): ?>
                    <option value="<?= (int)$g['id'] ?>" <?= $groupeId === (int)$g['id'] ? 'selected' : '' ?>><?= sanitize($g['nom']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <div class="col-md-8">
            <form method="post" class="card card-body h-100">
                <?= csrfField() ?>
                <label class="form-label small fw-semibold">URL du simulateur</label>
                <div class="input-group">
                    <input type="url" name="simulateur_url" class="form-control" value="<?= sanitize(simuConfig('simulateur_url')) ?>">
                    <button class="btn btn-outline-primary">Enregistrer</button>
                </div>
            </form>
        </div>
    </div>

<?php if ($groupeId): ?>
    <!-- Activation -->
    <form method="post" class="card mb-4">
        <?= csrfField() ?>
        <input type="hidden" name="groupe_id" value="<?= $groupeId ?>">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong><i class="bi bi-toggle-on me-1"></i>Exercices activés pour le groupe</strong>
            <button name="save_activations" value="1" class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i>Enregistrer</button>
        </div>
        <div class="card-body">
            <p class="small text-muted mb-2">Le stagiaire ne voit dans le labo que les exercices cochés, et seuls ceux-là comptent dans la note. Rien de coché = tous les exercices ouverts, pas de note.</p>
            <div class="row">
            <?php foreach ($catalogue as $lab => $exos): ?>
                <div class="col-lg-6 mb-3" data-lab="<?= sanitize($lab) ?>">
                    <div class="d-flex justify-content-between align-items-center border-bottom pb-1">
                        <strong><?= sanitize(SIMULATEUR_LABS[$lab]['label']) ?></strong>
                        <span class="small">
                            <a href="#" onclick="cocher(this,true);return false">tout cocher</a> ·
                            <a href="#" onclick="cocher(this,false);return false">tout décocher</a>
                        </span>
                    </div>
                    <?php if (!$exos): ?><div class="text-danger small">Fichier du lab introuvable : <?= sanitize(SIMULATEUR_LABS[$lab]['fichier']) ?></div><?php endif; ?>
                    <?php $lvlPrec = 0; foreach ($exos as $id => $e): ?>
                        <?php if ($e['lvl'] !== $lvlPrec): $lvlPrec = $e['lvl']; ?>
                            <div class="lvl-title">Niveau <?= $e['lvl'] ?> — <?= sanitize(SIMULATEUR_NIVEAUX[$e['lvl']] ?? '') ?></div>
                        <?php endif; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="ex[<?= sanitize($lab) ?>][]" value="<?= sanitize($id) ?>"
                                   id="ex-<?= sanitize($lab . '-' . $id) ?>" <?= in_array($id, $actives[$lab] ?? [], true) ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="ex-<?= sanitize($lab . '-' . $id) ?>"><?= sanitize($e['title']) ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </form>

    <!-- Notes -->
    <div class="card mb-4">
        <div class="card-header"><strong><i class="bi bi-calculator me-1"></i>Notes du groupe</strong>
            <span class="small text-muted ms-2">meilleur score de chaque exercice activé (non fait = 0), moyenne ramenée sur 20 au demi-point</span></div>
        <div class="card-body">
        <?php if (!$notes['exos']): ?>
            <div class="text-muted">Activez des exercices pour calculer une note.</div>
        <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle text-center">
                <thead class="table-light"><tr>
                    <th class="text-start">Stagiaire</th>
                    <?php foreach ($notes['exos'] as $e): ?>
                        <th title="<?= sanitize(SIMULATEUR_LABS[$e['lab']]['label'] . ' — ' . $e['title']) ?>"><div class="exo-col"><?= sanitize($e['title']) ?></div></th>
                    <?php endforeach; ?>
                    <th>Faits</th><th>Note /20</th>
                </tr></thead>
                <tbody>
                <?php foreach ($notes['lignes'] as $l): ?>
                    <tr>
                        <td class="text-start text-nowrap"><?= sanitize($l['nom'] . ' ' . $l['prenom']) ?></td>
                        <?php foreach ($l['scores'] as $v): ?>
                            <td class="<?= $v === null ? 'text-muted' : ($v >= 50 ? 'table-success' : 'table-warning') ?>"><?= $v === null ? '—' : (int)round($v) ?></td>
                        <?php endforeach; ?>
                        <td><?= $l['nb_faits'] ?>/<?= count($notes['exos']) ?></td>
                        <td class="fw-bold"><?= $fmt($l['note']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <form method="post" class="row g-2 align-items-end" onsubmit="return confirm('Remplacer les notes de cette grille CC pratique par les notes du simulateur ?')">
                <?= csrfField() ?>
                <input type="hidden" name="groupe_id" value="<?= $groupeId ?>">
                <div class="col-md-5">
                    <label class="form-label small">Module</label>
                    <select name="module_id" class="form-select" required>
                        <option value="">—</option>
                        <?php foreach ($modules as $m): ?><option value="<?= (int)$m['id'] ?>"><?= sanitize(moduleLibelle($m)) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">Grille</label>
                    <select name="numero" class="form-select"><option value="1">CC1 pratique</option><option value="2">CC2 pratique</option><option value="3">CC3 pratique</option></select>
                </div>
                <div class="col-md-3"><button name="injecter" value="1" class="btn btn-success w-100"><i class="bi bi-box-arrow-in-down me-1"></i>Injecter dans la grille</button></div>
            </form>
        <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

    <!-- Derniers résultats -->
    <h6 class="mt-2">Derniers résultats reçus<?= $groupeId ? ' (groupe)' : '' ?></h6>
    <table class="table table-sm table-hover align-middle">
        <thead><tr><th>Date</th><th>Stagiaire</th><th>Groupe</th><th>Exercice</th><th class="text-end">Score</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($resultats as $r): ?>
            <tr>
                <td class="small"><?= sanitize(date('d/m/Y H:i', strtotime($r['created_at']))) ?></td>
                <td><?= sanitize($r['nom'] . ' ' . $r['prenom']) ?></td>
                <td><?= sanitize((string)$r['groupe_nom']) ?></td>
                <td><?= sanitize($r['exercice']) ?></td>
                <td class="text-end"><?= $fmt($r['score']) ?> / <?= $fmt($r['total']) ?></td>
                <td>
                    <form method="post" onsubmit="return confirm('Supprimer ce résultat ?')">
                        <?= csrfField() ?>
                        <button name="supprimer" value="<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$resultats): ?><tr><td colspan="6" class="text-muted text-center">Aucun résultat.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
function cocher(a, v) { a.closest('[data-lab]').querySelectorAll('input[type=checkbox]').forEach(c => c.checked = v); }
</script>
</body>
</html>
