// Détail d'un miroir : sélection de fichiers (gardée d'un dossier à l'autre) et commande exacte
// pour en tirer une copie. Rien n'est lancé : la commande est à copier dans un terminal.
(() => {
    'use strict';

    const data = JSON.parse(document.getElementById('donnees').textContent);
    const form = document.getElementById('form-deballer');
    const commande = document.getElementById('commande');
    const plusTard = document.getElementById('plus-tard');
    const annonce = document.getElementById('annonce');
    const parent = document.getElementById('parent');
    const nom = document.getElementById('nom');
    const listeSelection = document.getElementById('liste-selection');

    // --- Stockage facultatif : navigation privée ou stockage bloqué ne doivent rien casser ---
    const lire = (cle, defaut) => { try { return JSON.parse(sessionStorage.getItem(cle)) ?? defaut; } catch { return defaut; } };
    const ecrire = (cle, valeur) => { try { sessionStorage.setItem(cle, JSON.stringify(valeur)); } catch { /* sans mémoire */ } };

    // Sélection par miroir et par version : un chemin n'existe pas forcément dans une autre version.
    const selection = new Set(lire(data.cle, []));
    // Destination gardée le temps de parcourir les dossiers : le parent pour le miroir, le nom
    // pour la version (il la porte souvent).
    const CLE_PARENT = `miroirs.parent.${data.miroir}`;
    const CLE_NOM = `miroirs.nom.${data.cle}`;

    function annoncer(msg) {
        // Vider puis réécrire : un message identique est relu par les lecteurs d'écran.
        annonce.textContent = '';
        setTimeout(() => { annonce.textContent = msg; }, 50);
    }

    // --- Shell ---
    // Tout argument libre passe entre apostrophes ; une apostrophe devient '\''.
    const q = s => `'${String(s).replace(/'/g, "'\\''")}'`;
    // « ~/x » ne s'étend pas entre apostrophes : on le réécrit en "$HOME"/'x'.
    const cheminShell = p => p === '~' ? '"$HOME"' : p.startsWith('~/') ? `"$HOME"/${q(p.slice(2))}` : q(p);

    // --- Validation de la destination ---
    function erreurChamp(champ, message) {
        const zone = document.getElementById(`erreur-${champ.id}`);
        zone.textContent = message;
        if (message) champ.setAttribute('aria-invalid', 'true');
        else champ.removeAttribute('aria-invalid');
        return !message;
    }

    function verifier() {
        const p = parent.value.trim();
        const n = nom.value.trim();
        const okParent = erreurChamp(parent,
            !p ? 'Indiquer le dossier parent.' :
            !(p.startsWith('/') || p === '~' || p.startsWith('~/')) ? 'Le chemin doit commencer par / ou ~/.' : '');
        const okNom = erreurChamp(nom,
            !n ? 'Indiquer un nom de dossier.' :
            n.includes('/') || n === '.' || n === '..' ? 'Un nom seul, sans barre oblique.' : '');
        return okParent && okNom;
    }

    // --- Commande ---
    const mode = () => form.elements.mode.value;

    function construire() {
        const estGit = mode() === 'git';
        document.getElementById('options-git').hidden = !estGit;
        document.getElementById('options-fichiers').hidden = estGit;

        const enSelection = !estGit && form.elements.portee.value === 'selection';
        const selectionVide = enSelection && selection.size === 0;
        document.getElementById('erreur-selection').hidden = !selectionVide;

        plusTard.textContent = '';
        if (!verifier() || selectionVide) {
            commande.value = '';
            return;
        }

        const p = parent.value.trim().replace(/(.)\/+$/, '$1');
        const dest = cheminShell(`${p}/${nom.value.trim()}`);
        const miroir = q(data.miroir);
        const lignes = [];

        if (estGit) {
            const court = form.elements.historique.value === 'court';
            // --depth n'agit qu'à travers un transport : file:// au lieu du chemin seul.
            lignes.push(`git clone ${court ? '--depth 1 ' : ''}--branch ${q(data.court)} ${court ? q(`file://${data.miroir}`) : miroir} ${dest}`);
            if (form.elements.sousmodules?.checked) {
                // Chaque sous-module est redirigé vers son miroir local (owner__repo.git) avant d'être récupéré.
                lignes.push(`git -C ${dest} submodule init`);
                lignes.push(`git -C ${dest} config --get-regexp '^submodule\\..*\\.url$' | while read -r cle url; do nom=$(echo "$url" | sed -E 's#^(https?://github\\.com/|git@github\\.com:)##; s#\\.git$##; s#/#__#'); git -C ${dest} config "$cle" ${q(`${data.modulesDir}/`)}"$nom.git"; done`);
                lignes.push(`git -C ${dest} -c protocol.file.allow=always submodule update`);
            }
            plusTard.textContent = data.estTag
                ? `Version figée sur le tag ${data.court} : pas de mise à jour à faire.`
                : `Plus tard, après une mise à jour du miroir : git -C ${dest} pull --ff-only`;
        } else {
            // Extraction figée sur le commit affiché, puis un fichier .miroir qui dit d'où elle vient :
            // la page s'en sert pour signaler une extraction en retard.
            const chemins = enSelection ? ` -- ${[...selection].sort().map(q).join(' ')}` : '';
            lignes.push(`mkdir -p ${cheminShell(p)} && mkdir ${dest}`);
            lignes.push(`git -C ${miroir} archive ${data.commit}${chemins} | tar -x -C ${dest}`);
            lignes.push(`printf '%s\\n' ${q(`miroir=${data.miroir}`)} ${q(`ref=${data.ref}`)} ${q(`version=${data.court}`)} ${q(`commit=${data.commit}`)} > ${dest}/.miroir`);
            plusTard.textContent = 'Pas de mise à jour pour des fichiers seuls : en tirer de nouveaux quand le miroir a avancé.';
        }
        // Une étape qui échoue arrête la suite : jamais de sous-modules sur un clone raté.
        commande.value = lignes.join(' && \\\n');
        ecrire(CLE_PARENT, parent.value);
        ecrire(CLE_NOM, nom.value);
    }

    // --- Sélection ---
    function majSelection() {
        ecrire(data.cle, [...selection]);
        const n = selection.size;
        document.getElementById('nb-selection').textContent = `${n} élément${n > 1 ? 's' : ''}`;
        listeSelection.replaceChildren(...[...selection].sort().map(chemin => {
            const li = document.createElement('li');
            const code = document.createElement('code');
            code.textContent = chemin;
            const retirer = document.createElement('button');
            retirer.type = 'button';
            retirer.className = 'retirer';
            retirer.dataset.chemin = chemin;
            retirer.textContent = 'Retirer';
            retirer.setAttribute('aria-label', `Retirer ${chemin} de la sélection`);
            li.append(code, ' ', retirer);
            return li;
        }));
        document.querySelectorAll('.choix-chemin').forEach(c => { c.checked = selection.has(c.value); });
        construire();
    }

    document.querySelectorAll('.choix-chemin').forEach(c => c.addEventListener('change', () => {
        c.checked ? selection.add(c.value) : selection.delete(c.value);
        // Cocher un élément, c'est vouloir des fichiers choisis : on bascule le mode, et on le dit.
        const bascule = c.checked && (mode() !== 'fichiers' || form.elements.portee.value !== 'selection');
        if (c.checked) {
            form.elements.mode.value = 'fichiers';
            form.elements.portee.value = 'selection';
        }
        majSelection();
        annoncer(`${c.value} ${c.checked ? 'ajouté à' : 'retiré de'} la sélection, ${selection.size} élément${selection.size > 1 ? 's' : ''}`
            + (bascule ? ', mode Fichiers seuls, sélection' : ''));
    }));

    listeSelection.addEventListener('click', e => {
        const btn = e.target.closest('.retirer');
        if (!btn) return;
        // Le bouton disparaît : le focus passe à l'élément qui prend sa place (ou au dernier), et au
        // choix « Seulement la sélection » si la liste est vide.
        const rang = [...listeSelection.querySelectorAll('.retirer')].indexOf(btn);
        selection.delete(btn.dataset.chemin);
        majSelection();
        annoncer(`${btn.dataset.chemin} retiré de la sélection`);
        const restants = listeSelection.querySelectorAll('.retirer');
        (restants[Math.min(rang, restants.length - 1)] ?? form.elements.portee[1]).focus();
    });

    // --- Copie ---
    async function copier(texte, quoi) {
        try {
            await navigator.clipboard.writeText(texte);
            annoncer(`${quoi} copiée`);
        } catch {
            annoncer('Copie impossible : sélectionner le texte à la main');
        }
    }
    // Sans commande, le focus va sur la cause : un champ invalide, sinon la sélection vide.
    document.getElementById('copier-commande').addEventListener('click', () => {
        if (commande.value) return copier(commande.value, 'Commande');
        const champ = form.querySelector('[aria-invalid="true"]');
        if (champ) {
            champ.focus();
            annoncer(`Pas de commande : ${document.getElementById(`erreur-${champ.id}`).textContent}`);
        } else {
            form.elements.portee[1].focus();
            annoncer('Pas de commande : la sélection est vide');
        }
    });
    document.querySelectorAll('.copier').forEach(b => b.addEventListener('click', () => {
        copier(document.getElementById(b.dataset.cible).textContent, 'Commande');
    }));

    // --- Démarrage ---
    // Nom par défaut : le dépôt, suivi de la version si ce n'est pas la branche par défaut.
    parent.value = lire(CLE_PARENT, '') || data.copiesDir;
    nom.value = lire(CLE_NOM, '') || (data.defaut ? data.depot : `${data.depot}-${data.court.replace(/[^A-Za-z0-9._-]+/g, '-')}`);
    form.addEventListener('input', construire);
    form.addEventListener('change', construire);
    form.addEventListener('submit', e => e.preventDefault());
    majSelection();
})();
