/* Sons et animations du quiz en direct.
   Tout est synthétisé (Web Audio) : aucun fichier son, aucun accès Internet. */
const FX = (() => {
    let ctx = null, sortie = null, piste = null, pisteVoulue = null;
    let muet = localStorage.getItem('live-muet') === '1';
    const bouton = document.createElement('button');

    // ── Moteur audio ─────────────────────────────────────────
    function init() {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (ctx || !Ctx) return;
        ctx = new Ctx();
        sortie = ctx.createGain();
        sortie.gain.value = muet ? 0 : 1;
        sortie.connect(ctx.destination);
        ctx.onstatechange = majBouton;
    }
    const pret = () => ctx && ctx.state === 'running' && !muet;

    /* Une note : fréquence, instant, durée, forme d'onde, volume, glissando vers « vers ». */
    function note(freq, quand, duree, forme = 'square', volume = .08, dest = sortie, vers = 0) {
        const o = ctx.createOscillator(), g = ctx.createGain();
        o.type = forme;
        o.frequency.setValueAtTime(freq, quand);
        if (vers) o.frequency.exponentialRampToValueAtTime(vers, quand + duree);
        g.gain.setValueAtTime(0, quand);
        g.gain.linearRampToValueAtTime(volume, quand + .01);
        g.gain.exponentialRampToValueAtTime(.001, quand + duree);
        o.connect(g).connect(dest);
        o.start(quand);
        o.stop(quand + duree + .02);
    }
    const hz = midi => 440 * Math.pow(2, (midi - 69) / 12);
    const suite = (notes, pas, duree, forme, volume) => notes.forEach((n, i) =>
        note(hz(n), ctx.currentTime + i * pas, duree, forme, volume));

    // ── Musiques de fond (boucles de croches, 0 = silence) ───
    const PISTES = {
        salon:    { bpm: 104, basse: [45, 0, 52, 0, 41, 0, 48, 0, 43, 0, 50, 0, 40, 0, 47, 0],
                    air:   [69, 72, 76, 0, 69, 72, 77, 0, 71, 74, 79, 0, 71, 0, 76, 74] },
        question: { bpm: 126, basse: [38, 38, 50, 38, 38, 38, 50, 38, 36, 36, 48, 36, 41, 41, 53, 43],
                    air:   [62, 0, 65, 69, 0, 65, 62, 0, 60, 0, 64, 67, 0, 69, 72, 0] },
        urgence:  { bpm: 172, basse: [38, 50, 38, 50, 39, 51, 39, 51, 40, 52, 40, 52, 41, 53, 41, 53],
                    air:   [74, 0, 74, 0, 75, 0, 75, 0, 76, 0, 76, 0, 77, 77, 77, 77] },
    };

    function arreterPiste() {
        if (!piste) return;
        clearInterval(piste.horloge);
        piste.gain.disconnect();
        piste = null;
    }

    function musique(nom) {
        pisteVoulue = nom;
        if (piste && piste.nom === nom) return;
        arreterPiste();
        if (!nom || !pret()) return;
        const p = PISTES[nom], pas = 60 / p.bpm / 2, gain = ctx.createGain();
        gain.connect(sortie);
        let i = 0, quand = ctx.currentTime + .05;
        const planifier = () => {
            if (quand < ctx.currentTime) quand = ctx.currentTime + .05;     // onglet resté en arrière-plan
            while (quand < ctx.currentTime + 1.2) {
                const b = p.basse[i % p.basse.length], a = p.air[i % p.air.length];
                if (b) note(hz(b), quand, pas * .9, 'triangle', .16, gain);
                if (a) note(hz(a), quand, pas * .8, 'square', .035, gain);
                if (i % 2 === 1) note(6000, quand, .03, 'square', .012, gain);
                quand += pas;
                i++;
            }
        };
        piste = { nom, gain, horloge: setInterval(planifier, 250) };
        planifier();
    }

    // ── Bruitages ────────────────────────────────────────────
    const EFFETS = {
        arrivee:  () => note(400, ctx.currentTime, .15, 'sine', .25, sortie, 900),
        reponse:  () => note(700, ctx.currentTime, .1, 'sine', .2, sortie, 1200),
        decompte: () => note(523, ctx.currentTime, .25, 'square', .12),
        depart:   () => note(1046, ctx.currentTime, .5, 'square', .12),
        tic:      () => note(1500, ctx.currentTime, .05, 'square', .08),
        gong:     () => { note(196, ctx.currentTime, 1.2, 'triangle', .35); note(294, ctx.currentTime, 1, 'sine', .2); },
        juste:    () => suite([72, 76, 79, 84], .09, .25, 'square', .1),
        faux:     () => { note(220, ctx.currentTime, .5, 'sawtooth', .12, sortie, 70); },
        classement: () => suite([60, 64, 67, 72, 76, 79], .08, .2, 'triangle', .2),
        marche:   () => suite([55, 62, 67], .1, .4, 'triangle', .25),
        roulement: () => { for (let i = 0; i < 28; i++) note(110 + Math.random() * 40, ctx.currentTime + i * .05, .07, 'triangle', .08 + i * .008); },
        fanfare:  () => {
            suite([67, 67, 67, 72, 0, 70, 72, 76], .16, .28, 'square', .09);
            [60, 64, 67, 72].forEach(n => note(hz(n), ctx.currentTime + 1.35, 1.6, 'triangle', .14));
        },
    };
    const son = nom => { if (pret()) EFFETS[nom](); };
    const vibrer = motif => { if (navigator.vibrate && !muet) navigator.vibrate(motif); };

    // ── Décompte 3-2-1 et dernières secondes ─────────────────
    let dernier = null;
    function surveillerChrono({ avecMusique = false } = {}) {
        setInterval(() => {
            if (!finChrono) { dernier = null; return; }                 // variables de live-commun.js
            const total = (finChrono - Date.now()) / 1000;
            const avant = total > dureeChrono;                           // encore dans « Préparez-vous »
            const n = Math.ceil(avant ? total - dureeChrono : total);
            const cle = (avant ? 'a' : 'q') + n;
            const zone = document.getElementById('decompte');
            if (avant && zone && zone.dataset.n !== String(n)) {
                zone.dataset.n = n;
                zone.innerHTML = `<span>${n}</span>`;                    // nouveau nœud = animation rejouée
            }
            if (cle === dernier || n < 1) return;
            const entreeEnJeu = !avant && dernier && dernier[0] === 'a';
            dernier = cle;
            if (avant) son('decompte');
            else if (entreeEnJeu) son('depart');
            else if (n <= 5) son('tic');
            if (!avant && avecMusique && piste && n <= 5) musique('urgence');
        }, 100);
    }

    // ── Animations ───────────────────────────────────────────

    function confettis(quantite = 150, duree = 3500) {
        const c = document.createElement('canvas');
        c.className = 'confettis';
        c.width = innerWidth;
        c.height = innerHeight;
        document.body.appendChild(c);
        const d = c.getContext('2d'), couleurs = ['#fde047', '#f87171', '#60a5fa', '#4ade80', '#f472b6', '#ffffff'];
        const grains = Array.from({ length: quantite }, () => ({
            x: Math.random() * c.width, y: -Math.random() * c.height * .8,
            vx: (Math.random() - .5) * 140, vy: 160 + Math.random() * 260,
            l: 6 + Math.random() * 8, a: Math.random() * 6, va: (Math.random() - .5) * 12,
            couleur: couleurs[Math.floor(Math.random() * couleurs.length)],
        }));
        let debut = null, precedent = null;
        requestAnimationFrame(function image(t) {
            debut ??= t;
            const dt = Math.min(.05, (t - (precedent ?? t)) / 1000);
            precedent = t;
            d.clearRect(0, 0, c.width, c.height);
            c.style.opacity = Math.min(1, (duree - (t - debut)) / 600);
            for (const g of grains) {
                g.x += g.vx * dt; g.y += g.vy * dt; g.a += g.va * dt;
                d.save();
                d.translate(g.x, g.y);
                d.rotate(g.a);
                d.fillStyle = g.couleur;
                d.fillRect(-g.l / 2, -g.l / 4, g.l, g.l / 2);
                d.restore();
            }
            if (t - debut < duree) requestAnimationFrame(image); else c.remove();
        });
    }

    /* Fait défiler les nombres des éléments [data-compte]. */
    function compter(racine) {
        racine.querySelectorAll('[data-compte]').forEach(el => {
            const cible = Number(el.dataset.compte);
            let debut = null;
            const delai = Number(el.dataset.delai || 0);
            el.textContent = 0;
            requestAnimationFrame(function image(t) {
                debut ??= t + delai;
                const p = Math.max(0, Math.min(1, (t - debut) / 900));
                el.textContent = Math.round(cible * p);
                if (p < 1 && el.isConnected) requestAnimationFrame(image);
            });
        });
    }

    // ── Bouton son ───────────────────────────────────────────
    function majBouton() {
        const bloque = !muet && (!ctx || ctx.state !== 'running');
        bouton.textContent = muet ? '🔇' : (bloque ? '🔈 Activer le son' : '🔊');
    }
    function debloquer() {
        init();
        if (!ctx) return;
        const relancer = () => { majBouton(); if (pisteVoulue && !piste) musique(pisteVoulue); };
        if (ctx.state === 'running') relancer();
        else ctx.resume().then(relancer);
    }
    bouton.className = 'son btn-clair';
    bouton.title = 'Couper / activer le son';
    bouton.onclick = () => {
        // Premier clic sur « Activer le son » : on débloque sans couper
        if (bouton.textContent.length <= 2) muet = !muet;
        localStorage.setItem('live-muet', muet ? '1' : '0');
        debloquer();
        if (sortie) sortie.gain.value = muet ? 0 : 1;
        if (muet) arreterPiste(); else if (pisteVoulue) musique(pisteVoulue);
        majBouton();
    };
    document.body.appendChild(bouton);
    // Les navigateurs n'autorisent le son qu'après un geste de l'utilisateur
    ['pointerdown', 'keydown'].forEach(ev => document.addEventListener(ev, e => { if (e.target !== bouton) debloquer(); }));
    init();
    majBouton();

    return { son, musique, vibrer, confettis, compter, surveillerChrono };
})();
