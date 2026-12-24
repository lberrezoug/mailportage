<?php

return [
    'source' => 'Source : ',
    'dest' => 'Destination : ',
    'unknown' => [
        'title' => 'Problème inattendu',
        'action' => 'Essayez de nouveau. Si cela revient, donnez ce code au service : :code',
    ],
    'auth' => [
        'title' => 'mot de passe refusé',
        'action' => 'Vérifiez l\'adresse et le mot de passe, puis relancez. Aucun nouvel essai n\'est fait sans vous, pour ne pas bloquer la boîte.',
        'action_google' => 'Créez un nouveau mot de passe d\'application sur myaccount.google.com/apppasswords. L\'ancien est annulé quand le mot de passe du compte change.',
        'action_microsoft' => 'L\'accès a été retiré. Demandez à votre administrateur Microsoft 365 de le redonner.',
    ],
    'app_password_required' => [
        'title' => 'mot de passe d\'application demandé',
        'action' => 'Le mot de passe habituel n\'est pas accepté. Créez un mot de passe d\'application sur myaccount.google.com/apppasswords.',
    ],
    'not_an_app_password' => [
        'title' => 'ce n\'est pas un mot de passe d\'application',
        'action' => 'Google demande les 16 lettres créées sur myaccount.google.com/apppasswords.',
    ],
    'password_missing' => [
        'title' => 'mot de passe manquant',
        'action' => 'Saisissez-le.',
    ],
    'password_damaged' => [
        'title' => 'mot de passe abîmé par le tableur',
        'action' => 'Excel l\'a transformé en nombre ou en erreur. Ressaisissez l\'original.',
    ],
    'password_invalid' => [
        'title' => 'mot de passe inutilisable',
        'action' => 'Il est trop long ou contient un retour à la ligne.',
    ],
    'password_expired' => [
        'title' => 'mot de passe expiré',
        'action' => 'Choisissez-en un nouveau sur le serveur de messagerie, puis saisissez-le ici.',
    ],
    'account_blocked' => [
        'title' => 'compte bloqué par la messagerie',
        'action' => 'Connectez-vous à cette boîte avec un navigateur et suivez les consignes, puis relancez.',
    ],
    'imap_disabled' => [
        'title' => 'IMAP désactivé',
        'action' => 'L\'administrateur de la messagerie doit autoriser l\'IMAP pour cette boîte.',
    ],
    'basic_auth_disabled' => [
        'title' => 'ce serveur n\'accepte pas les mots de passe',
        'action' => 'S\'il s\'agit de Microsoft 365, créez une nouvelle migration en choisissant cette messagerie.',
    ],
    'mailbox_closed' => [
        'title' => 'connexion acceptée, mais la boîte ne s\'ouvre pas',
        'action' => 'Vérifiez que la boîte existe et possède une licence.',
    ],
    'mailbox_not_allowed' => [
        'title' => 'boîte non ouverte à MailPortage',
        'action' => 'Ajoutez-la à la liste du script Microsoft, puis relancez le script avec -AppId, suivi de l\'identifiant de l\'application. Microsoft peut prendre jusqu\'à une heure. Vérifiez aussi que la boîte existe.',
    ],
    'busy' => [
        'title' => 'serveur occupé',
        'action' => 'Il demande d\'attendre. Un nouvel essai est fait automatiquement.',
    ],
    'unreachable' => [
        'title' => 'serveur injoignable',
        'action' => 'Vérifiez son nom et son port. De nouveaux essais sont faits automatiquement.',
    ],
    'tls' => [
        'title' => 'certificat invalide',
        'action' => 'Le serveur n\'est pas digne de confiance. Son administrateur doit installer un certificat valide, ou le service peut accorder une exception.',
    ],
    'protocol' => [
        'title' => 'réponse inattendue du serveur',
        'action' => 'Vérifiez qu\'il s\'agit bien d\'un serveur IMAP.',
    ],
    'address_forbidden' => [
        'title' => 'ce serveur est sur un réseau privé',
        'action' => 'Seuls les serveurs accessibles depuis Internet peuvent être utilisés.',
    ],
    'ms_directory_unknown' => [
        'title' => 'annuaire Microsoft introuvable',
        'action' => 'Vérifiez l\'identifiant de l\'annuaire (tenant).',
    ],
    'ms_app_unknown' => [
        'title' => 'application Microsoft introuvable',
        'action' => 'Vérifiez l\'identifiant de l\'application, ou redonnez l\'accès.',
    ],
    'ms_secret_invalid' => [
        'title' => 'secret Microsoft refusé',
        'action' => 'Recopiez la valeur du secret, pas son identifiant.',
    ],
    'ms_secret_expired' => [
        'title' => 'secret Microsoft expiré',
        'action' => 'Relancez le script avec -NewSecret et -AppId, suivi de l\'identifiant de l\'application.',
    ],
    'ms_app_disabled' => [
        'title' => 'application Microsoft désactivée',
        'action' => 'Votre administrateur doit la réactiver.',
    ],
    'ms_blocked_by_policy' => [
        'title' => 'accès bloqué par une règle Microsoft',
        'action' => 'Votre administrateur doit autoriser l\'adresse de ce service dans l\'accès conditionnel.',
    ],
    'ms_refused' => [
        'title' => 'Microsoft a refusé l\'accès',
        'action' => 'Redonnez l\'accès. S\'il est encore refusé, contactez le service.',
    ],
    'ms_unreachable' => [
        'title' => 'Microsoft ne répond pas',
        'action' => 'Un nouvel essai est fait automatiquement.',
    ],
    'quota_low' => [
        'title' => 'espace insuffisant',
        'action' => 'Augmentez le quota de cette boîte, puis testez-la de nouveau.',
    ],
    'full' => [
        'title' => 'boîte pleine',
        'action' => 'Augmentez son quota, puis relancez : la copie reprend où elle s\'est arrêtée.',
    ],
    'unreadable' => [
        'title' => 'certains messages sont illisibles',
        'action' => 'Ouvrez-les dans l\'ancienne boîte pour les vérifier. Les autres sont copiés.',
    ],
    'not_tested' => [
        'title' => 'Pas encore testé',
        'action' => 'Complétez les mots de passe, puis lancez le test.',
    ],
    'timeout' => [
        'title' => 'La copie a été trop longue',
        'action' => 'Elle reprend automatiquement où elle s\'est arrêtée.',
    ],
    'transfer_limit' => [
        'title' => 'Limite du jour de la messagerie atteinte',
        'action' => 'La copie reprendra toute seule.',
    ],
    'too_many_errors' => [
        'title' => 'Trop d\'erreurs',
        'action' => 'Lisez le détail des erreurs, puis relancez. Ce qui est copié est conservé.',
    ],
    'messages_missing' => [
        'title' => 'Des messages ne sont pas copiés',
        'action' => 'Relancez. S\'ils manquent toujours, lisez le détail des erreurs.',
    ],
    'messages_without_identity' => [
        'title' => 'Messages sans en-tête',
        'action' => 'Ils ne peuvent pas être reconnus et ont été laissés de côté.',
    ],
    'duplicates_ignored' => [
        'title' => 'Messages en double laissés de côté',
        'action' => 'Plusieurs messages d\'un dossier ont le même identifiant. Ce sont en général des copies du même message.',
    ],
    'connection_lost' => [
        'title' => 'Connexion coupée',
        'action' => 'La copie reprend automatiquement où elle s\'est arrêtée.',
    ],
    'append_refused' => [
        'title' => 'Messages refusés par la destination',
        'action' => 'Ils sont souvent trop gros. Voyez le détail des erreurs.',
    ],
    'folder_refused' => [
        'title' => 'Dossier refusé par la destination',
        'action' => 'Renommez le dossier à la source, puis relancez.',
    ],
    'folder_unreadable' => [
        'title' => 'Un dossier ne s\'ouvre pas',
        'action' => 'Voyez le détail des erreurs, puis relancez.',
    ],
    'virus' => [
        'title' => 'Messages refusés par l\'antivirus de la destination',
        'action' => 'Les autres sont copiés.',
    ],
    'flags' => [
        'title' => 'Des marques « lu » ou « suivi » ne sont pas copiées',
        'action' => 'Les messages, eux, sont copiés.',
    ],
    'search' => [
        'title' => 'Un dossier n\'a pas pu être parcouru',
        'action' => 'Relancez.',
    ],
    'errors' => [
        'title' => 'Terminé avec des erreurs',
        'action' => 'Voyez le détail des erreurs, puis relancez.',
    ],
    'out_of_memory' => [
        'title' => 'Mémoire insuffisante pour cette boîte',
        'action' => 'Elle repart automatiquement avec plus de mémoire.',
    ],
    'interrupted' => [
        'title' => 'Service redémarré',
        'action' => 'La copie reprend automatiquement.',
    ],
    'internal' => [
        'title' => 'Problème interne',
        'action' => 'Essayez de nouveau. Si cela revient, contactez le service.',
    ],
    'unreadable_report' => [
        'title' => 'Résultat non confirmé',
        'action' => 'Relancez pour vérifier : rien n\'est copié deux fois.',
    ],
    'passwords_missing' => [
        'title' => 'Mots de passe manquants ou supprimés',
        'action' => 'Ils sont supprimés après un certain temps, par sécurité. Ressaisissez-les.',
    ],
    'passwords_outdated' => [
        'title' => 'L\'adresse ou le serveur a changé',
        'action' => 'Ressaisissez les mots de passe : ils ne sont jamais envoyés à un autre serveur.',
    ],
    'passwords_unreadable' => [
        'title' => 'Mots de passe enregistrés illisibles',
        'action' => 'Ressaisissez-les et prévenez le service.',
    ],
    'microsoft_access_missing' => [
        'title' => 'Accès Microsoft 365 manquant',
        'action' => 'Donnez-le dans la page des prérequis.',
    ],
    'too_many_attempts' => [
        'title' => 'Trop de mots de passe refusés',
        'action' => 'Vérifiez-les, puis réessayez dans une heure.',
    ],
    'tenant_suspended' => [
        'title' => 'Accès suspendu',
        'action' => 'Contactez le service.',
    ],
    'not_attested' => [
        'title' => 'Confirmation manquante',
        'action' => 'Confirmez que vous êtes autorisé à copier ces boîtes.',
    ],
    'not_approved' => [
        'title' => 'Validation retirée',
        'action' => 'Relancez la migration pour la demander.',
    ],
    'destination_forbidden' => [
        'title' => 'Destination non autorisée',
        'action' => 'Ce domaine n\'est pas ouvert à votre organisation. Contactez le service.',
    ],
    'destination_busy' => [
        'title' => 'Une autre copie remplit cette boîte',
        'action' => 'Un nouvel essai est fait automatiquement.',
    ],
    'all_mail_hidden' => [
        'title' => 'Messages archivés invisibles',
        'action' => '« Tous les messages » est masqué dans Gmail. Les messages archivés ne seraient pas copiés.',
    ],
    'gmail_folder_limit' => [
        'title' => 'Dossier peut-être limité par Gmail',
        'action' => 'Un dossier contient un nombre de messages étrangement rond. Vérifiez les limites de taille des dossiers dans les paramètres de Gmail.',
    ],
    'unmapped_folder' => [
        'title' => 'Un dossier spécial garde son nom d\'origine',
        'action' => 'Ses messages sont copiés dans un dossier du même nom.',
    ],
    'box_to_create' => [
        'title' => 'boîte à créer',
        'action' => 'Elle n\'existe pas encore. Créez-la vous-même, ou laissez MailPortage la créer.',
    ],
    'box_present' => [
        'title' => 'la boîte existe déjà',
        'action' => 'Saisissez son mot de passe actuel.',
    ],
    'box_limit' => [
        'title' => 'boîte non créée, limite atteinte',
        'action' => 'SmarterMail refuse toute nouvelle boîte. Demandez à votre hébergeur d\'augmenter la limite, puis recommencez. L\'accès administrateur vous sera redemandé.',
    ],
    'box_name_taken' => [
        'title' => 'boîte non créée, adresse déjà prise',
        'action' => 'Cette adresse est déjà un alias ou une liste de diffusion. Retirez-la dans SmarterMail, ou choisissez une autre destination.',
    ],
    'box_password_rules' => [
        'title' => 'boîte non créée, mot de passe refusé',
        'action' => 'Le mot de passe donné est trop simple pour ce serveur. Donnez-en un autre, plus long, avec majuscules, minuscules et chiffres, puis créez la boîte.',
    ],
    'box_password_elsewhere' => [
        'title' => 'boîte non créée, mot de passe gardé',
        'action' => 'SmarterMail est à une autre adresse que le serveur de destination. Par sécurité, le mot de passe de votre fichier n\'y est pas envoyé. Créez la boîte vous-même, ou retirez ce compte et ajoutez-le de nouveau sans mot de passe de destination.',
    ],
    'box_not_created' => [
        'title' => 'boîte non créée',
        'action' => 'SmarterMail a refusé cette adresse sans dire pourquoi. Créez-la dans SmarterMail, puis testez de nouveau.',
    ],
    'admin_refused' => [
        'title' => 'Administrateur refusé',
        'action' => 'Vérifiez l\'adresse et le mot de passe de l\'administrateur du domaine.',
    ],
    'admin_two_factor' => [
        'title' => 'Cet administrateur utilise la double authentification',
        'action' => 'MailPortage ne peut pas saisir son code. Créez dans SmarterMail un autre administrateur du domaine sans double authentification, le temps de la création, puis supprimez-le.',
    ],
    'admin_not_domain_admin' => [
        'title' => 'Ce compte n\'administre pas le domaine',
        'action' => 'Demandez à votre hébergeur de lui donner le rôle d\'administrateur du domaine, puis vérifiez de nouveau.',
    ],
    'admin_unreachable' => [
        'title' => 'SmarterMail ne répond pas',
        'action' => 'Vérifiez son adresse. Elle doit être accessible depuis Internet en HTTPS. Réessayez ensuite.',
    ],
    'admin_certificate' => [
        'title' => 'Certificat de SmarterMail invalide',
        'action' => 'Par sécurité, le mot de passe n\'a pas été envoyé. L\'hébergeur doit installer un certificat valide.',
    ],
    'admin_not_smartermail' => [
        'title' => 'Ce n\'est pas une adresse SmarterMail',
        'action' => 'Saisissez l\'adresse que vous utilisez pour ouvrir SmarterMail dans un navigateur.',
    ],
    'admin_access_missing' => [
        'title' => 'Accès administrateur expiré',
        'action' => 'Donnez-le de nouveau.',
    ],
    'waiting_memory' => [
        'title' => 'En attente de mémoire sur le service',
        'action' => 'Cette boîte démarrera toute seule dès que d\'autres copies seront finies.',
    ],
];
