<?php

/*
 * Mail platforms offered as a source and as a destination. "password" tells what
 * the CSV file must contain: app = Google app password, none = access given once
 * for the whole migration, usual = the ordinary password. "creates" = missing
 * mailboxes can be created with the administrator of the domain.
 */
return [
    'google' => ['name' => 'Google Workspace, Gmail', 'short' => 'Google', 'host' => 'imap.gmail.com', 'password' => 'app'],
    'microsoft' => ['name' => 'Microsoft 365', 'short' => 'Microsoft 365', 'host' => 'outlook.office365.com', 'password' => 'none'],
    'exchange' => ['name' => 'Exchange Server', 'host' => null, 'password' => 'usual'],
    'zimbra' => ['name' => 'Zimbra', 'host' => null, 'password' => 'usual'],
    'cpanel' => ['name' => 'cPanel, Plesk', 'host' => null, 'password' => 'usual'],
    'smartermail' => ['name' => 'SmarterMail', 'host' => null, 'password' => 'usual', 'creates' => true],
    'imap' => ['name' => 'IMAP', 'host' => null, 'password' => 'usual'],
];
