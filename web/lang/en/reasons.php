<?php

return [
    'source' => 'Source : ',
    'dest' => 'Destination : ',
    'unknown' => [
        'title' => 'Unexpected problem',
        'action' => 'Try again. If it comes back, give this code to the service: :code',
    ],
    'auth' => [
        'title' => 'password refused',
        'action' => 'Check the address and the password, then try again. No new attempt is made without you, so as not to block the mailbox.',
        'action_google' => 'Create a new app password on myaccount.google.com/apppasswords. The old one is cancelled when the account password changes.',
        'action_microsoft' => 'The access was removed. Ask your Microsoft 365 administrator to give it again.',
    ],
    'app_password_required' => [
        'title' => 'app password required',
        'action' => 'The ordinary password is not accepted. Create an app password on myaccount.google.com/apppasswords.',
    ],
    'not_an_app_password' => [
        'title' => 'this is not an app password',
        'action' => 'Google asks for the 16 letters created on myaccount.google.com/apppasswords.',
    ],
    'password_missing' => [
        'title' => 'password missing',
        'action' => 'Type it.',
    ],
    'password_damaged' => [
        'title' => 'password damaged by the spreadsheet',
        'action' => 'Excel turned it into a number or an error. Type the original.',
    ],
    'password_invalid' => [
        'title' => 'unusable password',
        'action' => 'It is too long or contains a line break.',
    ],
    'password_expired' => [
        'title' => 'password expired',
        'action' => 'Choose a new one on the mail server, then type it here.',
    ],
    'account_blocked' => [
        'title' => 'account blocked by the mail platform',
        'action' => 'Sign in to this mailbox with a browser and follow the instructions, then try again.',
    ],
    'imap_disabled' => [
        'title' => 'IMAP is off',
        'action' => 'The administrator of the mail platform must allow IMAP for this mailbox.',
    ],
    'basic_auth_disabled' => [
        'title' => 'passwords are not accepted by this server',
        'action' => 'If it is Microsoft 365, create a new migration and choose that platform.',
    ],
    'mailbox_closed' => [
        'title' => 'signed in, but the mailbox does not open',
        'action' => 'Check that the mailbox exists and has a licence.',
    ],
    'mailbox_not_allowed' => [
        'title' => 'mailbox not open to MailPortage',
        'action' => 'Add it to the list of the Microsoft script, then run the script again with -AppId followed by the application ID. Microsoft can take up to an hour. Also check that the mailbox exists.',
    ],
    'busy' => [
        'title' => 'server busy',
        'action' => 'It asks to wait. A new attempt is made automatically.',
    ],
    'unreachable' => [
        'title' => 'server unreachable',
        'action' => 'Check its name and port. New attempts are made automatically.',
    ],
    'tls' => [
        'title' => 'invalid certificate',
        'action' => 'The server cannot be trusted. Its administrator must install a valid certificate, or the service can grant an exception.',
    ],
    'protocol' => [
        'title' => 'unexpected answer from the server',
        'action' => 'Check that it really is an IMAP server.',
    ],
    'address_forbidden' => [
        'title' => 'this server is on a private network',
        'action' => 'Only servers reachable from the Internet can be used.',
    ],
    'ms_directory_unknown' => [
        'title' => 'Microsoft directory not found',
        'action' => 'Check the directory (tenant) ID.',
    ],
    'ms_app_unknown' => [
        'title' => 'Microsoft application not found',
        'action' => 'Check the application ID, or give the access again.',
    ],
    'ms_secret_invalid' => [
        'title' => 'Microsoft secret refused',
        'action' => 'Copy the secret value again, not its identifier.',
    ],
    'ms_secret_expired' => [
        'title' => 'Microsoft secret expired',
        'action' => 'Run the script again with -NewSecret and -AppId followed by the application ID.',
    ],
    'ms_app_disabled' => [
        'title' => 'Microsoft application disabled',
        'action' => 'Your administrator must enable it again.',
    ],
    'ms_blocked_by_policy' => [
        'title' => 'access blocked by a Microsoft policy',
        'action' => 'Your administrator must allow the address of this service in Conditional Access.',
    ],
    'ms_refused' => [
        'title' => 'Microsoft refused the access',
        'action' => 'Give the access again. If it is refused once more, contact the service.',
    ],
    'ms_unreachable' => [
        'title' => 'Microsoft does not answer',
        'action' => 'A new attempt is made automatically.',
    ],
    'quota_low' => [
        'title' => 'not enough room',
        'action' => 'Increase the quota of this mailbox, then test it again.',
    ],
    'full' => [
        'title' => 'mailbox full',
        'action' => 'Increase its quota, then start again: the copy resumes where it stopped.',
    ],
    'unreadable' => [
        'title' => 'some messages cannot be read',
        'action' => 'Open them in the old mailbox to check them. The others are copied.',
    ],
    'not_tested' => [
        'title' => 'Not tested',
        'action' => 'Complete the passwords, then start the test.',
    ],
    'timeout' => [
        'title' => 'The copy took too long',
        'action' => 'It resumes automatically where it stopped.',
    ],
    'transfer_limit' => [
        'title' => 'Daily limit of the mail platform reached',
        'action' => 'The copy resumes by itself.',
    ],
    'too_many_errors' => [
        'title' => 'Too many errors',
        'action' => 'Read the error details, then start again. What is copied is kept.',
    ],
    'messages_missing' => [
        'title' => 'Some messages are not copied',
        'action' => 'Start again. If they are still missing, read the error details.',
    ],
    'messages_without_identity' => [
        'title' => 'Messages without a header',
        'action' => 'They cannot be recognised and were left out.',
    ],
    'duplicates_ignored' => [
        'title' => 'Repeated messages left out',
        'action' => 'Several messages of one folder have the same identifier. Usually they are copies of the same message.',
    ],
    'connection_lost' => [
        'title' => 'Connection lost',
        'action' => 'The copy resumes automatically where it stopped.',
    ],
    'append_refused' => [
        'title' => 'Messages refused by the destination',
        'action' => 'They are often too large. See the error details.',
    ],
    'folder_refused' => [
        'title' => 'Folder refused by the destination',
        'action' => 'Rename the folder at the source, then start again.',
    ],
    'folder_unreadable' => [
        'title' => 'A folder cannot be opened',
        'action' => 'See the error details, then start again.',
    ],
    'virus' => [
        'title' => 'Messages refused by the antivirus of the destination',
        'action' => 'The others are copied.',
    ],
    'flags' => [
        'title' => 'Some read or starred marks are not copied',
        'action' => 'The messages themselves are copied.',
    ],
    'search' => [
        'title' => 'A folder could not be searched',
        'action' => 'Start again.',
    ],
    'errors' => [
        'title' => 'Finished with errors',
        'action' => 'See the error details, then start again.',
    ],
    'out_of_memory' => [
        'title' => 'Not enough memory for this mailbox',
        'action' => 'It starts again automatically with more memory.',
    ],
    'interrupted' => [
        'title' => 'Service restarted',
        'action' => 'The copy resumes automatically.',
    ],
    'internal' => [
        'title' => 'Internal problem',
        'action' => 'Try again. If it comes back, contact the service.',
    ],
    'unreadable_report' => [
        'title' => 'Result not confirmed',
        'action' => 'Start again to check: nothing is copied twice.',
    ],
    'passwords_missing' => [
        'title' => 'Passwords missing or deleted',
        'action' => 'They are deleted after a while for safety. Type them again.',
    ],
    'passwords_outdated' => [
        'title' => 'The address or the server has changed',
        'action' => 'Type the passwords again: they are never sent to another server.',
    ],
    'passwords_unreadable' => [
        'title' => 'Stored passwords unreadable',
        'action' => 'Type them again and tell the service.',
    ],
    'microsoft_access_missing' => [
        'title' => 'Microsoft 365 access missing',
        'action' => 'Give it on the preparation page.',
    ],
    'too_many_attempts' => [
        'title' => 'Too many refused passwords',
        'action' => 'Check them, then try again in one hour.',
    ],
    'tenant_suspended' => [
        'title' => 'Access suspended',
        'action' => 'Contact the service.',
    ],
    'not_attested' => [
        'title' => 'Confirmation missing',
        'action' => 'Confirm that you are allowed to copy these mailboxes.',
    ],
    'not_approved' => [
        'title' => 'Approval withdrawn',
        'action' => 'Start the migration again to ask for it.',
    ],
    'destination_forbidden' => [
        'title' => 'Destination not allowed',
        'action' => 'This domain is not open to your organisation. Contact the service.',
    ],
    'destination_busy' => [
        'title' => 'Another copy is filling this mailbox',
        'action' => 'A new attempt is made automatically.',
    ],
    'all_mail_hidden' => [
        'title' => 'Archived messages are invisible',
        'action' => '"All Mail" is hidden in Gmail. Archived messages would not be copied.',
    ],
    'gmail_folder_limit' => [
        'title' => 'Folder perhaps limited by Gmail',
        'action' => 'A folder has a suspiciously round number of messages. Check the folder size limits in the Gmail settings.',
    ],
    'unmapped_folder' => [
        'title' => 'A special folder keeps its original name',
        'action' => 'Its messages are copied into a folder with the same name.',
    ],
    'box_to_create' => [
        'title' => 'mailbox to create',
        'action' => 'It does not exist yet. Create it yourself, or let MailPortage create it.',
    ],
    'box_present' => [
        'title' => 'the mailbox already exists',
        'action' => 'Type its current password.',
    ],
    'box_limit' => [
        'title' => 'mailbox not created, limit reached',
        'action' => 'SmarterMail refuses any new mailbox. Ask your provider to raise the limit, then start again. The administrator access will be asked again.',
    ],
    'box_name_taken' => [
        'title' => 'mailbox not created, address already in use',
        'action' => 'This address is already an alias or a mailing list. Remove it in SmarterMail, or choose another destination.',
    ],
    'box_password_rules' => [
        'title' => 'mailbox not created, password refused',
        'action' => 'The given password is too simple for this server. Give another one, longer, with capitals, small letters and digits, then create the mailbox.',
    ],
    'box_password_elsewhere' => [
        'title' => 'mailbox not created, password kept back',
        'action' => 'SmarterMail is at another address than the destination server. For safety, the password of your file is not sent there. Create the mailbox yourself, or remove this account and add it again without a destination password.',
    ],
    'box_not_created' => [
        'title' => 'mailbox not created',
        'action' => 'SmarterMail refused this address without saying why. Create it in SmarterMail, then test again.',
    ],
    'admin_refused' => [
        'title' => 'Administrator refused',
        'action' => 'Check the address and the password of the domain administrator.',
    ],
    'admin_two_factor' => [
        'title' => 'This administrator uses two-factor authentication',
        'action' => 'MailPortage cannot type the code. In SmarterMail, create another domain administrator without two-factor authentication for the time of the creation, then delete it.',
    ],
    'admin_not_domain_admin' => [
        'title' => 'This account does not administer the domain',
        'action' => 'Ask your provider to give it the domain administrator role, then check again.',
    ],
    'admin_unreachable' => [
        'title' => 'SmarterMail does not answer',
        'action' => 'Check its address. It must be reachable from the Internet over HTTPS. Then try again.',
    ],
    'admin_certificate' => [
        'title' => 'Invalid SmarterMail certificate',
        'action' => 'For safety, the password was not sent. The provider must install a valid certificate.',
    ],
    'admin_not_smartermail' => [
        'title' => 'This is not a SmarterMail address',
        'action' => 'Type the address that you use to open SmarterMail in a browser.',
    ],
    'admin_access_missing' => [
        'title' => 'Administrator access expired',
        'action' => 'Give it again.',
    ],
    'waiting_memory' => [
        'title' => 'Waiting for memory on the service',
        'action' => 'This mailbox starts by itself as soon as other copies end.',
    ],
];
