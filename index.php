<?php
/*
 * Miroirs locaux des dépôts mis en favori (starred) sur GitHub.
 *
 * Invariant : cette page ne fait que lire et n'écrit rien (Apache tourne en www-data) ; elle
 * produit les commandes que l'utilisateur copie et lance lui-même. Côté serveur : l'état des
 * miroirs (miroirs/*.git, voir lib.php). Côté navigateur : la liste des favoris, lue sur l'API
 * publique de GitHub (sans token) et gardée en cache dans localStorage. Le détail d'un miroir et
 * les commandes pour le déballer sont sur projet.php.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

/**
 * État des miroirs : clé "owner/repo" en minuscules (GitHub ignore la casse).
 *
 * @return array<string, array<string, mixed>>
 */
function etat_local(): array {
    $etat = [];
    $noms = is_dir(MIROIRS_DIR) ? @scandir(MIROIRS_DIR) : false;
    if ($noms === false) {
        return $etat;
    }
    foreach ($noms as $nom) {
        if (!preg_match(NOM_MIROIR, $nom, $m) || !is_dir(MIROIRS_DIR . '/' . $nom)) {
            continue;
        }
        $chemin = MIROIRS_DIR . '/' . $nom;
        $synchro = synchro_miroir($chemin);
        $etat[strtolower($m[1] . '/' . $m[2])] = [
            'nom'     => $m[1] . '/' . $m[2],
            'dossier' => $nom,
            'synchro' => $synchro ? date(DATE_ATOM, $synchro) : null,
            'taille'  => taille_dossier($chemin),
        ];
    }
    return $etat;
}

// Compte suivi : paramètre ?user=, jamais écrit dans le code (rien ne relie le dépôt à un
// compte). Format GitHub : 1 à 39 caractères, lettres, chiffres et tirets non initiaux.
$user = $_GET['user'] ?? '';
if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/', $user)) {
    $user = null;
}

$probleme = probleme_dossier();

$donnees = [
    'user'     => $user,
    'reposDir' => MIROIRS_DIR,
    'local'    => (object) etat_local(),
];
?><!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Miroirs des favoris GitHub</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header>
    <h1>Miroirs des favoris GitHub</h1>
<?php if ($user === null): ?>
</header>
<main>
    <!-- Sans compte valide : seul ce formulaire. Mettre ensuite la page en favori avec ?user=. -->
    <form method="get">
        <?php if (isset($_GET['user'])): ?>
            <p id="erreur-user" class="erreur">Nom de compte GitHub invalide.</p>
        <?php endif; ?>
        <label for="user">Compte GitHub dont suivre les favoris (obligatoire)</label>
        <!-- Après un envoi invalide, le focus revient dans le champ : l'erreur liée est lue aussitôt. -->
        <input type="text" id="user" name="user" required autocomplete="username" spellcheck="false"
            <?= isset($_GET['user']) ? 'aria-invalid="true" aria-describedby="erreur-user" autofocus' : '' ?>>
        <button type="submit">Afficher</button>
    </form>
</main>
</body>
</html>
<?php return; endif; ?>
    <p>Favoris de <a href="https://github.com/<?= htmlspecialchars($user) ?>?tab=stars"><?= htmlspecialchars($user) ?></a>,
        copiés dans <code><?= h(MIROIRS_DIR) ?></code><?= RACINE_CONFIGUREE ? ' (config.php)' : '' ?>.
        La page ne lance rien : elle donne les commandes à copier. « Voir le projet » permet d'en
        tirer une copie utilisable, entière ou en partie.</p>
    <?php if ($probleme): ?>
        <p class="erreur" role="alert"><?= htmlspecialchars($probleme) ?></p>
    <?php endif; ?>
</header>

<main>
    <h2 id="titre-liste">Favoris</h2>
    <!-- Filtre au fil de la frappe ; le nombre de résultats est annoncé par la zone #annonce. -->
    <div class="recherche" role="search">
        <label for="recherche">Rechercher un favori</label>
        <input type="search" id="recherche" autocomplete="off" spellcheck="false" aria-describedby="aide-recherche">
        <span id="aide-recherche" class="discret">Nom, description, langage ou licence. Plusieurs mots : tous doivent y être.</span>
    </div>
    <div class="barre">
        <button type="button" id="actualiser">Actualiser depuis GitHub</button>
        <span id="source" class="discret"></span>
        <label for="tri">Trier par</label>
        <select id="tri">
            <option value="push">Dernier push GitHub</option>
            <option value="statut">Statut</option>
            <option value="nom">Nom</option>
            <option value="taille">Taille GitHub</option>
        </select>
        <label><input type="checkbox" id="complet"> Descriptions complètes</label>
        <!-- Affichage en lignes par défaut ; le choix est gardé dans le navigateur. -->
        <fieldset class="choix">
            <legend>Affichage</legend>
            <label><input type="radio" name="vue" value="lignes" checked> Lignes</label>
            <label><input type="radio" name="vue" value="cartes"> Cartes</label>
        </fieldset>
    </div>
    <!-- Une case par statut : cochée = tout le groupe sélectionné, mixte = une partie. Remplie par app.js. -->
    <fieldset class="choix groupes">
        <legend>Sélection groupée</legend>
        <span id="groupes"></span>
    </fieldset>
    <p id="annonce" class="annonce" role="status" aria-live="polite"></p>

    <!-- Zone à hauteur bornée qui défile seule : les commandes de la sélection restent à portée
         sous la liste. Focusable pour défiler au clavier. -->
    <div id="zone" class="zone" role="region" aria-labelledby="titre-liste" tabindex="0">
        <p>Chargement…</p>
    </div>

    <section aria-labelledby="titre-selection" class="panneau-selection">
        <h2 id="titre-selection">Commandes de la sélection</h2>
        <p class="discret" id="aide-selection">Cocher des dépôts dans la liste, un par un ou par groupe. Une commande par ligne, à coller dans un terminal.</p>
        <textarea id="selection" rows="6" readonly aria-labelledby="titre-selection" aria-describedby="aide-selection"></textarea>
        <button type="button" id="copier-selection">Copier la sélection</button>
        <span id="compte" class="discret"></span>
    </section>

    <section aria-labelledby="titre-notes">
        <h2 id="titre-notes">À savoir</h2>
        <ul>
            <li>Mise à jour sans <code>--prune</code> : une branche supprimée sur GitHub reste dans la copie.
                Un force-push, lui, remplace la branche locale.</li>
            <li>Un miroir copie aussi les références des pull requests (<code>refs/pull/*</code>) : la copie
                peut dépasser la taille annoncée par GitHub.</li>
            <li>Statut « Hors favoris » : copie locale dont le dépôt n'est plus dans tes favoris, mais
                existe toujours sur GitHub.</li>
            <li>Statut « Disparu de GitHub » : dépôt supprimé ou passé en privé (GitHub ne dit pas lequel).
                Plus aucune mise à jour n'est proposée : la copie locale est à conserver.</li>
        </ul>
    </section>
</main>

<script type="application/json" id="donnees"><?= json_encode($donnees, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
<script src="app.js"></script>
</body>
</html>
