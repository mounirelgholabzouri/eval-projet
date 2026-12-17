<?php
// Quiz en direct (code PIN) : liste des quiz et composition depuis la banque de questions.
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/live.php';

$pdo    = getDB();
$quizId = (int)($_GET['quiz_id'] ?? 0);
$erreur = '';

$lireQuiz = function (int $id) use ($pdo): ?array {
    $st = $pdo->prepare("SELECT * FROM live_quiz WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
};
$prochainOrdre = function (int $id) use ($pdo): int {
    $st = $pdo->prepare("SELECT COALESCE(MAX(ordre), 0) + 1 FROM live_questions WHERE quiz_id = ?");
    $st->execute([$id]);
    return (int)$st->fetchColumn();
};
$duree = fn($v) => min(300, max(5, (int)$v));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $ok = 'ok';
    if ($action === 'creer') {
        $titre = mb_substr(trim($_POST['titre'] ?? ''), 0, 200);
        if ($titre !== '') {
            $pdo->prepare("INSERT INTO live_quiz (titre, created_by) VALUES (?, ?)")->execute([$titre, currentAdminId()]);
            redirect('live.php?quiz_id=' . $pdo->lastInsertId());
        }
        redirect('live.php');
    }
    if (!$lireQuiz($quizId)) redirect('live.php');

    switch ($action) {
        case 'lancer':
            $q = $lireQuiz($quizId);
            $pin = liveCreerPartie($quizId, $q['titre'], currentAdminId());
            if ($pin) redirect('live_jeu.php?pin=' . $pin);
            $ok = 'vide';
            break;
        case 'renommer':
            $titre = mb_substr(trim($_POST['titre'] ?? ''), 0, 200);
            if ($titre !== '') $pdo->prepare("UPDATE live_quiz SET titre = ? WHERE id = ?")->execute([$titre, $quizId]);
            break;
        case 'supprimer_quiz':
            $pdo->prepare("DELETE FROM live_quiz WHERE id = ?")->execute([$quizId]);
            redirect('live.php');
        case 'ajouter_banque':
            $ids = array_map('intval', (array)($_POST['qids'] ?? []));
            $hasard = (int)($_POST['hasard'] ?? 0);
            $deja = $pdo->prepare("SELECT question_id FROM live_questions WHERE quiz_id = ? AND question_id IS NOT NULL");
            $deja->execute([$quizId]);
            $deja = array_map('intval', $deja->fetchAll(PDO::FETCH_COLUMN));
            if (isset($_POST['tirer']) && $hasard > 0) {          // tirage parmi la banque du module
                $ids = array_map('intval', array_column(liveBanqueModule((int)$_POST['module_id']), 'id'));
                $ids = array_values(array_diff($ids, $deja));
                shuffle($ids);
                $ids = array_slice($ids, 0, $hasard);
            }
            $valides = array_filter(getQuestionsByIds(array_diff($ids, $deja)), 'liveQuestionCompatible');
            $ins = $pdo->prepare("INSERT INTO live_questions (quiz_id, question_id, type, duree, ordre) VALUES (?, ?, 'quiz', ?, ?)");
            $ordre = $prochainOrdre($quizId);
            foreach ($valides as $q) $ins->execute([$quizId, $q['id'], $duree($_POST['duree'] ?? 20), $ordre++]);
            if (!$valides) $ok = 'rien';
            break;
        case 'ajouter_sondage':
            $texte = mb_substr(trim($_POST['texte'] ?? ''), 0, 500);
            $choix = [];
            foreach ((array)($_POST['choix'] ?? []) as $c) {
                $c = mb_substr(trim($c), 0, 200);
                if ($c !== '') $choix[] = ['t' => $c, 'ok' => 0];
            }
            if ($texte === '' || count($choix) < 2) { $ok = 'sondage'; break; }
            $pdo->prepare("INSERT INTO live_questions (quiz_id, type, texte, duree, multiple, choix_json, ordre) VALUES (?, 'sondage', ?, ?, ?, ?, ?)")
                ->execute([$quizId, $texte, $duree($_POST['duree'] ?? 30), isset($_POST['multiple']) ? 1 : 0,
                           json_encode(array_slice($choix, 0, LIVE_MAX_CHOIX), JSON_UNESCAPED_UNICODE), $prochainOrdre($quizId)]);
            break;
        case 'durees':
            $maj = $pdo->prepare("UPDATE live_questions SET duree = ? WHERE id = ? AND quiz_id = ?");
            foreach ((array)($_POST['d'] ?? []) as $id => $d) $maj->execute([$duree($d), (int)$id, $quizId]);
            // Boutons d'une ligne : retirer / monter / descendre
            if (isset($_POST['retirer'])) {
                $pdo->prepare("DELETE FROM live_questions WHERE id = ? AND quiz_id = ?")->execute([(int)$_POST['retirer'], $quizId]);
            } elseif (isset($_POST['monter']) || isset($_POST['descendre'])) {
                $st = $pdo->prepare("SELECT id FROM live_questions WHERE quiz_id = ? ORDER BY ordre, id");
                $st->execute([$quizId]);
                $liste = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                $i = array_search((int)($_POST['monter'] ?? $_POST['descendre']), $liste, true);
                $k = $i === false ? -1 : $i + (isset($_POST['monter']) ? -1 : 1);
                if ($i !== false && isset($liste[$k])) {
                    [$liste[$i], $liste[$k]] = [$liste[$k], $liste[$i]];
                    $pos = $pdo->prepare("UPDATE live_questions SET ordre = ? WHERE id = ?");
                    foreach ($liste as $n => $id) $pos->execute([$n + 1, $id]);
                }
            }
            break;
    }
    redirect('live.php?quiz_id=' . $quizId . ($ok === 'ok' ? '' : '&msg=' . $ok));
}

$erreur = [
    'vide'    => 'Ce quiz ne contient aucune question jouable.',
    'rien'    => 'Aucune nouvelle question ajoutée.',
    'sondage' => 'Un sondage demande une question et au moins deux réponses.',
][$_GET['msg'] ?? ''] ?? '';

$quiz = $quizId ? $lireQuiz($quizId) : null;
if ($quiz) {
    $questions = liveQuestionsQuiz($quizId);
    $moduleId  = (int)($_GET['module_id'] ?? 0);
    $modules   = getAllModules();
    $banque    = $moduleId ? liveBanqueModule($moduleId) : [];
    $st = $pdo->prepare("SELECT question_id FROM live_questions WHERE quiz_id = ? AND question_id IS NOT NULL");
    $st->execute([$quizId]);
    $deja = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
} else {
    $liste = $pdo->query("SELECT q.*, COUNT(l.id) AS nb, SUM(l.type = 'sondage') AS nb_sondages
                          FROM live_quiz q LEFT JOIN live_questions l ON l.quiz_id = q.id
                          GROUP BY q.id, q.titre, q.created_by, q.created_at ORDER BY q.id DESC")->fetchAll();
    $ouvertes = livePartiesHote(currentAdminId());
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quiz en direct</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="../assets/css/style.css" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/partials/navbar.php'; ?>
<div class="container-fluid py-4" style="max-width:1100px">
<?php if ($erreur): ?><div class="alert alert-warning"><?= sanitize($erreur) ?></div><?php endif; ?>

<?php if (!$quiz): ?>
    <h4 class="mb-1"><i class="bi bi-broadcast me-2"></i>Quiz en direct</h4>
    <p class="text-muted">Quiz et sondages avec code PIN. Les participants ne sont pas enregistrés dans la base.</p>

    <?php foreach ($ouvertes as $pin => $titre): ?>
        <div class="alert alert-info d-flex justify-content-between align-items-center py-2">
            <span>Partie ouverte — <strong><?= sanitize($titre) ?></strong> (PIN <?= sanitize((string)$pin) ?>)</span>
            <a class="btn btn-sm btn-primary" href="live_jeu.php?pin=<?= sanitize((string)$pin) ?>">Reprendre</a>
        </div>
    <?php endforeach; ?>

    <form method="POST" class="card card-body mb-3">
        <?= csrfField() ?><input type="hidden" name="action" value="creer">
        <div class="input-group">
            <input name="titre" class="form-control" maxlength="200" placeholder="Titre du nouveau quiz ou sondage" required>
            <button class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Créer</button>
        </div>
    </form>

    <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Titre</th><th>Questions</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($liste as $q): ?>
            <tr>
                <td><a href="live.php?quiz_id=<?= $q['id'] ?>" class="fw-semibold text-decoration-none"><?= sanitize($q['titre']) ?></a></td>
                <td><?= (int)$q['nb'] ?><?= $q['nb_sondages'] ? ' <span class="badge bg-info">' . (int)$q['nb_sondages'] . ' sondage(s)</span>' : '' ?></td>
                <td class="text-end">
                    <a class="btn btn-sm btn-outline-secondary" href="live.php?quiz_id=<?= $q['id'] ?>"><i class="bi bi-pencil"></i> Composer</a>
                    <form method="POST" action="live.php?quiz_id=<?= $q['id'] ?>" class="d-inline">
                        <?= csrfField() ?><input type="hidden" name="action" value="lancer">
                        <button class="btn btn-sm btn-success" <?= $q['nb'] ? '' : 'disabled' ?>><i class="bi bi-play-fill"></i> Lancer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$liste): ?><tr><td colspan="3" class="text-center text-muted py-4">Aucun quiz pour le moment.</td></tr><?php endif; ?>
        </tbody>
    </table></div></div>

<?php else: ?>
    <a href="live.php" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Tous les quiz</a>
    <div class="d-flex flex-wrap gap-2 align-items-center my-2">
        <form method="POST" class="input-group flex-grow-1" style="max-width:520px">
            <?= csrfField() ?><input type="hidden" name="action" value="renommer">
            <input name="titre" class="form-control fw-semibold" value="<?= sanitize($quiz['titre']) ?>" maxlength="200" required>
            <button class="btn btn-outline-secondary">Renommer</button>
        </form>
        <form method="POST" class="ms-auto">
            <?= csrfField() ?><input type="hidden" name="action" value="lancer">
            <button class="btn btn-success fw-semibold" <?= $questions ? '' : 'disabled' ?>><i class="bi bi-play-fill"></i> Lancer la partie</button>
        </form>
        <form method="POST" onsubmit="return confirm('Supprimer ce quiz ?')">
            <?= csrfField() ?><input type="hidden" name="action" value="supprimer_quiz">
            <button class="btn btn-outline-danger" title="Supprimer le quiz"><i class="bi bi-trash"></i></button>
        </form>
    </div>

    <form method="POST" class="card mb-4">
        <?= csrfField() ?><input type="hidden" name="action" value="durees">
        <div class="card-header d-flex justify-content-between align-items-center">
            <strong>Questions du quiz (<?= count($questions) ?>)</strong>
            <button class="btn btn-sm btn-outline-primary">Enregistrer les durées</button>
        </div>
        <ul class="list-group list-group-flush">
        <?php foreach ($questions as $n => $q): ?>
            <li class="list-group-item d-flex gap-2 align-items-start">
                <span class="text-muted"><?= $n + 1 ?>.</span>
                <div class="flex-grow-1">
                    <span class="badge <?= $q['type'] === 'sondage' ? 'bg-info' : 'bg-primary' ?>"><?= $q['type'] === 'sondage' ? 'Sondage' : 'Quiz' ?></span>
                    <?= sanitize($q['texte']) ?>
                    <div class="small text-muted">
                        <?php foreach ($q['choix'] as $c): ?>
                            <span class="me-3 <?= $c['ok'] ? 'text-success fw-semibold' : '' ?>"><?= $c['ok'] ? '✓' : '•' ?> <?= sanitize($c['t']) ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="input-group input-group-sm" style="width:100px">
                    <input type="number" class="form-control" name="d[<?= $q['id'] ?>]" value="<?= $q['duree'] ?>" min="5" max="300">
                    <span class="input-group-text">s</span>
                </div>
                <button class="btn btn-sm btn-light" name="monter" value="<?= $q['id'] ?>" title="Monter"><i class="bi bi-arrow-up"></i></button>
                <button class="btn btn-sm btn-light" name="descendre" value="<?= $q['id'] ?>" title="Descendre"><i class="bi bi-arrow-down"></i></button>
                <button class="btn btn-sm btn-outline-danger" name="retirer" value="<?= $q['id'] ?>" title="Retirer du quiz"><i class="bi bi-x-lg"></i></button>
            </li>
        <?php endforeach; ?>
        <?php if (!$questions): ?><li class="list-group-item text-muted">Ajoutez des questions ci-dessous.</li><?php endif; ?>
        </ul>
    </form>

    <div class="card mb-4">
        <div class="card-header"><strong><i class="bi bi-database me-1"></i>Choisir dans la banque de questions</strong></div>
        <div class="card-body">
            <form method="GET" class="mb-3">
                <input type="hidden" name="quiz_id" value="<?= $quizId ?>">
                <select name="module_id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choisir un module —</option>
                    <?php foreach ($modules as $m): if (!$m['nb_questions']) continue; ?>
                        <option value="<?= $m['id'] ?>" <?= (int)$m['id'] === $moduleId ? 'selected' : '' ?>><?= sanitize($m['libelle']) ?> (<?= $m['nb_questions'] ?>)</option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php if ($moduleId): ?>
            <form method="POST" action="live.php?quiz_id=<?= $quizId ?>">
                <?= csrfField() ?><input type="hidden" name="action" value="ajouter_banque">
                <input type="hidden" name="module_id" value="<?= $moduleId ?>">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <div class="input-group input-group-sm" style="width:170px">
                        <span class="input-group-text">Durée</span>
                        <input type="number" name="duree" class="form-control" value="20" min="5" max="300">
                        <span class="input-group-text">s</span>
                    </div>
                    <button class="btn btn-sm btn-primary" name="ajouter" value="1"><i class="bi bi-plus-lg"></i> Ajouter les questions cochées</button>
                    <div class="input-group input-group-sm ms-auto" style="width:250px">
                        <input type="number" name="hasard" class="form-control" value="10" min="1">
                        <button class="btn btn-outline-primary" name="tirer" value="1"><i class="bi bi-shuffle"></i> Tirer au hasard</button>
                    </div>
                </div>
                <input type="search" id="filtre" class="form-control form-control-sm mb-2" placeholder="Rechercher une question…">
                <label class="small mb-1"><input type="checkbox" id="tout" class="form-check-input me-1">Tout cocher</label>
                <div class="list-group" style="max-height:420px;overflow:auto">
                <?php foreach ($banque as $q): $pris = isset($deja[$q['id']]); ?>
                    <label class="list-group-item d-flex gap-2 banque <?= $pris ? 'text-muted' : '' ?>">
                        <input type="checkbox" class="form-check-input flex-shrink-0" name="qids[]" value="<?= $q['id'] ?>" <?= $pris ? 'disabled' : '' ?>>
                        <span><?= sanitize($q['texte']) ?><?= $pris ? ' <span class="badge bg-secondary">déjà ajoutée</span>' : '' ?></span>
                    </label>
                <?php endforeach; ?>
                <?php if (!$banque): ?><div class="list-group-item text-muted">Aucune question à choix fermés (QCM, vrai/faux, choix multiple) dans ce module.</div><?php endif; ?>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <details class="card mb-4">
        <summary class="card-header"><strong><i class="bi bi-bar-chart-line me-1"></i>Ajouter un sondage (question d'opinion, sans bonne réponse)</strong></summary>
        <form method="POST" class="card-body">
            <?= csrfField() ?><input type="hidden" name="action" value="ajouter_sondage">
            <input name="texte" class="form-control mb-2" maxlength="500" placeholder="Question du sondage" required>
            <div class="row g-2 mb-2">
                <?php for ($i = 0; $i < LIVE_MAX_CHOIX; $i++): ?>
                    <div class="col-md-6"><input name="choix[]" class="form-control form-control-sm" maxlength="200" placeholder="Réponse <?= $i + 1 ?><?= $i < 2 ? '' : ' (facultative)' ?>" <?= $i < 2 ? 'required' : '' ?>></div>
                <?php endfor; ?>
            </div>
            <div class="d-flex gap-3 align-items-center">
                <label class="small"><input type="checkbox" name="multiple" class="form-check-input me-1">Plusieurs réponses possibles</label>
                <div class="input-group input-group-sm" style="width:170px">
                    <span class="input-group-text">Durée</span>
                    <input type="number" name="duree" class="form-control" value="30" min="5" max="300">
                    <span class="input-group-text">s</span>
                </div>
                <button class="btn btn-sm btn-primary ms-auto">Ajouter le sondage</button>
            </div>
        </form>
    </details>
<?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
var filtre = document.getElementById('filtre'), tout = document.getElementById('tout');
if (filtre) {
    filtre.addEventListener('input', function () {
        var v = this.value.toLowerCase().trim();
        document.querySelectorAll('.banque').forEach(function (l) { l.classList.toggle('d-none', !l.textContent.toLowerCase().includes(v)); });
    });
    tout.addEventListener('change', function () {
        document.querySelectorAll('.banque:not(.d-none) input:not(:disabled)').forEach(function (c) { c.checked = tout.checked; });
    });
}
</script>
</body>
</html>
