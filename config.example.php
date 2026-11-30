<?php

// Copier en config.php (ignoré par git). Sans config.php, tout va dans repos/ à côté de la page.
// Le serveur web doit pouvoir lire ces chemins.
return [
    // Dossier racine, par exemple sur un disque externe : il contient miroirs/, copies/,
    // binaires/ et modules/ (voir README).
    'repos_dir' => '/chemin/vers/mes/miroirs',
    // Facultatif : notes de catalogue, JSON {"projets": {"owner/repo": {"quoi": …, "verdict": …}}},
    // affichées sur la page d'un projet.
    'catalogue' => '/chemin/vers/catalogue/projets.json',
];
