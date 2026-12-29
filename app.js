// Miroirs des favoris : croise la liste GitHub (navigateur, cache localStorage) avec l'état des
// copies locales fourni par index.php, et produit les commandes à lancer à la main.
(() => {
    'use strict';

    const data      = JSON.parse(document.getElementById('donnees').textContent);
    const CACHE_KEY = `miroirs.starred.${data.user}.v1`;
    const NOM_SUR   = /^[A-Za-z0-9._-]+$/;

    const zone      = document.getElementById('zone');
    const groupes   = document.getElementById('groupes');
    const compte    = document.getElementById('compte');
    const tri       = document.getElementById('tri');
    const annonce   = document.getElementById('annonce');
    const source    = document.getElementById('source');
    const selection = document.getElementById('selection');
    const coches    = new Set();

    const VUE_KEY   = 'miroirs.vue';

    // Existence sur GitHub des dépôts hors favoris, gardée un jour. Ne dépend pas du compte suivi.
    const EXISTENCE_KEY   = 'miroirs.existence.v1';
    const EXISTENCE_DUREE = 24 * 3600 * 1000;
    // Borne par passage : un compte sans rapport avec les copies ne doit pas vider le quota.
    const EXISTENCE_MAX   = 20;
    const existence = JSON.parse(localStorage.getItem(EXISTENCE_KEY) ?? '{}');

    let favoris = [];
    // Toutes les lignes, dans l'ordre du tri : sert à la sélection, qui survit au filtre.
    let toutes = [];
    // Lignes affichées après la recherche : les groupes n'agissent que sur elles.
    let courant = [];
    const recherche = document.getElementById('recherche');

    // --- Formatage ---
    const fmtDate = iso => iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'medium', timeStyle: 'short' }) : '';
    function fmtTaille(octets) {
        if (octets == null) return '';
        const unites = ['o', 'Ko', 'Mo', 'Go'];
        let v = octets, i = 0;
        while (v >= 1024 && i < unites.length - 1) { v /= 1024; i++; }
        return `${v.toLocaleString('fr-FR', { maximumFractionDigits: i ? 1 : 0 })} ${unites[i]}`;
    }
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function annoncer(msg) {
        // Vider puis réécrire : un message identique est relu par les lecteurs d'écran.
        annonce.textContent = '';
        setTimeout(() => { annonce.textContent = msg; }, 50);
    }

    // --- GitHub ---
    // API publique sans token : 60 requêtes / heure, d'où le cache et l'actualisation à la demande.
    async function chargerGithub() {
        const tous = [];
        for (let page = 1; ; page++) {
            const r = await fetch(`https://api.github.com/users/${encodeURIComponent(data.user)}/starred?per_page=100&page=${page}`,
                { headers: { Accept: 'application/vnd.github+json' } });
            if (!r.ok) {
                const reset = r.headers.get('X-RateLimit-Reset');
                const quand = reset ? ` (quota rétabli vers ${fmtDate(new Date(reset * 1000).toISOString())})` : '';
                throw new Error(`GitHub a répondu ${r.status}${quand}`);
            }
            const lot = await r.json();
            tous.push(...lot.map(d => ({
                nom: d.full_name, url: d.html_url, description: d.description, langage: d.language,
                etoiles: d.stargazers_count, push: d.pushed_at, taille: d.size * 1024,
                archive: d.archived, licence: d.license?.spdx_id ?? null, clone: d.clone_url,
            })));
            if (lot.length < 100) break;
        }
        const cache = { date: new Date().toISOString(), favoris: tous };
        localStorage.setItem(CACHE_KEY, JSON.stringify(cache));
        return cache;
    }

    // Demande à GitHub si les dépôts hors favoris existent encore, et rend le nombre de disparus.
    // Seuls 404 (supprimé ou privé, GitHub ne distingue pas) et 451 (retrait légal) valent
    // disparition : une panne ou un quota épuisé ne prouve rien et garde la dernière réponse connue.
    async function verifierExistence(forcer = false) {
        const perime = nom => forcer || !(Date.now() - new Date(existence[nom]?.date) < EXISTENCE_DUREE);
        const orphelins = toutes.filter(l => l.horsFavoris).map(l => l.nom);
        for (const nom of orphelins.filter(perime).slice(0, EXISTENCE_MAX)) {
            try {
                const r = await fetch(`https://api.github.com/repos/${nom}`, { headers: { Accept: 'application/vnd.github+json' } });
                const disparu = r.status === 404 || r.status === 451;
                if (!r.ok && !disparu) break;
                existence[nom] = { disparu, date: new Date().toISOString() };
            } catch {
                break;
            }
        }
        localStorage.setItem(EXISTENCE_KEY, JSON.stringify(existence));
        // Pas de nouveau rendu si rien ne change : il ferait perdre le focus dans la liste.
        if (toutes.some(l => l.horsFavoris && (l.statut.cle === 'disparu') !== !!existence[l.nom]?.disparu)) rendre();
        return toutes.filter(l => l.statut.cle === 'disparu').length;
    }

    // --- Lignes : favoris + copies locales orphelines ---
    function lignes() {
        const local = { ...data.local };
        const res = favoris.map(f => {
            const cle = f.nom.toLowerCase();
            const loc = local[cle] ?? null;
            delete local[cle];
            return { ...f, local: loc };
        });
        // Copie locale sans favori correspondant : on la montre pour ne pas l'oublier.
        Object.values(local).forEach(loc => res.push({ nom: loc.nom, url: `https://github.com/${loc.nom}`, local: loc, horsFavoris: true }));
        return res.map(l => ({ ...l, statut: statut(l) }));
    }

    function statut(l) {
        if (l.horsFavoris && existence[l.nom]?.disparu) return { cle: 'disparu', ordre: 0, texte: 'Disparu de GitHub' };
        if (l.horsFavoris) return { cle: 'hors', ordre: 1, texte: 'Hors favoris' };
        if (!l.local) return { cle: 'absent', ordre: 2, texte: 'Pas de copie' };
        if (!l.local.synchro || new Date(l.push) > new Date(l.local.synchro)) return { cle: 'retard', ordre: 3, texte: 'En retard' };
        return { cle: 'ok', ordre: 4, texte: 'À jour' };
    }

    // Commande à lancer : clone miroir la première fois, mise à jour ensuite (sans --prune).
    // Rien pour un dépôt disparu : git échouerait, en demandant au passage un identifiant.
    function commande(l) {
        if (l.statut.cle === 'disparu') return null;
        const [owner, repo] = l.nom.split('/');
        if (!NOM_SUR.test(owner ?? '') || !NOM_SUR.test(repo ?? '')) return null;
        // Chemin entre apostrophes pour le shell ; une apostrophe du chemin devient '\''.
        const cible = `'${`${data.reposDir}/${owner}__${repo}.git`.replace(/'/g, "'\\''")}'`;
        if (l.horsFavoris || l.local) return `git -C ${cible} remote update`;
        return `git clone --mirror https://github.com/${owner}/${repo}.git ${cible}`;
    }

    const TRIS = {
        push:   (a, b) => (b.push ?? '').localeCompare(a.push ?? ''),
        statut: (a, b) => a.statut.ordre - b.statut.ordre || (b.push ?? '').localeCompare(a.push ?? ''),
        nom:    (a, b) => a.nom.localeCompare(b.nom, 'fr', { sensitivity: 'base' }),
        taille: (a, b) => (b.taille ?? 0) - (a.taille ?? 0),
    };

    // Groupes de sélection, dans l'ordre d'urgence. « Tout » regroupe chaque ligne qui a une commande.
    const GROUPES = [
        { cle: 'tout',   texte: 'Tout' },
        { cle: 'retard', texte: 'En retard' },
        { cle: 'absent', texte: 'Pas de copie' },
        { cle: 'hors',   texte: 'Hors favoris' },
        { cle: 'ok',     texte: 'À jour' },
    ];

    const vue = () => document.querySelector('input[name="vue"]:checked').value;

    // --- Fragments communs aux deux affichages ---
    // Un dépôt disparu perd son lien, qui mènerait à une page 404.
    const lienNom = l => l.statut.cle === 'disparu' ? esc(l.nom) : `<a href="${esc(l.url)}" target="_blank" rel="noopener">${esc(l.nom)}<span class="sr-only"> (nouvel onglet)</span><span aria-hidden="true"> ↗</span></a>`;

    // Infos et lien vers les commits sur une seule ligne, pour garder des lignes basses.
    function infos(l) {
        const morceaux = [l.langage, l.licence, l.etoiles != null ? `${l.etoiles.toLocaleString('fr-FR')} étoiles` : null, l.archive ? 'archivé' : null]
            .filter(Boolean).map(esc);
        if (l.push) {
            morceaux.push(`<a href="${esc(l.url)}/commits" target="_blank" rel="noopener">Derniers commits<span class="sr-only"> de ${esc(l.nom)} (nouvel onglet)</span><span aria-hidden="true"> ↗</span></a>`);
        }
        return morceaux.length ? `<p class="discret">${morceaux.join(' · ')}</p>` : '';
    }

    // Description bornée à deux lignes, sauf si « Descriptions complètes » est cochée (classe sur la zone).
    const desc = l => l.description ? `<p class="desc">${esc(l.description)}</p>` : '';

    const coche = (l, cmd) => cmd
        ? `<input type="checkbox" class="coche" data-cmd="${esc(cmd)}" aria-label="Sélectionner ${esc(l.nom)}" ${coches.has(cmd) ? 'checked' : ''}>`
        : '';
    const datePush  = l => l.push ? `<time datetime="${esc(l.push)}">${esc(fmtDate(l.push))}</time>` : '';
    const dateCopie = l => l.local?.synchro ? `<time datetime="${esc(l.local.synchro)}">${esc(fmtDate(l.local.synchro))}</time>` : (l.local ? 'inconnue' : '');
    const tailles   = l => [l.taille, l.local?.taille].filter(t => t != null).map(t => esc(fmtTaille(t))).join(' / ');
    const badge     = l => `<span class="statut statut--${l.statut.cle}">${esc(l.statut.texte)}</span>`;
    const blocCmd   = (l, cmd, id) => (cmd
        ? `<code id="${id}">${esc(cmd)}</code>
           <button type="button" class="copier" data-cible="${id}" aria-label="Copier la commande de ${esc(l.nom)}">Copier</button>`
        : (l.statut.cle === 'disparu' ? '<p class="discret">Plus de mise à jour possible, copie à conserver.</p>' : 'Nom invalide')) + voir(l);
    // Un miroir présent se consulte et se déballe sur projet.php ; le compte suit pour le retour.
    const voir = l => l.local
        ? `<a class="voir" href="projet.php?d=${encodeURIComponent(l.local.dossier)}&amp;user=${encodeURIComponent(data.user)}">Voir le projet<span class="sr-only"> ${esc(l.nom)}</span></a>`
        : '';

    function rendreLignes(liste) {
        return `<table>
            <caption>Favoris et état de leur copie locale</caption>
            <thead><tr>
                <th scope="col"><span class="sr-only">Sélection</span></th>
                <th scope="col">Dépôt</th>
                <th scope="col">Description</th>
                <th scope="col">Dernier push GitHub</th>
                <th scope="col">Dernière copie locale</th>
                <th scope="col">Taille GitHub / locale</th>
                <th scope="col">Statut</th>
                <th scope="col">Commande</th>
            </tr></thead>
            <tbody>${liste.map((l, i) => `<tr>
                <td>${coche(l, l.cmd)}</td>
                <th scope="row" class="col-nom">${lienNom(l)}</th>
                <td>${desc(l)}${infos(l)}</td>
                <td>${datePush(l)}</td>
                <td>${dateCopie(l)}</td>
                <td>${tailles(l)}</td>
                <td>${badge(l)}</td>
                <td class="col-cmd">${blocCmd(l, l.cmd, `cmd-${i}`)}</td>
            </tr>`).join('')}</tbody>
        </table>`;
    }

    // Cartes : mêmes données, en liste de titres h3 pour naviguer d'un dépôt à l'autre.
    function rendreCartes(liste) {
        return `<ul class="cartes">${liste.map((l, i) => `<li class="carte">
            <div class="carte__tete">
                ${coche(l, l.cmd)}
                <h3>${lienNom(l)}</h3>
                ${badge(l)}
            </div>
            ${desc(l)}${infos(l)}
            <dl>
                <dt>Dernier push GitHub</dt><dd>${datePush(l) || 'inconnu'}</dd>
                <dt>Dernière copie locale</dt><dd>${dateCopie(l) || 'aucune'}</dd>
                <dt>Taille GitHub / locale</dt><dd>${tailles(l) || 'inconnue'}</dd>
            </dl>
            <div class="col-cmd">${blocCmd(l, l.cmd, `cmd-${i}`)}</div>
        </li>`).join('')}</ul>`;
    }

    // Texte comparable : minuscules, sans accents, pour qu'« eclair » trouve « éclair ».
    const plat = s => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

    // Chaque mot cherché doit apparaître quelque part dans le nom, la description, le langage ou la licence.
    function filtrer(liste) {
        const mots = plat(recherche.value).split(/\s+/).filter(Boolean);
        if (!mots.length) return liste;
        return liste.filter(l => {
            const texte = plat([l.nom, l.description, l.langage, l.licence].join(' '));
            return mots.every(m => texte.includes(m));
        });
    }

    function rendre() {
        toutes = lignes().sort(TRIS[tri.value]).map(l => ({ ...l, cmd: commande(l) }));
        courant = filtrer(toutes);
        // Une commande qui n'existe plus (dépôt copié depuis, retiré des favoris) sort de la sélection.
        const valides = new Set(toutes.map(l => l.cmd).filter(Boolean));
        [...coches].forEach(c => { if (!valides.has(c)) coches.delete(c); });

        zone.innerHTML = courant.length
            ? (vue() === 'cartes' ? rendreCartes(courant) : rendreLignes(courant))
            : `<p>${toutes.length ? 'Aucun favori ne correspond à la recherche.' : 'Aucun favori ni copie locale.'}</p>`;
        rendreGroupes();
        majSelection();
    }

    const membres = cle => courant.filter(l => l.cmd && (cle === 'tout' || l.statut.cle === cle)).map(l => l.cmd);

    // Les cases de groupe sont recréées à chaque rendu (les effectifs changent), puis synchronisées.
    function rendreGroupes() {
        groupes.innerHTML = GROUPES.map(g => {
            const n = membres(g.cle).length;
            return `<label><input type="checkbox" class="groupe" value="${g.cle}" ${n ? '' : 'disabled'}> ${esc(g.texte)} (${n})</label>`;
        }).join('');
        majGroupes();
    }

    // État d'une case de groupe : cochée si tout le groupe l'est, mixte si une partie seulement.
    function majGroupes() {
        groupes.querySelectorAll('.groupe').forEach(c => {
            const cmds = membres(c.value);
            const pris = cmds.filter(x => coches.has(x)).length;
            c.checked = cmds.length > 0 && pris === cmds.length;
            c.indeterminate = pris > 0 && pris < cmds.length;
        });
    }

    // Sélection dans l'ordre de la liste affichée, pas dans l'ordre des clics.
    function majSelection() {
        const cmds = toutes.map(l => l.cmd).filter(c => c && coches.has(c));
        selection.value = cmds.join('\n');
        compte.textContent = `${cmds.length} dépôt${cmds.length > 1 ? 's' : ''} sélectionné${cmds.length > 1 ? 's' : ''}`;
    }

    async function copier(texte, quoi) {
        try {
            await navigator.clipboard.writeText(texte);
            annoncer(`${quoi} copiée`);
        } catch {
            annoncer('Copie impossible : sélectionner le texte à la main');
        }
    }

    // --- Événements ---
    zone.addEventListener('change', e => {
        if (!e.target.classList.contains('coche')) return;
        e.target.checked ? coches.add(e.target.dataset.cmd) : coches.delete(e.target.dataset.cmd);
        majGroupes();
        majSelection();
    });
    // Case de groupe : tout ajouter ou tout retirer, sans re-rendu pour ne pas perdre le défilement.
    groupes.addEventListener('change', e => {
        if (!e.target.classList.contains('groupe')) return;
        const cmds = membres(e.target.value);
        cmds.forEach(c => e.target.checked ? coches.add(c) : coches.delete(c));
        zone.querySelectorAll('.coche').forEach(c => { c.checked = coches.has(c.dataset.cmd); });
        majGroupes();
        majSelection();
        annoncer(compte.textContent);
    });
    document.querySelectorAll('input[name="vue"]').forEach(r => r.addEventListener('change', () => {
        localStorage.setItem(VUE_KEY, vue());
        rendre();
    }));
    const complet = document.getElementById('complet');
    const DESC_KEY = 'miroirs.descriptions';
    const majComplet = () => zone.classList.toggle('desc-complete', complet.checked);
    complet.checked = localStorage.getItem(DESC_KEY) === '1';
    majComplet();
    complet.addEventListener('change', () => {
        localStorage.setItem(DESC_KEY, complet.checked ? '1' : '0');
        majComplet();
    });
    zone.addEventListener('click', e => {
        const btn = e.target.closest('.copier');
        if (btn) copier(document.getElementById(btn.dataset.cible).textContent, 'Commande');
    });
    document.getElementById('copier-selection').addEventListener('click', () => {
        if (selection.value) copier(selection.value, 'Sélection');
        else annoncer('Aucun dépôt sélectionné');
    });
    tri.addEventListener('change', rendre);

    // Recherche : rendu à chaque frappe (quelques dizaines de lignes), annonce du nombre une fois
    // la frappe posée, pour ne pas couper la lecture à chaque lettre.
    let attente;
    recherche.addEventListener('input', () => {
        rendre();
        clearTimeout(attente);
        attente = setTimeout(() => {
            const n = courant.length;
            annoncer(recherche.value.trim() ? `${n} favori${n > 1 ? 's' : ''} sur ${toutes.length}` : `${n} favoris`);
        }, 600);
    });

    async function actualiser() {
        annoncer('Lecture des favoris sur GitHub…');
        let lus = false;
        try {
            const cache = await chargerGithub();
            favoris = cache.favoris;
            source.textContent = `Favoris lus le ${fmtDate(cache.date)}`;
            annoncer(`${favoris.length} favoris chargés`);
            lus = true;
        } catch (err) {
            annoncer(`Échec : ${err.message}. Données en cache conservées.`);
        }
        rendre();
        // Sans liste à jour, toutes les copies passeraient pour orphelines : ne rien vérifier.
        if (!lus) return;
        const n = await verifierExistence(true);
        if (n) annoncer(`${favoris.length} favoris chargés, ${n} copie${n > 1 ? 's' : ''} d'un dépôt disparu de GitHub`);
    }
    document.getElementById('actualiser').addEventListener('click', actualiser);

    // Démarrage : la vue gardée, puis le cache s'il existe, sinon un premier appel à GitHub.
    const vueGardee = document.querySelector(`input[name="vue"][value="${localStorage.getItem(VUE_KEY) === 'cartes' ? 'cartes' : 'lignes'}"]`);
    vueGardee.checked = true;
    const cache = JSON.parse(localStorage.getItem(CACHE_KEY) ?? 'null');
    if (cache) {
        favoris = cache.favoris;
        source.textContent = `Favoris lus le ${fmtDate(cache.date)} (cache)`;
        rendre();
        verifierExistence();
    } else {
        actualiser();
    }
})();
