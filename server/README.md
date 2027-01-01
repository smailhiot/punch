# Serveur Punch (WHC / cPanel)

API en PHP 8.1+ avec MySQL/MariaDB. Aucune dépendance à installer.

## Rôles

| Rôle | Qui | Peut |
|---|---|---|
| **Administrateur de Punch** | vous | voir, créer, suspendre les entreprises ; changer le mot de passe d'un responsable |
| **Responsable** (entreprise) | le patron, ou un travailleur autonome seul | gérer les clients, les taux, l'équipe, facturer, voir toutes les heures et photos, produire les rapports |
| **Employé** | ses employés | puncher, ajouter du matériel et des photos, voir et corriger ses propres heures non facturées |

Option par entreprise : **« Les employés voient les taux et les montants »** (désactivée par défaut). Quand elle est désactivée, le serveur retire les taux de tout ce qu'il envoie aux employés.

## Mise en ligne (cPanel de WHC)

1. **Sous-domaine** : cPanel › *Domaines* › créer par ex. `punch.votredomaine.com`. Notez son dossier racine (ex. `public_html/punch`).
2. **SSL** : cPanel › *SSL/TLS Status* › *Run AutoSSL* (obligatoire : l'app Android exige https).
3. **PHP** : cPanel › *Select PHP Version* › **8.1 ou plus** pour ce domaine.
4. **Base de données** : cPanel › *Bases de données MySQL* :
   - créer une base (ex. `moncompte_punch`) ;
   - créer un utilisateur avec un long mot de passe ;
   - ajouter l'utilisateur à la base avec **Tous les privilèges**.
5. **Fichiers** : cPanel › *Gestionnaire de fichiers* › dossier du sous-domaine › créer un dossier `api`, puis y téléverser le contenu du dossier `server/api` (ou le zip `punch-serveur.zip` puis *Extraire*).
6. **Configuration** : dans `api`, copier `config.sample.php` en `config.php` et y mettre le nom de la base, l'utilisateur et le mot de passe.
7. **Installation** : ouvrir `https://punch.votredomaine.com/api/install.php`, créer votre compte (administrateur de Punch + votre entreprise), puis **supprimer `install.php`**.
8. **Vérifier** : `https://punch.votredomaine.com/api/health` doit répondre `{"ok":true,...}`.
9. **Dans l'app** : Réglages › Compte › *Se connecter*, adresse du serveur `https://punch.votredomaine.com/api`.

## Sécurité

- Mots de passe hachés (bcrypt), jetons de session aléatoires (stockés hachés).
- 10 essais de connexion ratés en 15 min : blocage temporaire.
- `config.php`, `lib.php` et `schema.sql` sont bloqués par `.htaccess` ; les photos (`uploads/`) ne sont lisibles que par l'API, pour l'entreprise concernée.
- Pour mettre les photos hors du dossier public : définir `UPLOAD_DIR` dans `config.php`.
- Sauvegardes : cPanel › *Sauvegarde* (base + dossier `uploads`).

## API (résumé)

| Méthode | Route | Rôle |
|---|---|---|
| POST | `auth/login`, `auth/signup`, `auth/logout` | tous |
| GET / PUT | `me`, `me/password` | tous |
| GET / POST | `sync` (clients, entrées, punch en cours) | tous (filtré selon le rôle) |
| POST / GET | `photos`, `photos/{id}` | tous (photos de son entreprise ; employé : les siennes) |
| PUT | `company` | responsable |
| GET / POST / PUT | `team`, `team/{id}` | responsable |
| GET / POST / PUT | `admin/companies`, `admin/companies/{id}`, `admin/companies/{id}/owner-password` | administrateur de Punch |
