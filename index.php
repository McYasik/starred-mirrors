<?php
/*
 * Miroirs locaux des dépôts mis en favori (starred) sur GitHub.
 *
 * Invariant : cette page ne fait que lire. Elle ne lance jamais git et n'écrit rien (Apache
 * tourne en www-data) ; elle produit les commandes que l'utilisateur copie et lance lui-même.
 * Côté serveur : l'état des copies locales (repos/*.git). Côté navigateur : la liste des favoris,
 * lue sur l'API publique de GitHub (sans token) et gardée en cache dans localStorage.
 */

declare(strict_types=1);

// Dossier des copies : repos/ à côté de la page, sauf si config.php (local, ignoré par git)
// en désigne un autre, par exemple sur un disque externe. Modèle : config.example.php.
$config     = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
$configure  = is_array($config) && !empty($config['repos_dir']);
define('REPOS_DIR', $configure ? rtrim((string) $config['repos_dir'], '/') : __DIR__ . '/repos');

// Un miroir se nomme <owner>__<repo>.git ; tout autre dossier est ignoré.
const NOM_MIROIR = '/^([A-Za-z0-9._-]+)__([A-Za-z0-9._-]+)\.git$/';

/** Taille cumulée d'un dossier, en octets. */
function taille_dossier(string $dossier): int {
    $total = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $fichier) {
        $total += $fichier->getSize();
    }
    return $total;
}

/**
 * État des copies locales : clé "owner/repo" en minuscules (GitHub ignore la casse).
 * Dernière synchro = FETCH_HEAD, réécrit à chaque remote update ; à défaut, packed-refs,
 * écrit par le clone initial.
 *
 * @return array<string, array<string, mixed>>
 */
function etat_local(): array {
    $etat = [];
    $noms = is_dir(REPOS_DIR) ? @scandir(REPOS_DIR) : false;
    if ($noms === false) {
        return $etat;
    }
    foreach ($noms as $nom) {
        if (!preg_match(NOM_MIROIR, $nom, $m) || !is_dir(REPOS_DIR . '/' . $nom)) {
            continue;
        }
        $chemin = REPOS_DIR . '/' . $nom;
        $synchro = null;
        foreach (['FETCH_HEAD', 'packed-refs'] as $temoin) {
            if (is_file($chemin . '/' . $temoin)) {
                $synchro = max($synchro ?? 0, filemtime($chemin . '/' . $temoin));
            }
        }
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

// Un dossier configuré absent (disque non monté) ou illisible pour le serveur web ferait croire
// qu'aucune copie n'existe : on le signale. repos/ absent par défaut = rien de copié, c'est normal.
$probleme = null;
if (!is_dir(REPOS_DIR)) {
    $probleme = $configure ? 'Dossier des copies introuvable (disque non monté ?) : les statuts sont faux.' : null;
} elseif (!is_readable(REPOS_DIR) || @scandir(REPOS_DIR) === false) {
    $probleme = 'Dossier des copies illisible pour le serveur web : les statuts sont faux, les commandes restent justes.';
}

$donnees = [
    'user'     => $user,
    'reposDir' => REPOS_DIR,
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
        copiés dans <code><?= htmlspecialchars(REPOS_DIR) ?></code><?= $configure ? ' (config.php)' : '' ?>.
        La page ne lance rien : elle donne les commandes à copier.</p>
    <?php if ($probleme): ?>
        <p class="erreur" role="alert"><?= htmlspecialchars($probleme) ?></p>
    <?php endif; ?>
</header>

<main>
    <h2 id="titre-liste">Favoris</h2>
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
            <li>Statut « Hors favoris » : copie locale dont le dépôt n'est plus dans tes favoris, ou a disparu
                de GitHub. La copie est conservée.</li>
        </ul>
    </section>
</main>

<script type="application/json" id="donnees"><?= json_encode($donnees, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
<script src="app.js"></script>
</body>
</html>
