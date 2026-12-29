# Miroirs des favoris GitHub

Une page locale pour garder une copie complète (toutes les branches et tous les tags) des dépôts
mis en favori sur GitHub, au cas où l'un d'eux disparaîtrait ou passerait en privé.

La page ne lance rien toute seule. Elle affiche, pour chaque favori, le dernier push sur
GitHub, la date de la copie locale et un statut (pas de copie, en retard, à jour, hors favoris,
disparu de GitHub), puis donne la commande à copier dans un terminal. On met à jour ce qu'on veut, quand on veut.

## Lancer

PHP 8 ou plus, et git pour la page d'un projet. Servir le dossier (Apache, ou `php -S localhost:8000`) et ouvrir
`index.php?user=<user>`, à garder en favori du navigateur. Sans paramètre, la page demande le
compte à suivre : aucun nom de compte n'est écrit dans le code.

La liste des favoris vient de l'API publique de GitHub, sans token : 60 requêtes par heure,
d'où le cache dans le navigateur et le bouton « Actualiser ».

Pour chaque copie qui n'est plus dans les favoris, la page demande à GitHub si le dépôt existe
encore (réponse gardée un jour). S'il a été supprimé ou passé en privé, il s'affiche « Disparu de
GitHub » et aucune mise à jour n'est plus proposée : la copie locale est à conserver.

## Rangement

Tout vit sous un dossier racine, `repos/` par défaut (ignoré par git) :

| Dossier | Contenu | Sauvegarder ? |
|---|---|---|
| `miroirs/` | un miroir `<owner>__<repo>.git` par favori : la référence | oui |
| `copies/` | copies utilisables, tirées des miroirs à la demande, jetables | non |
| `binaires/` | logiciels prêts à lancer, un dossier `<owner>__<repo>` chacun (rempli à part) | oui |
| `modules/` | miroirs des sous-modules, pour compiler sans réseau (rempli à part) | oui |

Pour ranger le tout ailleurs (disque externe…), copier `config.example.php` en `config.php`
(ignoré lui aussi) et y indiquer `repos_dir`. Le serveur web doit pouvoir lire ce dossier ; s'il
est absent ou illisible, la page le signale.

## Commandes produites

La page écrit des chemins absolus : les commandes se lancent depuis n'importe quel dossier.

```bash
# Première copie
git clone --mirror https://github.com/<owner>/<repo>.git '<racine>/miroirs/<owner>__<repo>.git'
# Mises à jour
git -C '<racine>/miroirs/<owner>__<repo>.git' remote update
```

Clonage en HTTPS anonyme : aucune clé SSH ni aucun compte n'est utilisé.

- Mise à jour sans `--prune` : une branche supprimée sur GitHub reste dans la copie. Un
  force-push, lui, remplace la branche locale.
- Un miroir copie aussi les références des pull requests : la copie peut dépasser la taille
  annoncée par GitHub.
- Seconde copie : `rsync -a --exclude=/copies/ <racine>/ <disque externe>/repos/`. Les copies
  se retirent des miroirs, inutile de les sauvegarder.

## Voir un projet, en tirer une copie

Un miroir est un dépôt « nu » : tout l'historique, aucun fichier lisible. Le lien « Voir le
projet » ouvre `projet.php`, qui lit le miroir (git en lecture seule) et montre :

- son contenu, version par version (branches et tags), dossier par dossier, avec le README ;
- ce qui en a déjà été tiré dans `copies/`, et si c'est en retard sur le miroir ;
- les binaires de `binaires/` et, si `config.php` désigne un `catalogue`, la note du projet.

On choisit ensuite quoi récupérer, et la page donne la commande exacte :

- **copie de travail Git** : tout le projet, dans le dossier et sous le nom voulus, à mettre à
  jour plus tard avec `git pull --ff-only`. Sur le même disque que le miroir, l'historique
  complet ne coûte presque rien (Git partage les fichiers) ;
- **fichiers seuls** : tout le projet ou seulement les dossiers et fichiers cochés, sans Git,
  figés sur la version affichée. Un fichier `.miroir` note leur provenance.

Rien n'est déballé tant qu'on ne lance pas la commande, et une destination qui existe déjà
n'est jamais écrasée.
