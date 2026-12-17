/* Outils partagés par l'écran formateur et la page participant. */
const FORMES = ['▲', '◆', '●', '■', '★', '✚'];

const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/* Grille des réponses. options : cliquable, choisis (indices), resultats (bool). */
function grilleChoix(q, options = {}) {
    const choisis = options.choisis || [];
    return '<div class="choix">' + q.choix.map((t, i) => {
        const tag = options.cliquable ? 'button' : 'div';
        const juste = q.justes && q.justes.includes(i);
        const faux = options.resultats && q.type === 'quiz' && !juste;
        return `<${tag} class="c${i}${choisis.includes(i) ? ' choisi' : ''}${faux ? ' faux' : ''}" data-i="${i}">`
            + `<span class="forme">${FORMES[i]}</span><span>${esc(t)}${options.resultats && juste ? ' ✓' : ''}</span>`
            + (options.resultats && q.votes ? `<span class="votes">${q.votes[i]}</span>` : '')
            + `</${tag}>`;
    }).join('') + '</div>';
}

/* Barre de temps : se met à jour localement entre deux interrogations du serveur. */
let finChrono = 0, dureeChrono = 1;
function reglerChrono(etat) {
    if (etat.phase !== 'question') { finChrono = 0; return; }
    finChrono = Date.now() + (etat.attente + etat.reste) * 1000;
    dureeChrono = etat.question.duree;
}
setInterval(() => {
    const barre = document.getElementById('temps'), sec = document.getElementById('secondes');
    if (!barre || !finChrono) return;
    const reste = Math.max(0, Math.min(dureeChrono, (finChrono - Date.now()) / 1000));
    barre.style.width = (100 * reste / dureeChrono) + '%';
    if (sec) sec.textContent = Math.ceil(reste);
}, 100);
