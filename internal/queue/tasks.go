package queue

import (
	"context"
	"errors"
	"time"

	"github.com/jackc/pgx/v5"
)

// Task is work on a whole transfer, asked by the customer.
type Task struct {
	ID, TenantID, TransferID, Kind string
	DestHost                       string
	AdminHost, AdminUser           string // empty when the access has expired
	AdminSealed                    []byte
	WrappedKey, TenantKey          []byte
	PublicKey                      []byte
	SecretDays                     int
	Created                        time.Time
	Blocked                        bool // too many refused passwords meanwhile
}

// ClaimTask takes the next task, fairly. Handovers are asked for separately:
// somebody waits for them in front of a page.
func (q *Queue) ClaimTask(ctx context.Context, handover bool) (*Task, error) {
	t := &Task{}
	err := q.DB.QueryRow(ctx, `
WITH running AS (SELECT k.tenant_id, a.host, lower(a.admin_user) admin FROM tasks k LEFT JOIN dest_admins a ON a.transfer_id = k.transfer_id
  WHERE k.state = 'running' AND (k.kind = 'handover') = $1),
next AS (SELECT k.id FROM tasks k JOIN tenants c ON c.id = k.tenant_id LEFT JOIN dest_admins a ON a.transfer_id = k.transfer_id CROSS JOIN settings s
  WHERE k.state = 'queued' AND (k.kind = 'handover') = $1 AND c.status = 'active' AND ($1 OR NOT s.paused)
    AND (SELECT count(*) FROM running x WHERE x.tenant_id = k.tenant_id) < 2
    -- one sign-in at a time for an administrator: refusals are counted in between
    AND ($1 OR NOT EXISTS (SELECT 1 FROM running x WHERE x.host = a.host AND x.admin = lower(a.admin_user)))
  ORDER BY (SELECT count(*) FROM running x WHERE x.tenant_id = k.tenant_id), k.created_at LIMIT 1 FOR UPDATE OF k SKIP LOCKED),
mine AS (UPDATE tasks k SET state = 'running' FROM next WHERE k.id = next.id RETURNING k.*)
SELECT k.id, k.tenant_id, k.transfer_id, k.kind, t.dest_host, coalesce(a.host, ''), coalesce(a.admin_user, ''), a.sealed,
  c.wrapped_private_key, c.public_key, k.public_key, c.secret_days, k.created_at,
  a.host IS NOT NULL AND too_many_refusals(k.tenant_id, ARRAY[account_key('admin', a.host, a.admin_user)])
FROM mine k JOIN transfers t ON t.id = k.transfer_id JOIN tenants c ON c.id = k.tenant_id
LEFT JOIN dest_admins a ON a.transfer_id = t.id AND a.expires_at > now() AND destination_allowed(k.tenant_id, a.host, a.admin_user)`, handover).Scan(
		&t.ID, &t.TenantID, &t.TransferID, &t.Kind, &t.DestHost, &t.AdminHost, &t.AdminUser, &t.AdminSealed,
		&t.WrappedKey, &t.TenantKey, &t.PublicKey, &t.SecretDays, &t.Created, &t.Blocked)
	if errors.Is(err, pgx.ErrNoRows) {
		return nil, nil
	}
	return t, err
}

// EndTask closes the task. Mailboxes still waiting for their creation get the
// reason too, so that none is left waiting for ever.
func (q *Queue) EndTask(ctx context.Context, t *Task, reason string, forgetAdmin bool) error {
	return pgx.BeginFunc(ctx, q.DB, func(tx pgx.Tx) error {
		if t.Kind == "create" {
			why := reason
			if why == "" {
				why = "internal"
			}
			if _, err := tx.Exec(ctx, `UPDATE mailboxes m SET state = 'failed', reason = $2, updated_at = now() WHERE transfer_id = $1 AND state = 'checking'
AND NOT EXISTS (SELECT 1 FROM runs r WHERE r.mailbox_id = m.id AND r.state <> 'done')`, t.TransferID, why); err != nil {
				return err
			}
		}
		if forgetAdmin {
			if _, err := tx.Exec(ctx, `DELETE FROM dest_admins WHERE transfer_id = $1`, t.TransferID); err != nil {
				return err
			}
		}
		if reason == "admin_refused" {
			if _, err := tx.Exec(ctx, `INSERT INTO auth_failures (account, tenant_id) VALUES (account_key('admin', $1, $2), $3)`, t.AdminHost, t.AdminUser, t.TenantID); err != nil {
				return err
			}
		}
		_, err := tx.Exec(ctx, `UPDATE tasks SET state = 'done', reason = nullif($2, ''), finished_at = now() WHERE id = $1`, t.ID, reason)
		return err
	})
}

// RecoverTasks takes up again what a crash interrupted: comparing and creating
// can both be repeated. Nobody waits any more for a handover.
func (q *Queue) RecoverTasks(ctx context.Context) error {
	_, err := q.DB.Exec(ctx, `UPDATE tasks SET state = CASE WHEN kind = 'handover' THEN 'done' ELSE 'queued' END,
reason = CASE WHEN kind = 'handover' THEN 'interrupted' END, finished_at = CASE WHEN kind = 'handover' THEN now() END WHERE state = 'running'`)
	return err
}

type Box struct {
	ID, User  string
	Sealed    []byte // password given by the customer or chosen earlier, nil if none
	Generated bool
}

const boxes = `SELECT m.id::text, m.dest_user, s.sealed, coalesce(s.generated, false) FROM mailboxes m
LEFT JOIN secrets s ON s.mailbox_id = m.id AND s.side = 'dest' AND s.expires_at > now() WHERE m.transfer_id = $1`

func (q *Queue) boxes(ctx context.Context, sql, transfer string) ([]Box, error) {
	rows, err := q.DB.Query(ctx, sql, transfer)
	if err != nil {
		return nil, err
	}
	return pgx.CollectRows(rows, func(r pgx.CollectableRow) (b Box, err error) {
		err = r.Scan(&b.ID, &b.User, &b.Sealed, &b.Generated)
		return
	})
}

func (q *Queue) Boxes(ctx context.Context, transfer string) ([]Box, error) {
	return q.boxes(ctx, boxes, transfer)
}

// ToCreate lists what the customer confirmed: absent, and waiting since then.
func (q *Queue) ToCreate(ctx context.Context, transfer string) ([]Box, error) {
	return q.boxes(ctx, boxes+` AND m.presence = 'absent' AND m.state = 'checking'
AND NOT EXISTS (SELECT 1 FROM runs r WHERE r.mailbox_id = m.id AND r.state <> 'done') ORDER BY m.priority, m.dest_user`, transfer)
}

// SetPresence keeps "created": it tells whose password was chosen here. Only the
// destination server itself can say that such a mailbox is gone.
func (q *Queue) SetPresence(ctx context.Context, id, user string, there, sameHost bool) error {
	_, err := q.DB.Exec(ctx, `UPDATE mailboxes SET presence = CASE WHEN presence = 'created' AND ($3 OR NOT $4) THEN 'created' WHEN $3 THEN 'present' ELSE 'absent' END
WHERE id = $1 AND dest_user = $2`, id, user, there, sameHost)
	return err
}

// KeepGenerated stores the password before the mailbox exists: whatever happens
// next, a mailbox is never created with a password that nobody knows.
func (q *Queue) KeepGenerated(ctx context.Context, t *Task, b Box, sealed []byte) error {
	_, err := q.DB.Exec(ctx, `INSERT INTO secrets (mailbox_id, tenant_id, side, sealed, generated, expires_at)
VALUES ($1, $2, 'dest', $3, true, now() + make_interval(days => $4))`, b.ID, t.TenantID, sealed, t.SecretDays)
	return err
}

func (q *Queue) DropGenerated(ctx context.Context, id string) error {
	_, err := q.DB.Exec(ctx, `DELETE FROM secrets WHERE mailbox_id = $1 AND side = 'dest' AND generated`, id)
	return err
}

// Created records the new mailbox and tests it at once. A rule that refuses the
// test, a missing source password for instance, does not undo the creation.
func (q *Queue) Created(ctx context.Context, t *Task, b Box) error {
	return pgx.BeginFunc(ctx, q.DB, func(tx pgx.Tx) error {
		if _, err := tx.Exec(ctx, `UPDATE mailboxes SET presence = 'created', state = 'draft', reason = NULL, updated_at = now() WHERE id = $1`, b.ID); err != nil {
			return err
		}
		if _, err := tx.Exec(ctx, `INSERT INTO audit_log (tenant_id, actor, action, target) VALUES ($1, 'service', 'mailbox.created', $2)`, t.TenantID, b.ID); err != nil {
			return err
		}
		return test(ctx, tx, t, b)
	})
}

func test(ctx context.Context, tx pgx.Tx, t *Task, b Box) error {
	err := pgx.BeginFunc(ctx, tx, func(tx pgx.Tx) error {
		_, err := tx.Exec(ctx, `INSERT INTO runs (tenant_id, mailbox_id, kind) VALUES ($1, $2, 'check')`, t.TenantID, b.ID)
		return err
	})
	var e interface{ SQLState() string }
	if errors.As(err, &e) && len(e.SQLState()) == 5 && e.SQLState()[:2] == "MP" {
		return nil
	}
	return err
}

// NotCreated gives the reason; an empty one means that the mailbox was there
// after all and only needs its password.
func (q *Queue) NotCreated(ctx context.Context, t *Task, b Box, reason string) error {
	if reason != "" {
		_, err := q.DB.Exec(ctx, `UPDATE mailboxes SET state = 'failed', reason = $2, updated_at = now() WHERE id = $1`, b.ID, reason)
		return err
	}
	return pgx.BeginFunc(ctx, q.DB, func(tx pgx.Tx) error {
		if _, err := tx.Exec(ctx, `UPDATE mailboxes SET presence = 'present', state = 'draft', reason = NULL, updated_at = now() WHERE id = $1`, b.ID); err != nil {
			return err
		}
		return test(ctx, tx, t, b)
	})
}

// Handover passes the generated passwords through seal, once.
func (q *Queue) Handover(ctx context.Context, t *Task, seal func([]Box) ([]byte, error)) error {
	return pgx.BeginFunc(ctx, q.DB, func(tx pgx.Tx) error {
		rows, err := tx.Query(ctx, `UPDATE secrets s SET handed_at = now() FROM mailboxes m WHERE m.id = s.mailbox_id AND m.transfer_id = $1 AND m.presence = 'created'
AND s.side = 'dest' AND s.generated AND s.handed_at IS NULL AND s.expires_at > now() RETURNING m.id::text, m.dest_user, s.sealed, true`, t.TransferID)
		if err != nil {
			return err
		}
		all, err := pgx.CollectRows(rows, func(r pgx.CollectableRow) (b Box, err error) {
			err = r.Scan(&b.ID, &b.User, &b.Sealed, &b.Generated)
			return
		})
		if err != nil {
			return err
		}
		out, err := seal(all)
		if err != nil {
			return err
		}
		_, err = tx.Exec(ctx, `UPDATE tasks SET state = 'done', result = $2, finished_at = now() WHERE id = $1`, t.ID, out)
		return err
	})
}
