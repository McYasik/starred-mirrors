<?php
/*
 * Socle commun aux pages : emplacement des dossiers, lecture des miroirs.
 *
 * Rangement sous le dossier racine (repos/ ou repos_dir de config.php) :
 *   miroirs/   copies --mirror, la référence ; seules les mises à jour (remote update) y écrivent
 *   copies/    copies de travail et extractions, tirées des miroirs à la demande, jetables
 *   binaires/  logiciels prêts à lancer (remplis par un outil externe, lus ici)
 *   modules/   miroirs des sous-modules, pour compiler sans réseau
 *
 * Invariant : les pages n'écrivent jamais rien. Elles lancent git en lecture seule (liste des
 * branches, d'un dossier, contenu d'un fichier) et produisent les commandes que l'utilisateur
 * copie et lance lui-même.
 */

declare(strict_types=1);

// Racine : repos/ à côté de la page, sauf si config.php (local, ignoré par git) en désigne une
// autre, par exemple sur un disque externe. Modèle : config.example.php.
$config = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
$config = is_array($config) ? $config : [];
define('RACINE_CONFIGUREE', !empty($config['repos_dir']));
define('REPOS_DIR', RACINE_CONFIGUREE ? rtrim((string) $config['repos_dir'], '/') : __DIR__ . '/repos');
define('MIROIRS_DIR', REPOS_DIR . '/miroirs');
define('COPIES_DIR', REPOS_DIR . '/copies');
define('BINAIRES_DIR', REPOS_DIR . '/binaires');
define('MODULES_DIR', REPOS_DIR . '/modules');
// Notes de catalogue facultatives (fichier JSON {"projets": {"owner/repo": {...}}}) : le dépôt
// public ne connaît aucun nom de projet, seul config.php peut en désigner.
define('CATALOGUE', (string) ($config['catalogue'] ?? ''));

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
 * Lance git en lecture seule et rend sa sortie, ou null en cas d'échec.
 * Arguments en tableau : aucun shell, donc aucune injection possible par un nom de branche ou de
 * fichier. Les appelants ne passent que des sous-commandes qui n'écrivent pas.
 */
function git(string $depot, array $args, int $max = 2_000_000): ?string {
    // safe.directory : les miroirs appartiennent à l'utilisateur, pas au serveur web ; sans ce
    // réglage, un git récent refuserait de les lire. Sans effet sur un git plus ancien.
    $cmd = array_merge(['git', '-c', 'safe.directory=*', '-C', $depot], $args);
    $env = ['PATH' => '/usr/bin:/bin', 'GIT_TERMINAL_PROMPT' => '0', 'GIT_CONFIG_NOSYSTEM' => '1', 'LC_ALL' => 'C.UTF-8'];
    $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, null, $env);
    if (!is_resource($proc)) {
        return null;
    }
    // Lecture bornée : un fichier énorme ne doit pas saturer la mémoire de la page.
    $sortie = stream_get_contents($tubes[1], $max);
    fclose($tubes[1]);
    fclose($tubes[2]);
    return proc_close($proc) === 0 ? (string) $sortie : null;
}

/**
 * Date de dernière synchro d'un miroir (horodatage), ou null. FETCH_HEAD est réécrit à chaque
 * remote update ; à défaut, packed-refs, écrit par le clone initial. Un témoin vide est ignoré :
 * git vide FETCH_HEAD avant de contacter le serveur, et le laisse ainsi quand la mise à jour échoue.
 */
function synchro_miroir(string $chemin): ?int {
    $synchro = null;
    foreach (['FETCH_HEAD', 'packed-refs'] as $temoin) {
        if (is_file($chemin . '/' . $temoin) && filesize($chemin . '/' . $temoin) > 0) {
            $synchro = max($synchro ?? 0, (int) filemtime($chemin . '/' . $temoin));
        }
    }
    return $synchro;
}

/** Échappement HTML court, pour les gabarits. */
function h(?string $texte): string {
    return htmlspecialchars((string) $texte, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Problème de lecture du dossier des miroirs, ou null. Un dossier configuré absent (disque non
 * monté) ou illisible pour le serveur web ferait croire qu'aucune copie n'existe : on le signale.
 * Un repos/ absent par défaut veut dire que rien n'est encore copié, c'est normal.
 */
function probleme_dossier(): ?string {
    if (!is_dir(MIROIRS_DIR)) {
        return RACINE_CONFIGUREE ? 'Dossier des miroirs introuvable (disque non monté ?) : les statuts sont faux.' : null;
    }
    if (!is_readable(MIROIRS_DIR) || @scandir(MIROIRS_DIR) === false) {
        return 'Dossier des miroirs illisible pour le serveur web : les statuts sont faux, les commandes restent justes.';
    }
    return null;
}
