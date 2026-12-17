<?php
// ============================================================
// Quiz en direct (code PIN)
// Les quiz sont en base (live_quiz, live_questions). Une PARTIE en cours
// (participants, réponses, scores) vit uniquement dans un fichier temporaire
// hors du site web, supprimé quand le formateur la ferme (ou après 12 h).
// ============================================================
require_once __DIR__ . '/functions.php';

const LIVE_MAX_CHOIX   = 6;
const LIVE_MAX_JOUEURS = 200;
const LIVE_PREPARATION = 3;           // secondes avant l'affichage des réponses
const LIVE_EXPIRATION  = 12 * 3600;   // partie abandonnée

// ── Questions d'un quiz ──────────────────────────────────────

/** Questions de la banque utilisables en direct (choix fermés, 2 à 6 réponses, au moins une juste). */
function liveBanqueModule(int $moduleId): array {
    return array_values(array_filter(getQuestionsModule($moduleId), 'liveQuestionCompatible'));
}

function liveQuestionCompatible(array $q): bool {
    $n = count($q['choix'] ?? []);
    return in_array($q['type'], ['qcm', 'vrai_faux', 'multiple'], true)
        && $n >= 2 && $n <= LIVE_MAX_CHOIX
        && array_sum(array_map(fn($c) => (int)$c['is_correct'], $q['choix'])) > 0;
}

/** Questions d'un quiz, prêtes à jouer : celles de la banque sont relues à la source. */
function liveQuestionsQuiz(int $quizId): array {
    $st = getDB()->prepare("SELECT * FROM live_questions WHERE quiz_id = ? ORDER BY ordre, id");
    $st->execute([$quizId]);
    $lignes = $st->fetchAll();
    $banque = array_column(getQuestionsByIds(array_filter(array_column($lignes, 'question_id'))), null, 'id');

    $out = [];
    foreach ($lignes as $l) {
        if ($l['question_id']) {
            $q = $banque[$l['question_id']] ?? null;
            if (!$q || !liveQuestionCompatible($q)) continue;
            $texte = $q['texte'];
            $choix = array_map(fn($c) => ['t' => $c['texte'], 'ok' => (int)$c['is_correct']], $q['choix']);
            $multiple = $q['type'] === 'multiple' || array_sum(array_column($choix, 'ok')) > 1;
        } else {
            $texte = (string)$l['texte'];
            $choix = json_decode((string)$l['choix_json'], true) ?: [];
            $multiple = (bool)$l['multiple'];
        }
        $out[] = [
            'id'       => (int)$l['id'],
            'banque'   => (bool)$l['question_id'],
            'type'     => $l['type'],
            'texte'    => $texte,
            'duree'    => (int)$l['duree'],
            'multiple' => $multiple,
            'choix'    => $choix,
        ];
    }
    return $out;
}

// ── Stockage d'une partie ────────────────────────────────────

function liveDossier(): string {
    $d = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'eval_live_' . substr(md5(__DIR__), 0, 8);
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}

function livePinValide(string $pin): bool {
    return (bool)preg_match('/^\d{6}$/', $pin);
}

function liveFichier(string $pin): string {
    return liveDossier() . DIRECTORY_SEPARATOR . $pin . '.json';
}

/**
 * Exécute $fn sur la partie $pin sous verrou exclusif (avance d'abord le chrono),
 * puis enregistre si elle a changé. Renvoie null si la partie n'existe pas.
 */
function livePartie(string $pin, callable $fn): mixed {
    if (!livePinValide($pin) || !is_file(liveFichier($pin))) return null;
    $verrou = fopen(liveDossier() . DIRECTORY_SEPARATOR . $pin . '.lock', 'c');
    flock($verrou, LOCK_EX);
    try {
        $brut = @file_get_contents(liveFichier($pin));
        $g = $brut ? json_decode($brut, true) : null;
        if (!$g) return null;
        $avant = json_encode($g);
        liveAvancerChrono($g);
        $res = $fn($g);
        if ($g === false) {                       // partie fermée
            @unlink(liveFichier($pin));
        } elseif (json_encode($g) !== $avant) {
            file_put_contents(liveFichier($pin), json_encode($g, JSON_UNESCAPED_UNICODE));
        }
        return $res;
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }
}

function livePurger(): void {
    foreach (glob(liveDossier() . DIRECTORY_SEPARATOR . '*.{json,lock}', GLOB_BRACE) ?: [] as $f) {
        if (filemtime($f) < time() - LIVE_EXPIRATION) @unlink($f);
    }
}

/** Ouvre une partie et renvoie son code PIN (null si le quiz est vide). */
function liveCreerPartie(int $quizId, string $titre, int $hoteId): ?string {
    livePurger();
    $questions = liveQuestionsQuiz($quizId);
    if (!$questions) return null;
    do {
        $pin = (string)random_int(100000, 999999);
        $f = @fopen(liveFichier($pin), 'x');     // échoue si le PIN est pris
    } while (!$f);
    fwrite($f, json_encode([
        'pin' => $pin, 'hote' => $hoteId, 'titre' => $titre,
        'phase' => 'salon', 'q' => -1, 'debut' => 0,
        'questions' => $questions, 'joueurs' => [], 'reponses' => [],
    ], JSON_UNESCAPED_UNICODE));
    fclose($f);
    return $pin;
}

/** Parties ouvertes par un formateur : [pin => titre]. */
function livePartiesHote(int $hoteId): array {
    livePurger();
    $out = [];
    foreach (glob(liveDossier() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
        $g = json_decode((string)@file_get_contents($f), true);
        if ($g && $g['hote'] === $hoteId) $out[$g['pin']] = $g['titre'];
    }
    return $out;
}

// ── Déroulement ──────────────────────────────────────────────

/** Clôt la question quand le temps est écoulé ou que tout le monde a répondu. */
function liveAvancerChrono(array &$g): void {
    if ($g['phase'] !== 'question') return;
    $q = $g['questions'][$g['q']];
    $tous = $g['joueurs'] && count($g['reponses'][$g['q']] ?? []) >= count($g['joueurs']);
    if ($tous || microtime(true) >= $g['debut'] + $q['duree']) liveClore($g);
}

/** Calcule les points de la question en cours : 1000 (immédiat) à 500 (dernière seconde). */
function liveClore(array &$g): void {
    $q = $g['questions'][$g['q']];
    $justes = array_keys(array_filter(array_column($q['choix'], 'ok')));
    foreach ($g['joueurs'] as $jeton => &$j) {
        $r = $g['reponses'][$g['q']][$jeton] ?? null;
        $j['gain'] = 0;
        $j['ok'] = null;
        if ($q['type'] !== 'quiz') continue;
        $j['ok'] = $r !== null && $r['c'] === $justes;
        if ($j['ok']) $j['gain'] = (int)round(1000 * (1 - min(1, $r['t'] / $q['duree']) / 2));
        $j['score'] += $j['gain'];
    }
    unset($j);
    $g['phase'] = 'resultat';
}

function liveQuestionSuivante(array &$g): void {
    if ($g['q'] + 1 >= count($g['questions'])) {
        $g['phase'] = 'fin';
        return;
    }
    $g['q']++;
    $g['phase'] = 'question';
    $g['debut'] = microtime(true) + LIVE_PREPARATION;
}

/** Bouton principal du formateur. */
function liveSuivant(array &$g): void {
    switch ($g['phase']) {
        case 'salon':
            if ($g['joueurs']) liveQuestionSuivante($g);
            break;
        case 'question':
            liveClore($g);
            break;
        case 'resultat':
            // Le classement ne s'affiche qu'après une question notée
            if ($g['questions'][$g['q']]['type'] === 'quiz' && $g['q'] + 1 < count($g['questions'])) $g['phase'] = 'classement';
            else liveQuestionSuivante($g);
            break;
        case 'classement':
            liveQuestionSuivante($g);
            break;
    }
}

// ── Participants ─────────────────────────────────────────────

/** Ajoute un participant ; renvoie ['jeton' => …] ou ['erreur' => …]. */
function liveRejoindre(array &$g, string $pseudo): array {
    $pseudo = trim(preg_replace('/[\p{C}\s]+/u', ' ', $pseudo) ?? '');
    $pseudo = mb_substr($pseudo, 0, 20);
    if ($pseudo === '') return ['erreur' => 'Entrez un pseudo.'];
    if ($g['phase'] === 'fin') return ['erreur' => 'Cette partie est terminée.'];
    if (count($g['joueurs']) >= LIVE_MAX_JOUEURS) return ['erreur' => 'La partie est complète.'];
    foreach ($g['joueurs'] as $j) {
        if (mb_strtolower($j['nom']) === mb_strtolower($pseudo)) return ['erreur' => 'Ce pseudo est déjà pris.'];
    }
    $jeton = bin2hex(random_bytes(12));
    $g['joueurs'][$jeton] = ['nom' => $pseudo, 'score' => 0, 'gain' => 0, 'ok' => null];
    return ['jeton' => $jeton];
}

/** Enregistre la réponse d'un participant (une seule par question). */
function liveRepondre(array &$g, string $jeton, int $numero, array $choix): void {
    if ($g['phase'] !== 'question' || $g['q'] !== $numero || !isset($g['joueurs'][$jeton])) return;
    if (isset($g['reponses'][$numero][$jeton])) return;
    $t = microtime(true) - $g['debut'];
    if ($t < 0) return;
    $q = $g['questions'][$numero];
    $choix = array_values(array_unique(array_filter(
        array_map('intval', $choix), fn($i) => $i >= 0 && $i < count($q['choix'])
    )));
    sort($choix);
    if (!$choix || (!$q['multiple'] && count($choix) > 1)) return;
    $g['reponses'][$numero][$jeton] = ['c' => $choix, 't' => round($t, 2)];
    liveAvancerChrono($g);
}

// ── Vues envoyées aux écrans ─────────────────────────────────

/** Joueurs classés par score : [['nom','score','jeton'], …]. */
function liveClassement(array $g): array {
    $l = [];
    foreach ($g['joueurs'] as $jeton => $j) $l[] = ['nom' => $j['nom'], 'score' => $j['score'], 'jeton' => (string)$jeton];
    usort($l, fn($a, $b) => [$b['score'], $a['nom']] <=> [$a['score'], $b['nom']]);
    return $l;
}

/** Question $i avec, si $corrige, les bonnes réponses et la répartition des votes. */
function liveVueQuestion(array $g, int $i, bool $corrige): array {
    $q = $g['questions'][$i];
    $vue = [
        'numero' => $i, 'total' => count($g['questions']), 'type' => $q['type'], 'texte' => $q['texte'],
        'duree' => $q['duree'], 'multiple' => $q['multiple'], 'choix' => array_column($q['choix'], 't'),
    ];
    if ($corrige) {
        $votes = array_fill(0, count($q['choix']), 0);
        foreach ($g['reponses'][$i] ?? [] as $r) foreach ($r['c'] as $c) $votes[$c]++;
        $vue['votes'] = $votes;
        $vue['justes'] = $q['type'] === 'quiz' ? array_keys(array_filter(array_column($q['choix'], 'ok'))) : [];
    }
    return $vue;
}

function liveVueCommune(array $g): array {
    $v = ['phase' => $g['phase'], 'titre' => $g['titre'], 'nb_joueurs' => count($g['joueurs'])];
    if (in_array($g['phase'], ['question', 'resultat', 'classement'], true)) {
        $v['question'] = liveVueQuestion($g, $g['q'], $g['phase'] !== 'question');
    }
    if ($g['phase'] === 'question') {
        $maintenant = microtime(true);
        $v['attente'] = max(0, round($g['debut'] - $maintenant, 1));
        $v['reste'] = max(0, round($g['debut'] + $v['question']['duree'] - max($maintenant, $g['debut']), 1));
        if ($v['attente'] > 0) $v['question']['choix'] = [];   // révélées après le décompte
    }
    return $v;
}

function liveVueHote(array $g): array {
    $v = liveVueCommune($g);
    $v['joueurs'] = array_column($g['joueurs'], 'nom');
    $v['nb_reponses'] = count($g['reponses'][$g['q']] ?? []);
    if (in_array($g['phase'], ['classement', 'fin'], true)) {
        $v['classement'] = array_slice(liveClassement($g), 0, 10);
    }
    if ($g['phase'] === 'fin') {
        $v['notee'] = in_array('quiz', array_column($g['questions'], 'type'), true);
        $v['bilan'] = [];
        for ($i = 0; $i <= $g['q']; $i++) $v['bilan'][] = liveVueQuestion($g, $i, true);
    }
    return $v;
}

function liveVueJoueur(array $g, string $jeton): ?array {
    if (!isset($g['joueurs'][$jeton])) return null;
    $j = $g['joueurs'][$jeton];
    $v = liveVueCommune($g);
    $v['moi'] = ['nom' => $j['nom'], 'score' => $j['score']];
    $v['repondu'] = isset($g['reponses'][$g['q']][$jeton]);
    if ($g['phase'] === 'question') return $v;
    if ($g['phase'] !== 'salon') {
        $v['moi']['gain'] = $j['gain'];
        $v['moi']['ok'] = $j['ok'];
        $v['moi']['mes_choix'] = $g['reponses'][$g['q']][$jeton]['c'] ?? [];
        foreach (liveClassement($g) as $rang => $c) {
            if ($c['jeton'] === $jeton) { $v['moi']['rang'] = $rang + 1; break; }
        }
        $v['notee'] = in_array('quiz', array_column($g['questions'], 'type'), true);
    }
    return $v;
}
