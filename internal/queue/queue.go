// Package queue is the PostgreSQL work queue. The database is the only source
// of truth: after a crash, what it says is what happened.
package queue

import (
	"context"
	"encoding/json"
	"errors"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

type Queue struct{ DB *pgxpool.Pool }

type Job struct {
	ID, TenantID, MailboxID, Kind  string
	Attempt                        int
	SourceProfile, SourceHost      string
	SourcePort                     int
	SourceUser                     string
	DestProfile, DestHost          string
	DestPort                       int
	DestUser                       string
	IncludeJunk, IncludeBin, After bool
	Allowed                        bool
	Moved                          bool // the source server changed since the run was queued
	Blocked                        bool // too many refused passwords meanwhile
	SourceInsecure, DestInsecure   bool
	SecretDays, MemoryMB           int
	WrappedKey, SourceSealed       []byte
	DestSealed                     []byte
	TransferID                     string
	SourceApp, DestApp             *App
}

// App is a Microsoft application given by the customer, still sealed.
type App struct {
	DirectoryID, ClientID string
	Sealed                []byte
}

const claimLock = 0x6d706f7274 // any constant, shared by all runners

// Claim takes the next run, fairly: the tenant with the fewest running copies
// first, then the one served the longest time ago.
func (q *Queue) Claim(ctx context.Context) (*Job, error) {
	tx, err := q.DB.Begin(ctx)
	if err != nil {
		return nil, err
	}
	defer tx.Rollback(ctx)
	if _, err := tx.Exec(ctx, `SELECT pg_advisory_xact_lock($1)`, claimLock); err != nil {
		return nil, err
	}
	var id string
	err = tx.QueryRow(ctx, `
WITH running AS (SELECT tenant_id, source_host, dest_host, dest_lock, memory_mb FROM runs WHERE state = 'running')
SELECT r.id FROM runs r JOIN tenants t ON t.id = r.tenant_id CROSS JOIN settings s
WHERE r.state = 'queued' AND NOT r.stop_requested AND r.not_before <= now()
  AND t.status = 'active' AND NOT s.paused
  AND (SELECT count(*) FROM running) < s.max_running
  AND (SELECT count(*) FROM running x WHERE x.tenant_id = r.tenant_id) < t.max_running
  AND (SELECT count(*) FROM running x WHERE x.source_host = r.source_host)
    < coalesce((SELECT h.max_running FROM host_limits h WHERE h.host = r.source_host), s.max_per_host)
  AND (SELECT count(*) FROM running x WHERE x.dest_host = r.dest_host)
    < coalesce((SELECT h.max_running FROM host_limits h WHERE h.host = r.dest_host), s.max_per_host)
  -- a mailbox larger than the whole budget still runs, alone
  AND (NOT EXISTS (SELECT 1 FROM running) OR (SELECT sum(memory_mb) FROM running) + r.memory_mb <= s.max_memory_mb)
  AND (NOT EXISTS (SELECT 1 FROM running x WHERE x.tenant_id = r.tenant_id)
    OR (SELECT sum(memory_mb) FROM running x WHERE x.tenant_id = r.tenant_id) + r.memory_mb <= s.max_memory_mb * s.tenant_memory_percent / 100)
  AND NOT EXISTS (SELECT 1 FROM running x WHERE x.dest_lock = r.dest_lock)
  AND NOT EXISTS (SELECT 1 FROM host_health h WHERE h.tenant_id = r.tenant_id AND h.host = r.dest_host AND h.hold_until > now())
ORDER BY (SELECT count(*) FROM running x WHERE x.tenant_id = r.tenant_id),
  (SELECT max(started_at) FROM runs p WHERE p.tenant_id = r.tenant_id) NULLS FIRST,
  r.priority, r.bytes DESC, r.queued_at, r.id -- the longest first, so that none is left alone at the end
LIMIT 1`).Scan(&id)
	if errors.Is(err, pgx.ErrNoRows) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	j := &Job{}
	err = tx.QueryRow(ctx, `
UPDATE runs r SET state = 'running', started_at = clock_timestamp(), heartbeat_at = clock_timestamp()
FROM mailboxes m, transfers t, tenants c
WHERE r.id = $1 AND m.id = r.mailbox_id AND t.id = m.transfer_id AND c.id = r.tenant_id
RETURNING r.id, r.tenant_id, m.id, r.kind, r.attempt, t.source_profile, coalesce(m.source_host, t.source_host), t.source_port, m.source_user,
  t.dest_profile, t.dest_host, t.dest_port, m.dest_user, t.include_junk, t.include_bin, t.after_cutover,
  coalesce(destination_allowed(r.tenant_id, t.dest_host, m.dest_user), false) AND t.dest_host = r.dest_host
    AND (r.kind = 'check' OR t.state = 'approved'),
  coalesce(m.source_host, t.source_host) <> r.source_host,
  too_many_refusals(r.tenant_id, ARRAY[account_key('source', coalesce(m.source_host, t.source_host), m.source_user), account_key('dest', t.dest_host, m.dest_user)]),
  EXISTS (SELECT 1 FROM tls_exceptions e WHERE e.tenant_id = r.tenant_id AND e.host = coalesce(m.source_host, t.source_host)),
  EXISTS (SELECT 1 FROM tls_exceptions e WHERE e.tenant_id = r.tenant_id AND e.host = t.dest_host),
  c.secret_days, r.memory_mb, c.wrapped_private_key,
  (SELECT sealed FROM secrets WHERE mailbox_id = m.id AND side = 'source' AND expires_at > now()),
  (SELECT sealed FROM secrets WHERE mailbox_id = m.id AND side = 'dest' AND expires_at > now())`, id).Scan(
		&j.ID, &j.TenantID, &j.MailboxID, &j.Kind, &j.Attempt, &j.SourceProfile, &j.SourceHost, &j.SourcePort, &j.SourceUser,
		&j.DestProfile, &j.DestHost, &j.DestPort, &j.DestUser, &j.IncludeJunk, &j.IncludeBin, &j.After,
		&j.Allowed, &j.Moved, &j.Blocked, &j.SourceInsecure, &j.DestInsecure, &j.SecretDays, &j.MemoryMB, &j.WrappedKey, &j.SourceSealed, &j.DestSealed)
	if err != nil {
		return nil, err
	}
	rows, err := tx.Query(ctx, `SELECT m.transfer_id::text, a.side, a.directory_id::text, a.client_id::text, a.sealed FROM mailboxes m
LEFT JOIN microsoft_apps a ON a.transfer_id = m.transfer_id AND a.expires_at > now() WHERE m.id = $1`, j.MailboxID)
	if err != nil {
		return nil, err
	}
	for rows.Next() {
		var side, dir, client *string
		var sealed []byte
		if err := rows.Scan(&j.TransferID, &side, &dir, &client, &sealed); err != nil {
			return nil, err
		}
		if side == nil {
			continue
		}
		app := &App{*dir, *client, sealed}
		if *side == "source" && j.SourceProfile == "microsoft" {
			j.SourceApp = app
		} else if *side == "dest" && j.DestProfile == "microsoft" {
			j.DestApp = app
		}
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}
	if j.Kind == "sync" {
		if _, err := tx.Exec(ctx, `UPDATE mailboxes SET state = 'running', reason = NULL, updated_at = now() WHERE id = $1`, j.MailboxID); err != nil {
			return nil, err
		}
	}
	return j, tx.Commit(ctx)
}

// Beat records that the run is alive and tells whether a stop was asked.
func (q *Queue) Beat(ctx context.Context, id string, progress any) (stop bool, err error) {
	var p []byte
	if progress != nil {
		if p, err = json.Marshal(progress); err != nil {
			return false, err
		}
	}
	err = q.DB.QueryRow(ctx, `UPDATE runs r SET heartbeat_at = now(), progress = coalesce($2::jsonb, progress)
WHERE id = $1 AND state = 'running' RETURNING stop_requested OR (SELECT status <> 'active' FROM tenants t WHERE t.id = r.tenant_id)`, id, p).Scan(&stop)
	if errors.Is(err, pgx.ErrNoRows) {
		return true, nil // the run or its tenant was deleted
	}
	return stop, err
}

// Reserve corrects the memory of a run once its folders are known. It says no
// when the budget, or the share of the tenant, has no room left.
func (q *Queue) Reserve(ctx context.Context, id string, mb int) (ok bool, err error) {
	err = pgx.BeginFunc(ctx, q.DB, func(tx pgx.Tx) error {
		if _, err := tx.Exec(ctx, `SELECT pg_advisory_xact_lock($1)`, claimLock); err != nil {
			return err
		}
		tag, err := tx.Exec(ctx, `WITH others AS (SELECT tenant_id, memory_mb FROM runs WHERE state = 'running' AND id <> $1)
UPDATE runs r SET memory_mb = $2 FROM settings s WHERE r.id = $1 AND r.state = 'running' AND ($2 <= r.memory_mb OR (
  (NOT EXISTS (SELECT 1 FROM others) OR (SELECT sum(memory_mb) FROM others) + $2 <= s.max_memory_mb)
  AND (NOT EXISTS (SELECT 1 FROM others o WHERE o.tenant_id = r.tenant_id)
    OR (SELECT sum(memory_mb) FROM others o WHERE o.tenant_id = r.tenant_id) + $2 <= s.max_memory_mb * s.tenant_memory_percent / 100)))`, id, mb)
		ok = tag.RowsAffected() == 1
		return err
	})
	return ok, err
}

type End struct {
	Status, Reason string
	Code           int
	Report         any
	Progress       any
	Log            string
	RetryAt        *time.Time // a new attempt is queued for that time
	SecretDays     int
	Messages       int64 // 0 = not known
	Bytes          int64
	MemoryMB       int
	Warnings       []string
	Progressed     bool // messages were copied: the count of attempts starts again
	// Refused lists the sides that refused to sign in, whatever the reason shown.
	Refused []string
}

func (q *Queue) Finish(ctx context.Context, j *Job, e End) error {
	report, err := json.Marshal(e.Report)
	if err != nil {
		return err
	}
	prog, err := json.Marshal(e.Progress)
	if err != nil {
		return err
	}
	tx, err := q.DB.Begin(ctx)
	if err != nil {
		return err
	}
	defer tx.Rollback(ctx)
	// Before anything else: a customer may have deleted the run meanwhile.
	for _, side := range e.Refused {
		host, user := j.SourceHost, j.SourceUser
		if side == "dest" {
			host, user = j.DestHost, j.DestUser
		}
		if _, err := tx.Exec(ctx, `INSERT INTO auth_failures (account, tenant_id) VALUES (account_key($1, $2, $3), $4)`, side, host, user, j.TenantID); err != nil {
			return err
		}
	}
	tag, err := tx.Exec(ctx, `UPDATE runs SET state = 'done', status = $2, reason = nullif($3, ''), exit_code = $4, report = $5, progress = $6,
log = $7, finished_at = clock_timestamp() WHERE id = $1 AND state = 'running'`, j.ID, e.Status, e.Reason, e.Code, report, prog, e.Log)
	if err != nil {
		return err
	}
	if tag.RowsAffected() == 0 {
		return tx.Commit(ctx) // deleted meanwhile
	}
	if e.Warnings != nil {
		if _, err := tx.Exec(ctx, `UPDATE mailboxes SET warnings = $2 WHERE id = $1`, j.MailboxID, e.Warnings); err != nil {
			return err
		}
	}
	if e.Messages > 0 || e.MemoryMB > 0 {
		if _, err := tx.Exec(ctx, `UPDATE mailboxes SET messages = CASE WHEN $2 > 0 THEN $2 ELSE messages END,
bytes = CASE WHEN $2 > 0 THEN $3 ELSE bytes END, memory_mb = CASE WHEN $4 > 0 THEN $4 ELSE memory_mb END WHERE id = $1`,
			j.MailboxID, e.Messages, e.Bytes, e.MemoryMB); err != nil {
			return err
		}
	}
	state := e.Status
	if j.Kind == "check" && (state == "success" || state == "warnings") {
		state = "ready"
	}
	if _, err := tx.Exec(ctx, `UPDATE mailboxes SET state = $2, reason = nullif($3, ''), updated_at = now(),
last_success_at = CASE WHEN $4 THEN now() ELSE last_success_at END,
presence = CASE WHEN presence = 'absent' AND $2 IN ('ready', 'success', 'warnings') THEN 'present' ELSE presence END WHERE id = $1`, j.MailboxID, state, e.Reason, j.Kind == "sync" && e.Status == "success"); err != nil {
		return err
	}
	if _, err := tx.Exec(ctx, `UPDATE secrets SET expires_at = now() + make_interval(days => $2) WHERE mailbox_id = $1 AND expires_at > now()`, j.MailboxID, e.SecretDays); err != nil {
		return err
	}
	if _, err := tx.Exec(ctx, `UPDATE microsoft_apps a SET expires_at = now() + make_interval(days => $2) FROM mailboxes m WHERE m.id = $1 AND a.transfer_id = m.transfer_id AND a.expires_at > now()`, j.MailboxID, e.SecretDays); err != nil {
		return err
	}
	if e.RetryAt != nil {
		// A rule may have changed since: then the run simply ends here.
		if _, err := tx.Exec(ctx, `SAVEPOINT retry`); err != nil {
			return err
		}
		attempt := j.Attempt + 1
		if e.Progressed || e.Status == "paused_quota" {
			attempt = 1
		}
		if _, err := tx.Exec(ctx, `INSERT INTO runs (tenant_id, mailbox_id, kind, attempt, not_before, reason) VALUES ($1, $2, $3, $4, $5, $6)`,
			j.TenantID, j.MailboxID, j.Kind, attempt, *e.RetryAt, e.Reason); err != nil {
			if _, err := tx.Exec(ctx, `ROLLBACK TO SAVEPOINT retry`); err != nil {
				return err
			}
		}
	}
	return tx.Commit(ctx)
}

// Recover takes up again the runs that nobody executes: all of them at start-up,
// later those whose end could not be saved. A lost run would keep its place and
// its memory for ever.
func (q *Queue) Recover(ctx context.Context, active []string, wait time.Duration) (int, error) {
	if active == nil {
		active = []string{} // nil would be NULL, which matches no row at all
	}
	rows, err := q.DB.Query(ctx, `SELECT r.id, r.tenant_id, r.mailbox_id, r.kind, r.attempt, r.stop_requested, t.secret_days FROM runs r JOIN tenants t ON t.id = r.tenant_id
WHERE r.state = 'running' AND NOT (r.id::text = ANY ($1))`, active)
	if err != nil {
		return 0, err
	}
	type lost struct {
		Job
		stop bool
	}
	all, err := pgx.CollectRows(rows, func(r pgx.CollectableRow) (l lost, err error) {
		err = r.Scan(&l.ID, &l.TenantID, &l.MailboxID, &l.Kind, &l.Attempt, &l.stop, &l.SecretDays)
		return l, err
	})
	if err != nil {
		return 0, err
	}
	for _, l := range all {
		at := time.Now().Add(wait)
		e := End{Status: "failed", Reason: "interrupted", RetryAt: &at, SecretDays: l.SecretDays}
		if l.stop {
			e = End{Status: "stopped", SecretDays: l.SecretDays}
		}
		l.Attempt-- // not the fault of the mailbox: this attempt does not count
		if err := q.Finish(ctx, &l.Job, e); err != nil {
			return 0, err
		}
	}
	return len(all), nil
}

// Housekeeping ends stopped waiting runs and forgets what must be forgotten.
func (q *Queue) Housekeeping(ctx context.Context) error {
	for _, sql := range []string{
		`WITH s AS (UPDATE runs SET state = 'done', status = 'stopped', reason = NULL, finished_at = now() WHERE state = 'queued' AND stop_requested RETURNING mailbox_id)
UPDATE mailboxes SET state = 'stopped', reason = NULL, updated_at = now() WHERE id IN (SELECT mailbox_id FROM s)`,
		// A nightly copy of hundreds of mailboxes writes many logs and reports: keep the last five,
		// and the last finished copy of each mailbox: the final report is made from it.
		`UPDATE runs SET log = NULL, report = NULL WHERE id IN (SELECT id FROM (SELECT id, row_number() OVER (PARTITION BY mailbox_id ORDER BY started_at DESC) n
FROM runs WHERE state = 'done' AND (log IS NOT NULL OR report IS NOT NULL)) x WHERE n > 5)
  AND id NOT IN (SELECT DISTINCT ON (mailbox_id) id FROM runs WHERE kind = 'sync' AND status IN ('success', 'warnings') ORDER BY mailbox_id, finished_at DESC)`,
		`SELECT queue_waiting()`,
		`DELETE FROM secrets WHERE expires_at <= now()`,
		`DELETE FROM microsoft_apps WHERE expires_at <= now()`,
		`DELETE FROM dest_admins WHERE expires_at <= now()`,
		`DELETE FROM tasks WHERE state = 'done' AND (finished_at < now() - interval '7 days' OR (kind = 'handover' AND finished_at < now() - interval '2 minutes'))`,
		`DELETE FROM auth_failures WHERE at < now() - interval '2 days'`,
		`DELETE FROM account_usage WHERE at < now() - interval '2 days'`,
		`INSERT INTO runner_status (id) VALUES (true) ON CONFLICT (id) DO UPDATE SET heartbeat_at = now()`,
	} {
		if _, err := q.DB.Exec(ctx, sql); err != nil {
			return err
		}
	}
	return nil
}

// Used returns the bytes of the last 24 hours and when the oldest of them expire.
func (q *Queue) Used(ctx context.Context, account string) (n int64, frees time.Time, err error) {
	err = q.DB.QueryRow(ctx, `SELECT coalesce(sum(bytes), 0)::bigint, coalesce(min(at), now()) + interval '24 hours 5 minutes'
FROM account_usage WHERE account = $1 AND at > now() - interval '24 hours'`, account).Scan(&n, &frees)
	return
}

func (q *Queue) AddUse(ctx context.Context, account string, n int64) error {
	_, err := q.DB.Exec(ctx, `INSERT INTO account_usage (account, bytes) VALUES ($1, $2)`, account, n)
	return err
}

// Health suspends new copies of a tenant to a server after a series of errors.
func (q *Queue) Health(ctx context.Context, tenant, host string, ok bool) error {
	if ok {
		_, err := q.DB.Exec(ctx, `INSERT INTO host_health (tenant_id, host) VALUES ($1, $2) ON CONFLICT (tenant_id, host) DO UPDATE SET errors = 0, hold_until = NULL`, tenant, host)
		return err
	}
	_, err := q.DB.Exec(ctx, `INSERT INTO host_health AS h (tenant_id, host, errors) VALUES ($1, $2, 1) ON CONFLICT (tenant_id, host) DO UPDATE SET errors = h.errors + 1,
hold_until = CASE WHEN h.errors + 1 >= (SELECT errors_before_hold FROM settings) THEN now() + interval '15 minutes' ELSE h.hold_until END`, tenant, host)
	return err
}
