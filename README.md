# MailPortage

**Self-hosted mailbox migration, from any IMAP server to any other.**

[![License: AGPL-3.0](https://img.shields.io/badge/license-AGPL--3.0-0c5a44)](LICENSE)
![Status: under development](https://img.shields.io/badge/status-under%20development-e4570b)
![Runs on Docker](https://img.shields.io/badge/runs%20on-Docker-0f2b23)

MailPortage is a web service that lets the people who own the mailboxes run the migration themselves. They choose a
source and a destination, send a list of accounts, test every one of them, then follow the copy live. The copying is
done by [imapsync](https://imapsync.lamiral.info/); MailPortage adds the pages, the queue, the resuming, the isolation
between customers and the protection of passwords.

It is made for hosting providers, IT departments and consultants who move many mailboxes, for one organisation or for
several at once.

![Progress of a migration: 48 mailboxes, 24 finished, 3 to correct](docs/images/progress.png)

> [!WARNING]
> **Not ready for production yet.** The migration and the administration work and are tested, but there is no upgrade
> path between versions: a new version may need a new database.

## Contents

[Features](#features) · [Supported platforms](#supported-platforms) · [Quick start](#quick-start) ·
[Production](#production) · [Large migrations](#large-migrations) · [How it works](#how-it-works) ·
[Security](#security) · [Known limits](#known-limits) · [Development](#development) · [License](#license)

## Features

**For the people who migrate**

- A path in five steps: route, preparation, accounts, test, start. The preparation page lists what to set up first on
  each platform.
- Accounts imported from a CSV file, with each wrong line explained and corrected on the page.
- Every account is tested before anything is copied. Start the ones that are ready, or wait until all are.
- A refused password can be corrected at any time, on either side: the copy resumes where it was.
- After the first copy, new messages can be copied every day for 14 days, while the mail service is switched over.
- Emails when a migration is approved or finished, and when accounts need a correction.
- Missing mailboxes can be created on SmarterMail, and their new passwords downloaded once.
- A final report, in PDF and CSV: both sides compared account by account and folder by folder, and the messages that
  could not be copied, with the answer of the server.
- One button ends the migration and deletes its passwords.
- English and French, on a computer or a phone.

**For the people who run the service**

- Administration pages: live supervision, customers and their limits, approval of first migrations, emergency stop,
  audit log and settings.
- Emails when a migration waits for approval, when a server fails and when the copy service goes silent.
- Several customers on one installation, each with its own managers and viewers.
- Many copies at the same time, within limits per customer, per server and for the memory of the machine.
- A copy interrupted by a crash, a restart or a daily limit of the provider resumes by itself.
- **Nothing is ever deleted**, on either side: the options of imapsync that delete do not exist in the code.
- A copy with ignored or failed messages is never shown as a success.

<table>
<tr>
<td width="74%"><img src="docs/images/account-test.png" alt="Result of the account test, with the accounts to correct"></td>
<td><img src="docs/images/phone.png" alt="Progress of the same migration on a phone"></td>
</tr>
</table>

## Supported platforms

Every platform can be a source or a destination.

| Platform | What it needs |
|---|---|
| Google Workspace, Gmail | IMAP allowed, 2-Step Verification, and one [app password](https://support.google.com/accounts/answer/185833) per mailbox |
| Microsoft 365 | One application registered in the customer's directory by [`scripts/microsoft365.ps1`](scripts/microsoft365.ps1), limited to the listed mailboxes. No mailbox password |
| SmarterMail | The password of each mailbox. With a domain administrator, missing mailboxes can be created |
| Exchange Server, Zimbra, cPanel, Plesk, any IMAP server | The password of each mailbox, port 993 (TLS) or 143 (STARTTLS), and a valid certificate |

> [!NOTE]
> The laboratory of this project runs real Dovecot and SmarterMail servers. Gmail and Microsoft 365 are reproduced there
> from their documentation; reports from real accounts are welcome.

## Quick start

You need a 64-bit Linux machine with Docker and Docker Compose. Nothing else is installed on it.

```bash
git clone https://github.com/lberrezoug/mailportage.git
cd mailportage
./setup.sh                                                       # creates .env and the master key
docker compose -f compose.yml -f compose.dev.yml up -d --build   # the first build takes a few minutes
docker compose exec web php artisan mailportage:operator "Your name" you@example.org
```

1. Open the invitation at <http://127.0.0.1:8026>. This trial setup keeps every email there and sends none.
2. Choose a password and set up two-factor authentication, which is required for everyone.
3. On the page **Customers**, create a customer. Its manager receives an invitation in the same way.
4. In another browser, sign in as this manager and create a migration.
5. The first migration of each customer waits for your approval on the page **Supervision**.

Customers and approvals are also available on the command line: `mailportage:customer` and `mailportage:approve`.

To remove the trial with its data: `docker compose -f compose.yml -f compose.dev.yml down -v`.

## Production

Use a dedicated machine. The copy service drives Docker through its socket, which gives full control of the host:
prefer rootless Docker, with `DOCKER_SOCKET` set to its socket.

Edit `.env`, then run `docker compose up -d --build` without `compose.dev.yml`.

| Variable | Value |
|---|---|
| `APP_URL` | The public `https://` address. Links in emails always use it |
| `SESSION_SECURE_COOKIE` | `true` |
| `MP_TRUSTED_PROXIES` | Exact address of the reverse proxy, or `gateway` when it runs on the same machine |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Your mail server. TLS is required; for port 465 add `MAIL_SCHEME=smtps` |
| `APP_NAME` | Name shown on the pages and in emails |
| `APP_TIMEZONE` | Time zone of the dates, for example `Europe/Paris` |

The web port only listens on `127.0.0.1`. Put an HTTPS reverse proxy in front of it, for example with Caddy:

```caddyfile
migration.example.com {
    reverse_proxy 127.0.0.1:8083
}
```

Then sign in, open **Settings** and send yourself a test email: invitations and alerts depend on it.

**Backups.** Keep the database and `secrets/master_key` in two different places. Together they open the stored
passwords; without the key, those passwords are lost and have to be typed again.

```bash
docker compose exec -T db pg_dump -U postgres mailportage > mailportage.sql
```

## Large migrations

The largest mailboxes start first, and what is already at the destination is recognised and skipped. The queue lives in
PostgreSQL, so no temporary file matters for resuming.

| Limit | Page | Default |
|---|---|---|
| Copies in total | Settings | 10 |
| Copies per customer | the customer | 3 |
| Copies per server, except Gmail and Microsoft 365 | Settings | 5 |
| Memory for all copies | Settings | 6 GB |
| Share of this memory for one customer | Settings | 50 % |

For a single large customer, raise its number of copies and set the memory share to 100.

Measured on one 8-core machine:

- **Speed towards SmarterMail**, with messages of 75 KB: 17 messages per second with one copy, 133 with eight.
- **Resuming** a folder of 100,000 messages: 2 minutes to find where to continue.
- **Memory**: about 165 MB per copy, plus 8.5 KB per message of its largest folder.

Providers have daily limits of their own. For Gmail, copies pause before the limit and resume the next day.

## How it works

```mermaid
flowchart LR
  browser([Browser]) --> web[Web application<br>Laravel]
  web -->|sealed passwords,<br>requests| db[(PostgreSQL)]
  runner[Copy service<br>Go] -->|takes runs,<br>writes results| db
  runner -->|starts one pair<br>per copy| job
  subgraph copy [Private network, one per copy]
    job[imapsync<br>no Internet access] --> gateway[Gateway<br>public addresses only]
  end
  gateway --> source([Source])
  gateway --> destination([Destination])
```

| Folder | Role |
|---|---|
| `web/` | Web application: pages of the customers and of the administration |
| `database/schema.sql` | Tables, rules and rights: the reference for what each program may do |
| `cmd/runner` | Copy service |
| `cmd/jobinit`, `cmd/relay` | First process and network gateway of a copy |
| `internal/` | Engine, queue, folder mapping, reading of the imapsync output |
| `test/e2e/` | Laboratory with real throwaway mail servers |

## Security

Migrating mailboxes means holding the passwords of other people. The design starts from there.

- **The web application cannot read a stored mailbox password.** It seals each one with a public key; only the copy
  service can open it, and only for the server and the user it was given for. Passwords expire after 30 days by default.
- **Customers are isolated twice**, in the application and in PostgreSQL (row level security, one role per program).
- **Each copy runs in a throwaway container** without privileges, with its secrets in memory. Its gateway refuses
  internal addresses on the very connection it opens.
- **The service cannot be used to guess passwords.** Refusals are counted per mailbox and per customer, and a refused
  password is never tried again automatically.
- **The destination administrator** used to create mailboxes is erased once they are created, after a day at the latest.
  The new passwords are given once, to a manager, against a two-factor code.

**Found a vulnerability?** Please do not open a public issue. Report it privately from the
[Security tab](https://github.com/lberrezoug/mailportage/security/advisories/new).

## Known limits

- IMAP carries messages and folders only. Contacts, calendars, rules and signatures are not copied.
- Messages are recognised by their `Message-Id`. Two different messages of one folder with the same identifier count as
  one, and the copy ends with a warning.
- SmarterMail rewrites some malformed identifiers (repeated header, bytes that are not UTF-8). Those messages are copied
  again each time.
- Creating mailboxes needs a SmarterMail reachable by HTTPS on port 443, and a domain administrator without two-factor
  authentication.
- A manager can find out that an address or a domain already belongs to another customer of the service, not which one.

## Development

Only Docker is needed.

```bash
./dev.sh test     # unit tests of the Go programs
./dev.sh web      # tests of the web application, with PostgreSQL
./dev.sh e2e      # laboratory with real mail servers, about 15 minutes
./dev.sh fmt      # format the Go code
./dev.sh clean    # remove what an interrupted laboratory left
```

Stop the local copy service before the laboratory: `docker compose stop runner`.

Issues and pull requests are welcome. For a change in the copy engine, run the laboratory and say so in the pull request.

## License

MailPortage is free software under the [GNU Affero General Public License v3.0](LICENSE): if you offer a modified
version as a service, its users must be able to get the source code.

[imapsync](https://github.com/imapsync/imapsync), by Gilles Lamiral, is a separate program under its own license.
