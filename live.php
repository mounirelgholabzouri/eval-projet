<?php
// Page participant d'un quiz en direct : code PIN + pseudo, sans compte.
$pin = preg_match('/^\d{6}$/', (string)($_GET['pin'] ?? '')) ? $_GET['pin'] : '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Quiz en direct</title>
    <link href="assets/css/live.css?v=3" rel="stylesheet">
</head>
<body>
<main>
    <div id="entree" hidden>
        <h1>Quiz en direct</h1>
        <form class="carte" id="form">
            <input type="text" id="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="Code PIN" value="<?= $pin ?>" required autocomplete="off">
            <input type="text" id="pseudo" maxlength="20" placeholder="Votre pseudo" required autocomplete="off">
            <button class="btn" style="width:100%">Rejoindre</button>
            <p class="erreur" id="erreur"></p>
        </form>
        <p><a href="login_stagiaire.php">Espace stagiaire</a></p>
    </div>
    <div id="scene"></div>
</main>
<script src="assets/js/live-commun.js"></script>
<script src="assets/js/live-fx.js?v=1"></script>
<script>
const scene = document.getElementById('scene'), entree = document.getElementById('entree');
const PIN_URL = <?= json_encode($pin) ?>;
let moi = null, etat = null, signature = '', ecran = '', selection = [], minuteur = null;
FX.surveillerChrono();

try { moi = JSON.parse(localStorage.getItem('live-moi')); } catch (e) {}
if (moi && PIN_URL && moi.pin !== PIN_URL) moi = null;       // nouveau code : nouvelle partie

async function appeler(donnees) {
    const corps = new URLSearchParams();
    for (const [k, v] of Object.entries(donnees)) [].concat(v).forEach(x => corps.append(Array.isArray(v) ? k + '[]' : k, x));
    return (await fetch('api/live.php', { method: 'POST', body: corps })).json();
}

function accueil(message = '') {
    clearTimeout(minuteur);
    localStorage.removeItem('live-moi');
    moi = null;
    signature = '';
    scene.innerHTML = '';
    ecran = '';
    reglerChrono({ phase: 'salon' });
    entree.hidden = false;
    document.getElementById('erreur').textContent = message;
}

function afficher(e) {
    const s = JSON.stringify([e.phase, e.question && e.question.numero, e.attente > 0, e.repondu, e.nb_joueurs === 0]);
    if (s === signature) return;
    if (e.phase !== 'question' || !etat || etat.question?.numero !== e.question.numero) selection = [];
    signature = s;
    etat = e;
    reglerChrono(e);
    const q = e.question, m = e.moi;
    let h = `<p>${esc(m.nom)} · ${m.score} pts</p>`;

    if (e.phase === 'salon') {
        h += '<div class="gros">✓</div><h1>Vous êtes inscrit !</h1><p>Attendez que le formateur démarre.</p>';
    } else if (e.phase === 'question') {
        h += `<p>Question ${q.numero + 1} / ${q.total}</p><h1>${esc(q.texte)}</h1><div class="barre"><i id="temps"></i></div>`;
        if (e.attente > 0) h += '<h1>Préparez-vous…</h1><div class="decompte" id="decompte"></div>';
        else if (e.repondu) h += '<div class="gros">⏳</div><h1>Réponse envoyée</h1>';
        else {
            h += (q.multiple ? '<p>Plusieurs réponses possibles</p>' : '') + grilleChoix(q, { cliquable: true, choisis: selection });
            if (q.multiple) h += '<button class="btn" id="valider" disabled>Valider</button>';
        }
    } else if (e.phase === 'resultat') {
        if (q.type === 'sondage') h += `<h1>${esc(q.texte)}</h1>`;
        else h += m.ok ? `<div class="gros">✅</div><h1>Bonne réponse ! +${m.gain}</h1>`
            : `<div class="gros rate">❌</div><h1>${m.mes_choix.length ? 'Mauvaise réponse' : 'Temps écoulé'}</h1>`;
        h += grilleChoix(q, { resultats: true, choisis: m.mes_choix });
        if (e.notee) h += `<p>Vous êtes ${m.rang}<sup>e</sup></p>`;
    } else if (e.phase === 'classement') {
        h += `<div class="gros">${m.rang}<sup style="font-size:1.5rem">e</sup></div><h1>${m.score} points</h1>`;
    } else {
        h += '<div class="gros">🎉</div><h1>C’est terminé !</h1>'
            + (e.notee ? `<h1>${m.rang}<sup>e</sup> — ${m.score} points</h1>` : '<p>Merci de votre participation.</p>')
            + '<p><button class="btn" id="quitter">Quitter</button></p>';
    }
    scene.innerHTML = h;
    mettreEnScene(e);
}

/* Sons, vibrations et animations à l'arrivée sur un nouvel écran. */
function mettreEnScene(e) {
    const cle = e.phase + ':' + (e.question ? e.question.numero : '') + (e.phase === 'question' ? ':' + (e.attente > 0) + e.repondu : '');
    const nouveau = cle !== ecran;
    ecran = cle;
    scene.classList.toggle('anime', nouveau);
    if (!nouveau) return;
    const m = e.moi;
    if (e.phase === 'resultat' && e.question.type !== 'sondage') {
        FX.son(m.ok ? 'juste' : 'faux');
        FX.vibrer(m.ok ? [80, 60, 80] : 300);
        if (m.ok) FX.confettis(90, 2200);
    } else if (e.phase === 'fin') {
        FX.son('fanfare');
        if (e.notee && m.rang <= 3) FX.confettis(200, 4500);
    }
}

async function rafraichir(extra = {}) {
    clearTimeout(minuteur);
    if (!moi) return;
    try {
        const e = await appeler({ action: 'etat', pin: moi.pin, jeton: moi.jeton, ...extra });
        if (e.sorti) return accueil(etat && etat.phase === 'fin' ? '' : e.erreur);
        afficher(e);
    } catch (err) { /* réseau : on réessaie */ }
    clearTimeout(minuteur);
    minuteur = setTimeout(rafraichir, 1000);
}

const repondre = choix => rafraichir({ action: 'repondre', numero: etat.question.numero, choix });

scene.addEventListener('click', ev => {
    if (ev.target.closest('#quitter')) return accueil();
    if (ev.target.closest('#valider')) return repondre(selection);
    const b = ev.target.closest('button[data-i]');
    if (!b) return;
    const i = Number(b.dataset.i);
    FX.son('reponse');
    FX.vibrer(30);
    if (!etat.question.multiple) {
        scene.querySelectorAll('button[data-i]').forEach(x => x.disabled = true);
        return repondre([i]);
    }
    selection = selection.includes(i) ? selection.filter(x => x !== i) : selection.concat(i);
    b.classList.toggle('choisi');
    document.getElementById('valider').disabled = !selection.length;
});

document.getElementById('form').addEventListener('submit', async ev => {
    ev.preventDefault();
    const pin = document.getElementById('pin').value.trim();
    const erreur = document.getElementById('erreur');
    try {
        const r = await appeler({ action: 'rejoindre', pin, pseudo: document.getElementById('pseudo').value });
        if (!r.jeton) { erreur.textContent = r.erreur; return; }
        moi = { pin, jeton: r.jeton };
        localStorage.setItem('live-moi', JSON.stringify(moi));
        etat = null;
        entree.hidden = true;
        rafraichir();
    } catch (err) { erreur.textContent = 'Connexion impossible.'; }
});

if (moi) rafraichir(); else accueil();
</script>
</body>
</html>
