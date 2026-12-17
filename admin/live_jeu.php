<?php
// Écran projeté par le formateur pendant une partie.
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/live.php';

$pin = (string)($_GET['pin'] ?? '');
if (!livePinValide($pin)) redirect('live.php');

// Adresses que les téléphones peuvent utiliser (localhost / *.test ne marchent pas depuis un autre appareil)
$chemin = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/') . '/live.php';
$schema = !empty($_SERVER['HTTPS']) ? 'https' : 'http';
$port   = (int)($_SERVER['SERVER_PORT'] ?? 80);
$suffixe = in_array($port, [80, 443], true) ? '' : ':' . $port;
$hoteNav = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');
$ips = array_filter(gethostbynamel(gethostname()) ?: [], fn($ip) => !str_starts_with($ip, '127.') && !str_starts_with($ip, '169.254.'));
// Réseau local d'abord ; les adresses en « .1 » sont en général des cartes virtuelles
$rang = fn($ip) => (str_ends_with($ip, '.1') ? 2 : 0) + (str_starts_with($ip, '192.168.') || str_starts_with($ip, '10.') ? 0 : 1);
usort($ips, fn($a, $b) => $rang($a) <=> $rang($b));
// En tête : l'interface qui porte la route par défaut (UDP : aucun paquet n'est envoyé)
if ($s = @stream_socket_client('udp://192.0.2.1:9')) {
    $defaut = strstr((string)stream_socket_get_name($s, false), ':', true);
    fclose($s);
    if (in_array($defaut, $ips, true) && $rang($defaut) === 0) $ips = array_values(array_unique(array_merge([$defaut], $ips)));
}
$local = $hoteNav === 'localhost' || str_starts_with($hoteNav, '127.') || str_ends_with($hoteNav, '.test');
$hotes = array_values(array_unique($local ? ($ips ?: [$hoteNav]) : array_merge([$hoteNav], $ips)));
$adresses = array_map(fn($h) => "$schema://$h$suffixe$chemin", $hotes);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Partie en direct — PIN <?= $pin ?></title>
    <link href="../assets/css/live.css?v=7" rel="stylesheet">
</head>
<body>
<main>
    <div id="rejoindre">
        <p>Sur votre téléphone, ouvrez
            <select id="adresse">
                <?php foreach ($adresses as $a): ?><option><?= sanitize($a) ?></option><?php endforeach; ?>
            </select>
            et entrez le code PIN <strong><?= $pin ?></strong></p>
    </div>
    <div id="scene">Chargement…</div>
    <div class="outils">
        <button class="btn" id="suivant" hidden></button>
        <button class="btn-clair" id="fermer">Fermer la partie</button>
    </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"></script>
<script src="../assets/js/live-commun.js"></script>
<script src="../assets/js/live-fx.js?v=3"></script>
<script>
const PIN = <?= json_encode($pin) ?>, CSRF = <?= json_encode(csrfToken()) ?>;
const scene = document.getElementById('scene'), btn = document.getElementById('suivant'), select = document.getElementById('adresse');
let etat = null, signature = '', ecran = '', connus = null, nbReponses = 0, vueBilan = false;   // fin de partie : podium ou bilan
FX.surveillerChrono({ avecMusique: true });

select.value = [...select.options].map(o => o.value).includes(localStorage.getItem('live-adresse'))
    ? localStorage.getItem('live-adresse') : select.options[0].value;
select.onchange = () => { localStorage.setItem('live-adresse', select.value); signature = ''; afficher(etat); };

async function appeler(action, extra = {}) {
    const corps = new URLSearchParams({ pin: PIN, action, ...extra });
    const r = await fetch('api_live_jeu.php', { method: 'POST', body: corps, headers: { 'X-CSRF-Token': CSRF } });
    return r.json();
}

function qr() {
    if (typeof qrcode === 'undefined') return '';          // pas d'Internet : le PIN suffit
    const q = qrcode(0, 'M');
    q.addData(select.value + '?pin=' + PIN);
    q.make();
    return '<div class="qr">' + q.createSvgTag({ cellSize: 5, margin: 0, scalable: true }) + '</div>';
}

const rangs = (l, debut = 0) => '<ol class="rangs">' + l.map((j, i) =>
    `<li style="--i:${i}"><span>${['🥇', '🥈', '🥉'][i + debut] || (i + debut + 1) + '.'}</span><span>${esc(j.nom)}</span><span data-compte="${j.score}">${j.score}</span></li>`).join('') + '</ol>';

/* Podium : 2e à gauche, 1er au centre, 3e à droite ; révélés dans l'ordre 3e, 2e, 1er. */
const REVELATION = [4600, 2500, 800];          // ms : apparition du 1er, du 2e, du 3e
const podium = l => '<div class="podium">' + [1, 0, 2].map(i => {
    const j = l[i], d = REVELATION[i];
    return `<div class="marche p${i + 1}${j ? '' : ' vide'}" style="--d:${d}ms">`
        + (j ? `<div class="champion">${i ? '' : '<div class="couronne">👑</div>'}<div class="medaille">${['🥇', '🥈', '🥉'][i]}</div>`
            + `<div class="nom">${esc(j.nom)}</div><div class="points"><span data-compte="${j.score}" data-delai="${d}">${j.score}</span> pts</div></div>` : '')
        + `<div class="bloc">${i + 1}</div></div>`;
}).join('') + '</div>';

/* Sons et confettis calés sur la révélation du podium. */
function ceremonie(nb) {
    const a = (ms, f) => setTimeout(f, ms);
    if (nb > 2) a(REVELATION[2], () => FX.son('marche'));
    if (nb > 1) a(REVELATION[1], () => FX.son('marche'));
    a(REVELATION[0] - 1400, () => FX.son('roulement'));
    a(REVELATION[0], () => { FX.son('fanfare'); FX.confettis(300, 6000); });
    a(REVELATION[0] + 2500, () => FX.confettis(200, 5000));
}

/* Sons et animations à l'arrivée sur un nouvel écran (pas à chaque rafraîchissement). */
function mettreEnScene(e) {
    const cle = e.phase + ':' + e.q + (e.phase === 'question' ? ':' + (e.attente > 0) : '');
    const nouveau = cle !== ecran;
    ecran = cle;
    scene.classList.toggle('anime', nouveau);
    if (e.phase === 'question') {
        if (e.nb_reponses > nbReponses) FX.son('reponse');
        nbReponses = e.nb_reponses;
    } else nbReponses = 0;
    if (!nouveau) return;
    FX.musique(e.phase === 'salon' ? 'salon' : (e.phase === 'question' && e.attente <= 0 ? 'question' : null));
    if (e.phase === 'resultat') FX.son('gong');
    else if (e.phase === 'classement') { FX.son('classement'); FX.compter(scene); }
    else if (e.phase === 'fin') {
        FX.compter(scene);
        if (e.notee) ceremonie(e.classement.length); else FX.son('fanfare');
    }
}

function afficher(e) {
    if (!e) return;
    const s = JSON.stringify([e.phase, e.q, e.joueurs, e.phase === 'question' ? [e.attente > 0, e.nb_reponses] : 0, vueBilan]);
    if (s === signature) return;
    signature = s;
    reglerChrono(e);
    document.getElementById('rejoindre').hidden = e.phase === 'fin';
    const q = e.question;
    let h = '', libelle = '';

    if (e.phase === 'salon') {
        const arrives = e.joueurs.filter(n => connus && !connus.has(n));
        if (arrives.length) FX.son('arrivee');
        connus = new Set(e.joueurs);
        h = `<h1>${esc(e.titre)}</h1><p>Code PIN</p><div class="pin">${PIN}</div>${qr()}`
            + `<h1>${e.nb_joueurs} participant(s)</h1><div class="joueurs">`
            + e.joueurs.map(n => `<button class="btn-clair${arrives.includes(n) ? ' nouveau' : ''}" data-nom="${esc(n)}" title="Exclure">${esc(n)}</button>`).join('') + '</div>';
        if (e.nb_joueurs) libelle = 'Démarrer';
    } else if (e.phase === 'question') {
        h = `<p>Question ${q.numero + 1} / ${q.total}${q.type === 'sondage' ? ' — Sondage' : ''}${q.multiple ? ' — plusieurs réponses' : ''}</p>`
            + `<h1>${esc(q.texte)}</h1><div class="barre"><i id="temps"></i></div>`
            + (e.attente > 0 ? '<h1>Préparez-vous…</h1><div class="decompte" id="decompte"></div>'
                : `<p><strong id="secondes"></strong> s · ${e.nb_reponses} / ${e.nb_joueurs} réponse(s)</p>${grilleChoix(q)}`);
        if (e.attente <= 0) libelle = 'Terminer la question';
    } else if (e.phase === 'resultat') {
        const max = Math.max(1, ...q.votes);
        h = `<h1>${esc(q.texte)}</h1>` + grilleChoix(q, { resultats: true })
            + q.votes.map((v, i) => `<div class="barre vote" title="${esc(q.choix[i])}"><i class="c${i}" style="width:${100 * v / max}%"></i></div>`).join('');
        libelle = q.type === 'quiz' && q.numero + 1 < q.total ? 'Classement' : (q.numero + 1 < q.total ? 'Question suivante' : 'Terminer');
    } else if (e.phase === 'classement') {
        h = '<h1>Classement</h1>' + rangs(e.classement);
        libelle = 'Question suivante';
    } else if (vueBilan) {
        h = '<h1>Bilan des réponses</h1>' + e.bilan.map(b => `<h1>${b.numero + 1}. ${esc(b.texte)}</h1>` + grilleChoix(b, { resultats: true })).join('')
            + '<button class="discret" data-bilan>← Podium</button>';
    } else {
        h = `<h1>${esc(e.titre)} — terminé</h1>`
            + (e.notee ? '<h1>Podium</h1>' + podium(e.classement) + rangs(e.classement.slice(3), 3) : '<p>Merci de votre participation !</p>')
            + '<button class="discret" data-bilan>Voir le bilan →</button>';
    }

    scene.innerHTML = h;
    btn.hidden = !libelle;
    btn.textContent = libelle;
    mettreEnScene(e);
}

async function rafraichir(action, extra) {
    try {
        const e = await appeler(action || 'etat', extra);
        if (e.erreur) { FX.musique(null); scene.innerHTML = `<h1>${esc(e.erreur)}</h1>`; btn.hidden = true; return false; }
        etat = e;
        afficher(e);
    } catch (err) { /* réseau : on réessaie au tour suivant */ }
    return true;
}

btn.onclick = async () => {
    btn.disabled = true;
    await rafraichir('suivant', { attendu: etat.phase + ':' + etat.q });
    btn.disabled = false;
};
scene.onclick = e => {
    if (e.target.closest('[data-bilan]')) {
        vueBilan = !vueBilan;
        afficher(etat);
        window.scrollTo(0, 0);
        return;
    }
    const b = e.target.closest('[data-nom]');
    if (b && confirm('Exclure ' + b.dataset.nom + ' ?')) rafraichir('exclure', { nom: b.dataset.nom });
};
document.getElementById('fermer').onclick = async () => {
    if (!confirm('Fermer la partie ? Les participants et leurs scores seront effacés.')) return;
    await appeler('fermer');
    location.href = 'live.php';
};

(async function boucle() {
    if (await rafraichir()) setTimeout(boucle, 1000);
})();
</script>
</body>
</html>
