# MailPortage

Self-hosted service that copies mailboxes from any IMAP server to any other: give a source and a destination, it syncs.
Nothing is ever deleted, on either side. Built on [imapsync](https://imapsync.lamiral.info/) by Gilles Lamiral.

**Status: under development.** The copy engine, the queue, the isolation between customers, sign-in, user management
and the migration pages (preparation, CSV import, account test, corrections, live progress) work and are tested.
Still to come: administration pages, PDF report, connecting Microsoft 365 from the browser.

## Principles

- **Customers are isolated twice**: in the application and in PostgreSQL (row level security, one role per program).
- **The web application cannot read a mailbox password.** It seals passwords with a public key; only the copy service
  can open them. A password is bound to its server and user: it cannot be sent anywhere else.
- **One throwaway container per copy**, without Internet access, without privileges, with secrets in memory only.
  Its only way out is a gateway that refuses internal addresses on the very connection it opens.
- **A run adds only what is missing.** Deleting options do not exist in the code.
- **Honest results**: a copy with ignored or failed messages is never shown as a success.
- **Missing mailboxes can be created on SmarterMail** with the administrator of the domain. Existing mailboxes are never
  changed. The administrator access is sealed like the passwords and erased as soon as the mailboxes are created. The
  generated passwords can be downloaded once, by a manager, with a two-factor code; the copy service seals them for that
  single request, so they are never readable in the database.
- **No password guessing**: refused passwords are counted per mailbox and per customer, and never retried.

## Before a migration

| Side | What its administrator or users do first |
|---|---|
| Google Workspace, Gmail | Allow IMAP for any mail client (administrator), turn on 2-Step Verification, create one app password per mailbox, set no IMAP folder size limit, show "All Mail" in IMAP |
| Microsoft 365 | Run [`scripts/microsoft365.ps1`](scripts/microsoft365.ps1): it registers an application limited to the listed mailboxes. No mailbox password is needed |
| Any other IMAP server | Know the server name; port 993 (TLS) or 143 (STARTTLS) with a valid certificate |

Microsoft access tokens last about an hour. The copy service renews them during the copy, at half their life.
Changing the password of a Google account cancels its app passwords. When a password is refused, before or during a copy,
the copy stops at the first refusal, waits for the new password and then resumes.

## Large migrations

- Many copies run at the same time, one container each. Limits: in total, per customer, per server, and a memory budget.
- The largest mailboxes start first. A mailbox is never copied twice at once.
- **A stopped copy resumes where it was.** What is already at the destination is recognised and skipped, and the queue
  lives in PostgreSQL. No temporary file matters: a crash, a reboot or a daily provider limit never restarts from zero.
- Measured with 100,000 messages of 4 KB in one folder: 2 minutes to find the resume point, about 1 GB of memory.
  Memory follows the largest folder (8.5 KB per message), and each copy gets what its own mailbox needs.
- Measured towards SmarterMail on one 8-core machine, with 75 KB messages: 17 messages per second with one copy, 133 with eight.

| Setting (`settings`, `tenants`, `host_limits` tables) | Default |
|---|---|
| copies in total | 10 |
| copies per customer | 3 |
| copies per server (Gmail and Microsoft 365 excepted) | 5 |
| memory for all copies | 6 GB |
| share of this memory for one customer (`tenant_memory_percent`) | 50 %, set 100 when there is only one |

## Try it

```bash
./setup.sh                                                          # creates .env and the master key
docker compose -f compose.yml -f compose.dev.yml up -d --build      # http://127.0.0.1:8083, emails on port 8026
docker compose exec web php artisan mailportage:customer "Company" "Ann" ann@example.org
docker compose exec web php artisan mailportage:approve             # first migration of each customer: list, then approve
```

## Behind HTTPS

Set in `.env`, then restart: `APP_URL` (the `https://` address, used in every email), `SESSION_SECURE_COOKIE=true`, and
`MP_TRUSTED_PROXIES` (the exact address of the proxy, or `gateway` when it runs on the same machine). The service refuses to run with an `https://` address and no trusted proxy: all visitors would
share one limit of sign-in attempts. Emails are only sent to a server that offers TLS (`MAIL_REQUIRE_TLS`).

## Layout

| Folder | Role |
|---|---|
| `web/` | Laravel application (customers, migrations, passwords, audit) |
| `database/schema.sql` | tables, rules and rights; the reference for what each program may do |
| `cmd/runner` | copy service: takes runs from the queue, survives a crash |
| `cmd/relay` | network gateway of one copy |
| `cmd/jobinit` | first process of a copy container |
| `internal/` | engine, queue, folder mapping, log reading, final status |
| `test/e2e` | laboratory with real throwaway servers (Dovecot, SmarterMail, PostgreSQL) |

## Development

Only Docker is needed.

```bash
./dev.sh test     # Go unit tests
./dev.sh web      # web application tests, with PostgreSQL
./dev.sh e2e      # complete laboratory, about 8 minutes
./dev.sh clean    # remove leftovers of an interrupted laboratory
```

The laboratory and the copy service drive Docker through its socket, which gives full control of the machine.
Run the service on a dedicated host, with rootless Docker.

## Known limits

- IMAP carries messages and folders only: no contacts, calendars, rules or signatures.
- Messages are identified by `Message-Id`. Two different messages with the same identifier in one folder count as one;
  the run then ends with a warning.
- With open registration of destinations, a manager can find out that an address or a domain already belongs to another
  customer of the service (not which one): reserve the domains of your customers, or invite only people you know.
- SmarterMail does not return the `Received` header in a partial fetch, and rewrites two malformed identifiers
  (duplicated header, bytes that are not UTF-8): such messages are copied again at each run.

## License

[AGPL-3.0](LICENSE). imapsync is a separate program under its own license, the NOLIMIT Public License.
