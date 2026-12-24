<?php

return [
    'before' => 'À faire avant de remplir le fichier.',
    'before_help' => 'Ces réglages se font chez les messageries, pas ici. Le test des comptes vérifiera ensuite tout ce qui peut l\'être.',
    'next' => 'Continuer vers les comptes',
    'script' => 'Télécharger le script PowerShell',
    'directory' => 'Identifiant de l\'annuaire (tenant)',
    'client' => 'Identifiant de l\'application (client)',
    'secret' => 'Valeur du secret',
    'save_access' => 'Enregistrer l\'accès',
    'access_saved' => 'Accès enregistré pour l\'application :client',
    'google' => [
        'imap' => [
            'title' => 'L\'administrateur autorise l\'IMAP',
            'text' => 'Google Workspace seulement. Console d\'administration, Applications, Google Workspace, Gmail, Accès des utilisateurs finaux : activer l\'IMAP et choisir « Autoriser tous les clients de messagerie ». Google peut prendre jusqu\'à 24 heures.',
        ],
        'two' => [
            'title' => 'Chaque utilisateur active la validation en deux étapes',
            'text' => 'Sans elle, Google ne propose pas de mot de passe d\'application.',
        ],
        'app' => [
            'title' => 'Chaque utilisateur crée un mot de passe d\'application',
            'text' => 'Sur myaccount.google.com/apppasswords. Ce sont 16 lettres, à copier dans le fichier. Changer ensuite le mot de passe du compte Google les annule tous.',
        ],
        'limit' => [
            'title' => 'Aucune limite de messages par dossier',
            'text' => 'Gmail, Paramètres, « Transfert et POP/IMAP », Limites de taille des dossiers : choisir de ne pas limiter. Sinon, les anciens messages restent invisibles et ne sont pas copiés.',
            'only' => 'source',
        ],
        'all' => [
            'title' => '« Tous les messages » est visible',
            'text' => 'Gmail, Paramètres, « Libellés » : cocher « Afficher dans IMAP » pour « Tous les messages ». Sinon, les messages archivés ne sont pas copiés.',
            'only' => 'source',
        ],
        'slow_out' => [
            'title' => 'Prévoir plusieurs jours pour les grosses boîtes',
            'text' => 'Google limite la lecture à environ 2 Go par jour et par boîte. La copie se met en pause et reprend toute seule.',
            'only' => 'source',
        ],
        'slow_in' => [
            'title' => 'Prévoir de nombreux jours pour les grosses boîtes',
            'text' => 'Google limite l\'écriture à environ 500 Mo par jour et par boîte. La copie se met en pause et reprend toute seule.',
            'only' => 'dest',
        ],
    ],
    'microsoft' => [
        'exist' => [
            'title' => 'Les boîtes existent et ont une licence avec Exchange Online',
            'text' => 'MailPortage ne crée pas de boîtes.',
        ],
        'script' => [
            'title' => 'L\'administrateur Microsoft 365 donne l\'accès, une seule fois',
            'text' => 'Microsoft n\'accepte plus les mots de passe ici. Le script crée une application limitée aux boîtes de votre liste, puis affiche trois valeurs à recopier ci-dessous. Aucun mot de passe Microsoft ne va dans le fichier.',
        ],
    ],
    'server' => [
        'password' => [
            'title' => 'Connaître le mot de passe de chaque boîte',
            'text' => 'Il va dans le fichier, et il est chiffré dès son arrivée.',
        ],
        'imap' => [
            'title' => 'L\'IMAP est activé pour ces boîtes',
            'text' => 'Certains serveurs l\'activent boîte par boîte.',
        ],
        'cert' => [
            'title' => 'Le certificat du serveur est valide',
            'text' => 'Sinon la copie est refusée, sauf exception accordée par le service.',
        ],
        'exist' => [
            'title' => 'Les boîtes existent et ont assez de place',
            'text' => 'MailPortage ne crée pas de boîtes.',
            'text_smartermail' => 'Sinon MailPortage peut les créer, avec l\'accès administrateur de votre domaine, demandé à l\'étape suivante.',
            'only' => 'dest',
        ],
    ],
];
