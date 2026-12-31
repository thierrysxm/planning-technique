<?php
// 1. Renomme ce fichier en config.php
// 2. Remplis les accès à la base MySQL créée dans le panneau PlanetHoster
// 3. Choisis les deux mots de passe (longs, différents)
return [
    'db_hote'         => 'localhost',
    'db_nom'          => 'qdksgnvk_planning',
    'db_utilisateur'  => 'qdksgnvk_thierry',
    'db_mot_de_passe' => 'MOT_DE_PASSE_DE_LA_BASE',

    // Mot de passe pour modifier le planning (toi)
    'mdp_modification' => 'choisis-un-mot-de-passe-long',
    // Mot de passe pour consulter seulement (les agents). Laisse '' pour le désactiver.
    'mdp_lecture'      => 'un-autre-mot-de-passe',

    // Mise à jour automatique : ton-compte-github/nom-du-depot (laisser '' si pas encore créé)
    'maj_depot'        => '',
    // Chemin du fichier des relevés (application conso). Laisser '' : il est trouvé tout seul.
    'conso_sqlite'     => '',
    // Mail envoyé à chaque demande d'un agent (laisser '' pour ne rien envoyer)
    'mail_admin'       => '',
    // Adresse d'envoi, de préférence une adresse de ton domaine (ex. planning@go-van-pyrenees.fr)
    'mail_expediteur'  => '',
];
