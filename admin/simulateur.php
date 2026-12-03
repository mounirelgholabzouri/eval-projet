<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/simulateur.php';
require_once __DIR__ . '/../includes/cc_pratique.php';

$pdo = getDB();
$msg = ''; $erreur = '';
$groupeId = (int)($_GET['groupe_id'] ?? $_POST['groupe_id'] ?? 0);
$ccId     = (int)($_GET['cc_id'] ?? $_POST['cc_id'] ?? 0);
$cc       = $ccId ? simuGetCC($ccId) : null;
if (!$cc || (int)$cc['groupe_id'] !== $groupeId) { $cc = null; $ccId = 0; }
$editCC   = isset($_GET['edit_cc']) ? ((int)$_GET['edit_cc'] ? simuGetCC((int)$_GET['edit_cc']) : []) : null;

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
    } elseif (isset($_POST['save_cc']) && $groupeId) {
        $titre = trim($_POST['titre'] ?? '');
        $deb = DateTime::createFromFormat('Y-m-d\TH:i', $_POST['debut'] ?? '');
        $fin = DateTime::createFromFormat('Y-m-d\TH:i', $_POST['fin'] ?? '');
        $exs = $_POST['cc_ex'] ?? [];
        if ($titre === '' || !$deb || !$fin) $erreur = 'Titre, début et fin obligatoires.';
        elseif ($fin <= $deb) $erreur = 'La fin doit être après le début.';
        elseif (!array_filter($exs)) $erreur = 'Cochez au moins un exercice pour le CC.';
        else {
            $id = simuEnregistrerCC((int)($_POST['edit_id'] ?? 0) ?: null, $groupeId, mb_substr($titre, 0, 150),
                                    $deb->format('Y-m-d H:i:00'), $fin->format('Y-m-d H:i:00'), $exs);
            header('Location: simulateur.php?groupe_id=' . $groupeId . '&cc_id=' . $id . '&ok=cc');
            exit;
        }
    } elseif (isset($_POST['delete_cc']) && $groupeId) {
        $pdo->prepare("UPDATE simulateur_resultats SET cc_id = NULL WHERE cc_id = ?")->execute([(int)$_POST['delete_cc']]);
        $pdo->prepare("DELETE FROM simulateur_cc WHERE id = ? AND groupe_id = ?")->execute([(int)$_POST['delete_cc'], $groupeId]);
        header('Location: simulateur.php?groupe_id=' . $groupeId . '&ok=del');
        exit;
    } elseif (isset($_POST['injecter']) && $groupeId) {
        $moduleId = (int)($_POST['module_id'] ?? 0);
        $numero   = (int)($_POST['numero'] ?? 0);
        $notes    = simuNotesGroupe($groupeId, $ccId ?: null);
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
$notes    = $groupeId ? simuNotesGroupe($groupeId, $ccId ?: null) : null;
$listeCC  = $groupeId ? simuListeCC($groupeId) : [];
if (isset($_GET['ok'])) $msg = $_GET['ok'] === 'cc' ? 'CC simulateur enregistré.' : 'CC simulateur supprimé (les scores restent comme entraînement).';
$ccExos = $editCC !== null && !empty($editCC['id']) ? simuExercicesCC((int)$editCC['id']) : [];
$nowDb = strtotime($pdo->query("SELECT NOW()")->fetchColumn()); // heure du PC (MySQL), PHP peut être en UTC
$statut = function (array $c) use ($nowDb): array {
    $now = $nowDb; $d = strtotime($c['debut']); $f = strtotime($c['fin']);
    return $now < $d ? ['À venir', 'secondary'] : ($now <= $f ? ['En cours', 'success'] : ['Terminé', 'dark']);
};

$sql = "SELECT r.*, s.nom, s.prenom, g.nom AS groupe_nom FROM simulateur_resultats r
        JOIN stagiaires s ON s.id = r.stagiaire_id LEFT JOIN groupes g ON g.id = r.groupe_id";
$params = [];
if ($groupeId) { $sql .= " WHERE r.groupe_id = ?"; $params[] = $groupeId; }
$st = $pdo->prepare($sql . " ORDER BY r.created_at DESC LIMIT 300");
$st->execute($params);
$resultats = $st->fetchAll();

$fmt = fn($v) => $v === null ? '' : rtrim(rtrim(number_format((float)$v, 1, ',', ''), '0'), ',');
?>
<?php
function checklist(string $name, array $selected): void {
    global $catalogue; ?>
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
                            <input class="form-check-input" type="checkbox" name="<?= $name ?>[<?= sanitize($lab) ?>][]" value="<?= sanitize($id) ?>"
                                   id="<?= $name ?>-<?= sanitize($lab . '-' . $id) ?>" <?= in_array($id, $selected[$lab] ?? [], true) ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="<?= $name ?>-<?= sanitize($lab . '-' . $id) ?>"><?= sanitize($e['title']) ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            </div>
<?php }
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
            <?php checklist('ex', $actives); ?>
        </div>
    </form>

    <!-- CC simulateur -->
    <div class="card mb-4 border-primary">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong><i class="bi bi-alarm me-1"></i>CC simulateur (créneau daté)</strong>
            <a href="?groupe_id=<?= $groupeId ?>&edit_cc=0#formcc" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg me-1"></i>Nouveau CC</a>
        </div>
        <div class="card-body">
            <p class="small text-muted mb-2">Pendant le créneau, le stagiaire qui lance le simulateur ne voit que les exercices du CC, et seuls les scores envoyés entre le début et la fin comptent pour ce CC. Hors créneau, ce sont les exercices d'entraînement ci-dessus.</p>
            <?php if ($listeCC): ?>
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>CC</th><th>Début</th><th>Fin</th><th>Statut</th><th>Exercices</th><th>Stagiaires</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($listeCC as $c): [$lib, $col] = $statut($c); ?>
                    <tr class="<?= $ccId === (int)$c['id'] ? 'table-primary' : '' ?>">
                        <td class="fw-semibold"><?= sanitize($c['titre']) ?></td>
                        <td><?= date('d/m/Y H:i', strtotime($c['debut'])) ?></td>
                        <td><?= date('d/m/Y H:i', strtotime($c['fin'])) ?></td>
                        <td><span class="badge bg-<?= $col ?>"><?= $lib ?></span></td>
                        <td><?= (int)$c['nb_exos'] ?></td>
                        <td><?= (int)$c['nb_stag'] ?></td>
                        <td class="text-end text-nowrap">
                            <a href="?groupe_id=<?= $groupeId ?>&cc_id=<?= (int)$c['id'] ?>#notes" class="btn btn-sm btn-outline-primary">Notes</a>
                            <a href="?groupe_id=<?= $groupeId ?>&edit_cc=<?= (int)$c['id'] ?>#formcc" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil"></i></a>
                            <form method="post" class="d-inline" onsubmit="return confirm('Supprimer ce CC ? Ses scores redeviennent de l\'entraînement.')">
                                <?= csrfField() ?><input type="hidden" name="groupe_id" value="<?= $groupeId ?>">
                                <button name="delete_cc" value="<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?><div class="text-muted small">Aucun CC programmé pour ce groupe.</div><?php endif; ?>

            <?php if ($editCC !== null): ?>
            <form method="post" id="formcc" class="border rounded p-3 mt-3 bg-light">
                <?= csrfField() ?>
                <input type="hidden" name="groupe_id" value="<?= $groupeId ?>">
                <input type="hidden" name="edit_id" value="<?= (int)($editCC['id'] ?? 0) ?>">
                <div class="row g-2 mb-2">
                    <div class="col-md-5"><label class="form-label small">Titre</label>
                        <input name="titre" class="form-control" required maxlength="150" value="<?= sanitize($editCC['titre'] ?? 'CC simulateur') ?>"></div>
                    <div class="col-md-3"><label class="form-label small">Début</label>
                        <input type="datetime-local" name="debut" class="form-control" required value="<?= !empty($editCC['debut']) ? date('Y-m-d\TH:i', strtotime($editCC['debut'])) : date('Y-m-d\TH:00', $nowDb + 3600) ?>"></div>
                    <div class="col-md-3"><label class="form-label small">Fin</label>
                        <input type="datetime-local" name="fin" class="form-control" required value="<?= !empty($editCC['fin']) ? date('Y-m-d\TH:i', strtotime($editCC['fin'])) : date('Y-m-d\TH:00', $nowDb + 3 * 3600) ?>"></div>
                </div>
                <?php checklist('cc_ex', $ccExos); ?>
                <button name="save_cc" value="1" class="btn btn-primary"><i class="bi bi-save me-1"></i>Enregistrer le CC</button>
                <a href="?groupe_id=<?= $groupeId ?>" class="btn btn-link">Annuler</a>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Notes -->
    <div class="card mb-4" id="notes">
        <div class="card-header"><strong><i class="bi bi-calculator me-1"></i>Notes du groupe — <?= $cc ? 'CC : ' . sanitize($cc['titre']) : 'entraînement' ?></strong>
            <?php if ($cc): ?><a href="?groupe_id=<?= $groupeId ?>#notes" class="small ms-2">voir l'entraînement</a><?php endif; ?>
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
                <input type="hidden" name="cc_id" value="<?= $ccId ?>">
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
