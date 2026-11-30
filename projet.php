<?php
/*
 * Un miroir en détail : ce qu'il contient, ce qui en a déjà été tiré, et la commande exacte pour
 * en tirer une copie utilisable (copie de travail Git, ou fichiers seuls, entiers ou choisis).
 *
 * Même invariant que index.php : git n'est lancé qu'en lecture (lib.php), rien n'est écrit. Le
 * choix de ce qu'on déballe, et quand, reste à l'utilisateur : la page ne fait que la commande.
 * Paramètres : d (dossier du miroir), ref (refs/heads/… ou refs/tags/…), chemin (dossier
 * parcouru), user (compte suivi, pour le lien de retour).
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

// Nombre de tags proposés dans la liste des versions : les plus récents suffisent à choisir.
const TAGS_PROPOSES = 40;
// Au-delà, le README n'est pas affiché : on le lira dans une copie.
const README_MAX = 300_000;

$user = preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/', $_GET['user'] ?? '') ? $_GET['user'] : null;
$retour = 'index.php' . ($user ? '?user=' . rawurlencode($user) : '');

// Le dossier demandé doit être un miroir existant, désigné par son seul nom : jamais un chemin.
$dossier = (string) ($_GET['d'] ?? '');
$miroir = MIROIRS_DIR . '/' . $dossier;
if (!preg_match(NOM_MIROIR, $dossier, $m) || !is_dir($miroir)) {
    http_response_code(404);
    $introuvable = true;
}

/**
 * Entrées d'un dossier du dépôt à une version donnée : dossiers d'abord, puis fichiers.
 *
 * @return list<array{nom: string, type: string, taille: ?int, objet: string}>|null
 */
function lister(string $miroir, string $ref, string $chemin): ?array {
    $sortie = git($miroir, ['ls-tree', '-l', '-z', $ref . ':' . $chemin]);
    if ($sortie === null) {
        return null;
    }
    $entrees = [];
    foreach (explode("\0", rtrim($sortie, "\0")) as $ligne) {
        // Format : <mode> <type> <objet> <taille>\t<nom> ; taille "-" pour un dossier.
        if (!preg_match('/^\d+ (\w+) ([0-9a-f]+) +(\S+)\t(.+)$/s', $ligne, $p)) {
            continue;
        }
        $entrees[] = ['nom' => $p[4], 'type' => $p[1], 'taille' => is_numeric($p[3]) ? (int) $p[3] : null, 'objet' => $p[2]];
    }
    // Dossiers (tree), puis sous-modules (commit), puis fichiers, chacun par nom.
    $rang = ['tree' => 0, 'commit' => 1, 'blob' => 2];
    usort($entrees, fn($a, $b) => [$rang[$a['type']] ?? 3, strtolower($a['nom'])] <=> [$rang[$b['type']] ?? 3, strtolower($b['nom'])]);
    return $entrees;
}

/**
 * Copies déjà tirées de ce miroir dans copies/ : copies de travail (leur origin est le miroir)
 * et extractions (fichier .miroir écrit par la commande de la page).
 *
 * @return list<array<string, mixed>>
 */
function copies_existantes(string $miroir): array {
    $copies = [];
    $noms = is_dir(COPIES_DIR) ? @scandir(COPIES_DIR) : false;
    foreach ($noms ?: [] as $nom) {
        $chemin = COPIES_DIR . '/' . $nom;
        if ($nom[0] === '.' || !is_dir($chemin)) {
            continue;
        }
        if (is_dir($chemin . '/.git')) {
            $origine = trim((string) git($chemin, ['config', '--get', 'remote.origin.url']));
            if (preg_replace('#^file://#', '', $origine) !== $miroir) {
                continue;
            }
            $branche = trim((string) git($chemin, ['symbolic-ref', '-q', '--short', 'HEAD']));
            $tete = trim((string) git($chemin, ['rev-parse', 'HEAD']));
            $copies[] = ['nom' => $nom, 'chemin' => $chemin, 'genre' => 'git', 'version' => $branche ?: 'version figée (tag ou commit)',
                         'etat' => $branche ? etat_copie($miroir, $tete, 'refs/heads/' . $branche) : null];
        } elseif (is_file($chemin . '/.miroir')) {
            $infos = parse_ini_string((string) file_get_contents($chemin . '/.miroir'), false, INI_SCANNER_RAW) ?: [];
            if (($infos['miroir'] ?? '') !== $miroir) {
                continue;
            }
            $copies[] = ['nom' => $nom, 'chemin' => $chemin, 'genre' => 'fichiers', 'version' => $infos['version'] ?? '?',
                         'etat' => isset($infos['commit'], $infos['ref']) ? etat_copie($miroir, $infos['commit'], $infos['ref']) : null];
        }
    }
    return $copies;
}

/** Copie à jour, en retard, ou différente (commits locaux, branche réécrite) par rapport au miroir. */
function etat_copie(string $miroir, string $commit, string $ref): ?string {
    $cible = trim((string) git($miroir, ['rev-parse', '--verify', '-q', $ref . '^{commit}']));
    if ($cible === '' || $commit === '') {
        return null;
    }
    if ($cible === $commit) {
        return 'à jour';
    }
    return git($miroir, ['merge-base', '--is-ancestor', $commit, $cible]) !== null ? 'en retard sur le miroir' : 'différente du miroir';
}

/** Note du catalogue facultatif (config.php), cherchée sans tenir compte de la casse. */
function note_catalogue(string $nom): ?array {
    if (CATALOGUE === '' || !is_readable(CATALOGUE)) {
        return null;
    }
    $projets = json_decode((string) file_get_contents(CATALOGUE), true)['projets'] ?? [];
    foreach ($projets as $cle => $note) {
        if (strcasecmp((string) $cle, $nom) === 0 && is_array($note)) {
            return $note;
        }
    }
    return null;
}

/** Taille lisible, comme dans app.js. */
function taille_lisible(?int $octets): string {
    if ($octets === null) {
        return '';
    }
    $unites = ['o', 'Ko', 'Mo', 'Go'];
    $v = (float) $octets;
    $i = 0;
    while ($v >= 1024 && $i < 3) {
        $v /= 1024;
        $i++;
    }
    return str_replace('.', ',', (string) round($v, $i ? 1 : 0)) . ' ' . $unites[$i];
}

if (empty($introuvable)) {
    $nom = $m[1] . '/' . $m[2];

    // Versions : toutes les branches, les tags les plus récents. La branche par défaut d'abord.
    $defaut = trim((string) git($miroir, ['symbolic-ref', '-q', 'HEAD']));
    $branches = array_filter(explode("\n", (string) git($miroir, ['for-each-ref', '--format=%(refname)', 'refs/heads'])));
    $tags = array_filter(explode("\n", (string) git($miroir, ['for-each-ref', '--sort=-creatordate', '--format=%(refname)', 'refs/tags'])));
    usort($branches, fn($a, $b) => [$a !== $defaut, $a] <=> [$b !== $defaut, $b]);

    // La version demandée doit exister telle quelle : on ne passe jamais à git une valeur libre.
    $ref = (string) ($_GET['ref'] ?? '');
    if (!in_array($ref, $branches, true) && !in_array($ref, $tags, true)) {
        $ref = $defaut ?: ($branches[0] ?? '');
    }
    $estTag = str_starts_with($ref, 'refs/tags/');
    $court = preg_replace('#^refs/(heads|tags)/#', '', $ref);
    $tagsProposes = array_slice($tags, 0, TAGS_PROPOSES);
    if ($estTag && !in_array($ref, $tagsProposes, true)) {
        $tagsProposes[] = $ref;
    }

    // Dernier commit de la version : sert à figer une extraction sur ce qui est affiché.
    [$commit, $commitCourt, $commitDate, $commitSujet] = array_pad(
        explode("\x1f", trim((string) git($miroir, ['log', '-1', '--format=%H%x1f%h%x1f%cI%x1f%s', $ref . '^{commit}', '--']))), 4, '');

    // Dossier parcouru : sans « .. » ni barre de tête ; s'il n'existe pas à cette version, la racine.
    $chemin = trim(str_replace('\\', '/', (string) ($_GET['chemin'] ?? '')), '/');
    $cheminInvalide = false;
    if ($chemin !== '' && (preg_match('#(^|/)\.\.?(/|$)|[\x00-\x1f]#', $chemin) || ($entrees = lister($miroir, $ref, $chemin)) === null)) {
        $cheminInvalide = true;
        $chemin = '';
    }
    $entrees = $ref !== '' && $chemin === '' ? lister($miroir, $ref, '') : ($entrees ?? null);

    // README du dossier affiché, s'il est raisonnable.
    $readme = null;
    foreach ($entrees ?? [] as $e) {
        if ($e['type'] === 'blob' && preg_match('/^readme(\.(md|markdown|txt|rst))?$/i', $e['nom']) && $e['taille'] <= README_MAX) {
            $readme = ['nom' => $e['nom'], 'texte' => (string) git($miroir, ['cat-file', 'blob', $e['objet']])];
            break;
        }
    }
    $sousModules = $ref !== '' && git($miroir, ['cat-file', '-e', $ref . ':.gitmodules']) !== null;

    $synchro = synchro_miroir($miroir);
    $copies = copies_existantes($miroir);
    $note = note_catalogue($nom);
    $dossierBinaires = BINAIRES_DIR . '/' . substr($dossier, 0, -4);
    $binaires = [];
    foreach ((is_dir($dossierBinaires) ? @scandir($dossierBinaires) : false) ?: [] as $f) {
        if ($f[0] !== '.' && is_file($dossierBinaires . '/' . $f)) {
            $binaires[] = ['nom' => $f, 'taille' => filesize($dossierBinaires . '/' . $f)];
        }
    }

    // Lien vers une autre vue de la même page, en gardant le compte suivi.
    $lien = function (array $params) use ($dossier, $user): string {
        return 'projet.php?' . http_build_query(['d' => $dossier] + $params + ($user ? ['user' => $user] : []));
    };

    $donnees = [
        'miroir'      => $miroir,
        'depot'       => $m[2],
        'ref'         => $ref,
        'court'       => $court,
        'estTag'      => $estTag,
        'defaut'      => $ref === $defaut,
        'commit'      => $commit,
        'chemin'      => $chemin,
        'copiesDir'   => COPIES_DIR,
        'modulesDir'  => MODULES_DIR,
        'sousModules' => $sousModules,
        'cle'         => 'miroirs.selection.' . $dossier . '.' . $ref,
    ];
}
?><!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= empty($introuvable) ? h($nom) . ' : miroir local' : 'Miroir introuvable' ?></title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header>
    <p><a href="<?= h($retour) ?>">Retour aux favoris</a></p>
<?php if (!empty($introuvable)): ?>
    <h1>Miroir introuvable</h1>
</header>
<main>
    <p>Aucun miroir de ce nom dans <code><?= h(MIROIRS_DIR) ?></code>.</p>
</main>
</body>
</html>
<?php return; endif; ?>
    <h1><?= h($nom) ?></h1>
    <p class="discret">
        <a href="https://github.com/<?= h($nom) ?>" target="_blank" rel="noopener">Page GitHub<span class="sr-only"> (nouvel onglet)</span><span aria-hidden="true"> ↗</span></a>
        · miroir <code><?= h($miroir) ?></code>
        · <?= h(taille_lisible(taille_dossier($miroir))) ?>
        · dernière synchro <?= $synchro ? '<time datetime="' . h(date(DATE_ATOM, $synchro)) . '">' . h(date('d/m/Y H:i', $synchro)) . '</time>' : 'inconnue' ?>
    </p>
</header>

<main>
<?php if ($note): ?>
    <section aria-labelledby="titre-note">
        <h2 id="titre-note">Note du catalogue</h2>
        <dl class="fiche">
            <?php foreach (['quoi' => 'Quoi', 'pour_tourner' => 'Pour tourner', 'manque' => 'Manque', 'usage' => 'Usage', 'verdict' => 'Verdict'] as $champ => $libelle): ?>
                <?php if (!empty($note[$champ]) && is_string($note[$champ])): ?>
                    <dt><?= h($libelle) ?></dt><dd><?= h($note[$champ]) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endif; ?>

    <section aria-labelledby="titre-deja">
        <h2 id="titre-deja">Déjà sur le disque</h2>
        <?php if (!$copies && !$binaires): ?>
            <p>Rien en dehors du miroir. Les copies rangées ailleurs que dans <code><?= h(COPIES_DIR) ?></code> ne sont pas suivies.</p>
        <?php endif; ?>
        <?php if ($copies): ?>
            <ul class="liste-simple">
                <?php foreach ($copies as $i => $c): ?>
                    <li>
                        <code><?= h($c['chemin']) ?></code> :
                        <?= $c['genre'] === 'git' ? 'copie de travail Git' : 'fichiers seuls' ?>, <?= h($c['version']) ?><?= $c['etat'] ? ', <strong>' . h($c['etat']) . '</strong>' : '' ?>.
                        <?php if ($c['genre'] === 'git' && $c['etat'] === 'en retard sur le miroir'): ?>
                            <br>Pour la mettre à jour : <code id="maj-<?= $i ?>">git -C '<?= h(str_replace("'", "'\\''", $c['chemin'])) ?>' pull --ff-only</code>
                            <button type="button" class="copier" data-cible="maj-<?= $i ?>" aria-label="Copier la commande de mise à jour de <?= h($c['nom']) ?>">Copier</button>
                        <?php elseif ($c['genre'] === 'fichiers' && $c['etat'] === 'en retard sur le miroir'): ?>
                            Pour la rafraîchir : en tirer une nouvelle ci-dessous, puis supprimer celle-ci.
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($binaires): ?>
            <p>Binaires prêts à lancer, dans <code><?= h($dossierBinaires) ?></code> :</p>
            <ul class="liste-simple">
                <?php foreach ($binaires as $b): ?>
                    <li><code><?= h($b['nom']) ?></code> (<?= h(taille_lisible($b['taille'])) ?>)</li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section aria-labelledby="titre-contenu" id="contenu">
        <h2 id="titre-contenu">Contenu</h2>
        <form method="get" action="projet.php#contenu" class="barre">
            <input type="hidden" name="d" value="<?= h($dossier) ?>">
            <?php if ($user): ?><input type="hidden" name="user" value="<?= h($user) ?>"><?php endif; ?>
            <label for="ref">Version</label>
            <select id="ref" name="ref">
                <optgroup label="Branches">
                    <?php foreach ($branches as $b): ?>
                        <option value="<?= h($b) ?>" <?= $b === $ref ? 'selected' : '' ?>><?= h(substr($b, 11)) ?><?= $b === $defaut ? ' (par défaut)' : '' ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php if ($tagsProposes): ?>
                    <optgroup label="Tags, du plus récent au plus ancien">
                        <?php foreach ($tagsProposes as $t): ?>
                            <option value="<?= h($t) ?>" <?= $t === $ref ? 'selected' : '' ?>><?= h(substr($t, 10)) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endif; ?>
            </select>
            <button type="submit">Afficher cette version</button>
        </form>
        <p class="discret">
            <?= count($branches) ?> branche<?= count($branches) > 1 ? 's' : '' ?>, <?= count($tags) ?> tag<?= count($tags) > 1 ? 's' : '' ?><?= count($tags) > TAGS_PROPOSES ? ' (les ' . TAGS_PROPOSES . ' plus récents proposés)' : '' ?>.
            <?php if ($commit): ?>
                Dernier commit de <?= h($court) ?> : <code><?= h($commitCourt) ?></code>
                du <time datetime="<?= h($commitDate) ?>"><?= h(date('d/m/Y', (int) strtotime($commitDate))) ?></time>, « <?= h($commitSujet) ?> ».
            <?php endif; ?>
        </p>

        <?php if ($cheminInvalide): ?>
            <p class="erreur" role="alert">Ce dossier n'existe pas dans la version <?= h($court) ?> : retour à la racine.</p>
        <?php endif; ?>

        <?php // Fil d'Ariane : la racine, puis chaque dossier parent, le dossier courant en dernier. ?>
        <nav aria-label="Dossier affiché" class="ariane">
            <ol>
                <li><a href="<?= h($lien(['ref' => $ref])) ?>#contenu" <?= $chemin === '' ? 'aria-current="page"' : '' ?>><?= h($m[2]) ?></a></li>
                <?php $cumul = ''; foreach ($chemin === '' ? [] : explode('/', $chemin) as $i => $part): $cumul .= ($i ? '/' : '') . $part; ?>
                    <li><a href="<?= h($lien(['ref' => $ref, 'chemin' => $cumul])) ?>#contenu" <?= $cumul === $chemin ? 'aria-current="page"' : '' ?>><?= h($part) ?></a></li>
                <?php endforeach; ?>
            </ol>
        </nav>

        <?php if ($entrees === null): ?>
            <p class="erreur">Lecture du miroir impossible (dépôt vide, ou git illisible pour le serveur web).</p>
        <?php else: ?>
            <p class="discret" id="aide-cases">Cocher un dossier ou un fichier l'ajoute à la sélection, gardée d'un dossier à l'autre, et passe le formulaire en mode « Fichiers seuls ».</p>
            <div class="zone zone--basse" role="region" aria-labelledby="titre-dossier" tabindex="0">
                <table>
                    <caption id="titre-dossier">Contenu de <?= h($chemin === '' ? $m[2] : $chemin) ?></caption>
                    <thead><tr>
                        <th scope="col"><span class="sr-only">Sélection</span></th>
                        <th scope="col">Nom</th>
                        <th scope="col">Taille</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($entrees as $e): $plein = ($chemin === '' ? '' : $chemin . '/') . $e['nom']; ?>
                        <tr>
                            <td><input type="checkbox" class="choix-chemin" value="<?= h($plein) ?>" data-type="<?= h($e['type']) ?>" data-taille="<?= h((string) $e['taille']) ?>"
                                aria-label="Sélectionner <?= h($e['nom']) ?>"></td>
                            <th scope="row">
                                <?php if ($e['type'] === 'tree'): ?>
                                    <a href="<?= h($lien(['ref' => $ref, 'chemin' => $plein])) ?>#contenu"><?= h($e['nom']) ?>/</a>
                                <?php elseif ($e['type'] === 'commit'): ?>
                                    <?= h($e['nom']) ?> <span class="discret">(sous-module)</span>
                                <?php else: ?>
                                    <?= h($e['nom']) ?>
                                <?php endif; ?>
                            </th>
                            <td><?= $e['type'] === 'tree' ? '<span class="discret">dossier</span>' : h(taille_lisible($e['taille'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ($readme): ?>
            <details class="readme">
                <summary><?= h($readme['nom']) ?> de ce dossier</summary>
                <pre><?= h($readme['texte']) ?></pre>
            </details>
        <?php endif; ?>
    </section>

    <section aria-labelledby="titre-deballer" id="deballer">
        <h2 id="titre-deballer">Tirer une copie</h2>
        <p class="discret">Le miroir reste la référence et n'est pas modifié. Si le dossier de destination existe déjà, la commande s'arrête sans rien écraser.</p>
        <form id="form-deballer" novalidate>
            <fieldset>
                <legend>Ce que je récupère</legend>
                <label class="option"><input type="radio" name="mode" value="git" checked>
                    <span><strong>Copie de travail Git</strong> : tout le projet, avec son historique ; se met à jour plus tard avec <code>git pull</code>.</span></label>
                <label class="option"><input type="radio" name="mode" value="fichiers">
                    <span><strong>Fichiers seuls, sans Git</strong> : tout le projet ou seulement la sélection, figés sur la version <?= h($court) ?> (<?= h($commitCourt) ?>).</span></label>
            </fieldset>

            <fieldset id="options-git">
                <legend>Options de la copie de travail</legend>
                <label class="option"><input type="radio" name="historique" value="complet" checked>
                    <span>Historique complet. Sur le même disque que le miroir, il ne coûte presque rien : Git partage les fichiers.</span></label>
                <label class="option"><input type="radio" name="historique" value="court">
                    <span>Dernier commit seulement. Utile si la copie va sur un autre disque.</span></label>
                <?php if ($sousModules): ?>
                    <label class="option"><input type="checkbox" name="sousmodules" checked>
                        <span>Récupérer aussi les sous-modules depuis <code><?= h(MODULES_DIR) ?></code>, sans réseau. Un sous-module absent de ce dossier fera échouer cette étape.</span></label>
                <?php endif; ?>
            </fieldset>

            <fieldset id="options-fichiers" hidden>
                <legend>Contenu à extraire</legend>
                <label class="option"><input type="radio" name="portee" value="tout" checked> <span>Tout le projet</span></label>
                <label class="option"><input type="radio" name="portee" value="selection" aria-describedby="erreur-selection"> <span>Seulement la sélection (<span id="nb-selection">0 élément</span>)</span></label>
                <ul id="liste-selection" class="liste-simple" aria-label="Éléments sélectionnés"></ul>
                <p id="erreur-selection" class="erreur" hidden>La sélection est vide : cocher des éléments dans le contenu ci-dessus.</p>
            </fieldset>

            <fieldset>
                <legend>Destination</legend>
                <div class="champ">
                    <label for="parent">Dossier parent</label>
                    <input type="text" id="parent" name="parent" spellcheck="false" autocomplete="off" aria-describedby="aide-parent erreur-parent">
                    <span id="aide-parent" class="discret">Chemin absolu, ou commençant par <code>~/</code>.</span>
                    <span id="erreur-parent" class="erreur"></span>
                </div>
                <div class="champ">
                    <label for="nom">Nom du dossier</label>
                    <input type="text" id="nom" name="nom" spellcheck="false" autocomplete="off" aria-describedby="erreur-nom">
                    <span id="erreur-nom" class="erreur"></span>
                </div>
            </fieldset>
        </form>

        <h3 id="titre-commande">Commande à lancer</h3>
        <textarea id="commande" rows="6" readonly aria-labelledby="titre-commande"></textarea>
        <button type="button" id="copier-commande">Copier la commande</button>
        <p id="plus-tard" class="discret"></p>
        <p id="annonce" class="annonce" role="status" aria-live="polite"></p>
    </section>
</main>

<script type="application/json" id="donnees"><?= json_encode($donnees, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
<script src="projet.js"></script>
</body>
</html>
