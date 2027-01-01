<?php
/* Copiez ce fichier en config.php et remplissez-le (cPanel › Bases de données MySQL). */
const DB_HOST = 'localhost';
const DB_NAME = 'moncompte_punch';      // nom complet de la base, avec le préfixe cPanel
const DB_USER = 'moncompte_punch';      // utilisateur MySQL, avec le préfixe cPanel
const DB_PASS = 'mot-de-passe-de-la-base';

const ALLOW_SIGNUP = true;   // inscriptions libres depuis l'app (entreprises et travailleurs autonomes)
const DEBUG = false;         // true seulement pour diagnostiquer : affiche le détail des erreurs
// const UPLOAD_DIR = '/home/moncompte/punch-photos';   // facultatif : photos hors du dossier public
