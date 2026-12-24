<?php

return [
    'before' => 'To do before filling in the file.',
    'before_help' => 'These settings are made on the mail platforms, not here. The account test then checks whatever can be checked.',
    'next' => 'Continue to the accounts',
    'script' => 'Download the PowerShell script',
    'directory' => 'Directory (tenant) ID',
    'client' => 'Application (client) ID',
    'secret' => 'Secret value',
    'save_access' => 'Save the access',
    'access_saved' => 'Access saved for the application :client',
    'google' => [
        'imap' => [
            'title' => 'The administrator allows IMAP',
            'text' => 'Google Workspace only. Admin console, Apps, Google Workspace, Gmail, End User Access: turn IMAP on and choose "Allow any mail client". Google can take up to 24 hours.',
        ],
        'two' => [
            'title' => 'Each user turns on 2-Step Verification',
            'text' => 'Without it, Google does not offer app passwords.',
        ],
        'app' => [
            'title' => 'Each user creates an app password',
            'text' => 'On myaccount.google.com/apppasswords. It is 16 letters, to copy into the file. Changing the password of the Google account afterwards cancels them all.',
        ],
        'limit' => [
            'title' => 'No limit on the size of folders',
            'text' => 'Gmail, Settings, "Forwarding and POP/IMAP", Folder size limits: choose not to limit. Otherwise older messages stay invisible and are not copied.',
            'only' => 'source',
        ],
        'all' => [
            'title' => '"All Mail" is visible',
            'text' => 'Gmail, Settings, "Labels": tick "Show in IMAP" for "All Mail". Otherwise archived messages are not copied.',
            'only' => 'source',
        ],
        'slow_out' => [
            'title' => 'Allow several days for large mailboxes',
            'text' => 'Google limits reading to about 2 GB per day and per mailbox. The copy pauses and resumes by itself.',
            'only' => 'source',
        ],
        'slow_in' => [
            'title' => 'Allow many days for large mailboxes',
            'text' => 'Google limits writing to about 500 MB per day and per mailbox. The copy pauses and resumes by itself.',
            'only' => 'dest',
        ],
    ],
    'microsoft' => [
        'exist' => [
            'title' => 'The mailboxes exist and have a licence with Exchange Online',
            'text' => 'MailPortage does not create mailboxes.',
        ],
        'script' => [
            'title' => 'The Microsoft 365 administrator gives access, once',
            'text' => 'Microsoft no longer accepts passwords here. The script registers an application limited to the mailboxes of your list, then shows three values to copy below. No Microsoft password goes into the file.',
        ],
    ],
    'server' => [
        'password' => [
            'title' => 'Know the password of each mailbox',
            'text' => 'It goes into the file, encrypted as soon as it arrives.',
        ],
        'imap' => [
            'title' => 'IMAP is on for these mailboxes',
            'text' => 'Some servers turn it on per mailbox.',
        ],
        'cert' => [
            'title' => 'The certificate of the server is valid',
            'text' => 'Otherwise the copy is refused, unless the service grants an exception.',
        ],
        'exist' => [
            'title' => 'The mailboxes exist and have enough room',
            'text' => 'MailPortage does not create mailboxes.',
            'text_smartermail' => 'Otherwise MailPortage can create them, with the administrator access of your domain, asked in the next step.',
            'only' => 'dest',
        ],
    ],
];
