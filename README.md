# Rythmo

Extension WordPress qui ajoute au site une webapp installable de suivi des prises de médicaments :

- **Aujourd'hui** : compte à rebours avant la prochaine prise, total sur 24 h glissantes, plan du jour (heures prévues, retards) ;
- **alerte avant d'enregistrer** une prise trop tôt ou au-delà de la dose maximale, avec confirmation ;
- **rappels par notification** : fin de l'intervalle, heures prévues, relance après 30 min, alerte aux proches aidants après 1 h ;
- **proches aidants** invités par e-mail (droits « consulter » ou « consulter et noter ») ;
- **historique** avec export CSV et impression ;
- **catalogue** des médicaments autorisés en Suisse (sans posologie : chaque personne recopie celle de son ordonnance).

Rythmo aide à suivre un traitement. Il ne remplace pas l'avis d'un médecin ou d'un pharmacien.

## Installation

1. Téléchargez `rythmo.zip` dans la [dernière version](https://github.com/logiprof/Rythmo/releases/latest) (fichier joint, pas « Source code »).
2. Dans WordPress : **Extensions › Ajouter › Téléverser une extension**, choisissez `rythmo.zip`, puis **Activer**.
3. L'activation crée la page **/rythmo/** : c'est l'adresse de l'appli à ouvrir sur le téléphone.

Prérequis : WordPress 6.2 ou plus, PHP 7.4 ou plus avec OpenSSL, site en **HTTPS** (obligatoire pour installer l'appli et recevoir les rappels).

## Réglages à faire une fois (Réglages › Rythmo)

1. **Rappels à l'heure.** WP-Cron ne tourne que lorsque quelqu'un visite le site. Créez chez l'hébergeur (Infomaniak, Hostpoint…) ou sur [cron-job.org](https://cron-job.org) une tâche qui appelle **chaque minute** l'adresse affichée dans Réglages › Rythmo (`/wp-json/rythmo/v1/cron?key=…`). La page indique quand les rappels sont passés pour la dernière fois.
2. **E-mails.** L'inscription, le mot de passe et les invitations passent par e-mail. Vérifiez que le site envoie bien des e-mails (une extension SMTP est conseillée).
3. **Politique de confidentialité.** Publiez-la (Réglages › Confidentialité) : l'appli y renvoie. Les médicaments et les prises sont des données de santé (données sensibles au sens de la nLPD).
4. **Catalogue (facultatif).** Téléchargez la [liste des médicaments autorisés de Swissmedic](https://www.swissmedic.ch/swissmedic/fr/home/services/listen_neu.html), enregistrez-la en CSV et importez-la. Sans catalogue, on saisit simplement le nom du médicament.

## Sur le téléphone

1. Ouvrez `https://votre-site.ch/rythmo/` et créez un compte (un e-mail permet de choisir le mot de passe).
2. Installez l'appli : sur iPhone, bouton **Partager** de Safari › **Sur l'écran d'accueil** ; sur Android, menu de Chrome › **Installer l'application**.
3. Ouvrez Rythmo depuis son icône, puis **Réglages › Activer les rappels**. Sur iPhone, les rappels ne fonctionnent que depuis l'appli installée (iOS 16.4 ou plus).
4. Ajoutez les médicaments en recopiant l'ordonnance, puis invitez un proche dans **Proches**.

## Mises à jour automatiques

L'extension consulte la dernière release de ce dépôt (au plus toutes les 6 h). Quand une version plus récente existe :

- elle apparaît dans **Tableau de bord › Mises à jour** et dans la liste des extensions ;
- elle s'installe toute seule si les mises à jour automatiques sont activées : lien **« Activer les mises à jour auto »** dans la liste des extensions, ou case à cocher dans **Réglages › Rythmo**.

Le bouton **Vérifier maintenant** de Réglages › Rythmo force la vérification.

### Publier une nouvelle version

1. Mettez le nouveau numéro (ex. `0.2.0`) dans `rythmo.php` (ligne `Version:` et constante `RYTHMO_VERSION`) et ajoutez une section `## 0.2.0` en haut de `CHANGELOG.md`.
2. Publiez la release, au choix :
   - sur GitHub : **Releases › Draft a new release**, tag `v0.2.0` (« Create new tag on publish »), puis **Publish release** ;
   - ou en ligne de commande : `bin/release.sh 0.2.0` (commit, tag et envoi).
3. GitHub Actions vérifie que le numéro correspond, construit `rythmo.zip` et l'attache à la release. Les sites la reçoivent à leur prochaine vérification.

## Développement

- `includes/` : logique PHP (règles de prise, API REST `rythmo/v1`, rappels, notifications Web Push chiffrées et signées VAPID sans bibliothèque externe, mises à jour GitHub).
- `assets/` : webapp en JavaScript sans dépendance, service worker, icônes.
- `tests/run.php` : 44 tests (règles, API, aidants, rappels, chiffrement des notifications). Ils demandent MariaDB/MySQL avec une base `wptest` (utilisateur `wp`/`wp`) et Node.js : `php tests/run.php`.
- `tests/server.php` : serveur de démonstration de l'interface (`php -S 127.0.0.1:8099 tests/server.php`).
