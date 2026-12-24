package service

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"sync"
	"time"

	"mailportage/internal/queue"
	"mailportage/internal/smartermail"
	"mailportage/internal/vault"
)

// A web request waits this long for the passwords. Later, giving them would
// only lose them.
const handoverWait = 20 * time.Second

func (s *Service) tasks(ctx context.Context, wg *sync.WaitGroup, slots chan struct{}, handover bool) {
	for ctx.Err() == nil {
		select {
		case slots <- struct{}{}:
		default:
			return
		}
		t, err := s.Queue.ClaimTask(ctx, handover)
		if err != nil || t == nil {
			<-slots
			if err != nil && ctx.Err() == nil {
				s.Log.Error("claim task", "error", err)
			}
			return
		}
		wg.Go(func() { defer func() { <-slots }(); s.task(ctx, t) })
	}
}

func (s *Service) task(ctx context.Context, t *queue.Task) {
	log := s.Log.With("task", t.ID, "tenant", t.TenantID, "kind", t.Kind)
	bg := context.WithoutCancel(ctx)
	limit := time.Hour
	if t.Kind == "compare" {
		limit = 3 * time.Minute // three requests
	}
	ctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	var err error
	switch t.Kind {
	case "handover":
		if err = s.handover(bg, t); err == nil {
			log.Info("passwords handed over")
			return
		}
	default:
		err = s.mailboxes(ctx, t)
	}
	if ctx.Err() == context.Canceled {
		return // the service stops: RecoverTasks takes the task up again
	}
	reason := ""
	var e *smartermail.Error
	if errors.As(err, &e) {
		reason = e.Reason
	} else if err != nil {
		log.Error("task", "error", err)
		reason = "internal"
	}
	// The access is only kept for the next step, or for a server that did not answer.
	forget := t.Kind != "handover" && reason != "admin_unreachable" && (t.Kind == "create" || reason != "")
	if err := s.Queue.EndTask(bg, t, reason, forget); err != nil {
		log.Error("cannot save the end of the task", "error", err)
	}
	log.Info("task finished", "reason", reason)
}

func failure(reason string) error { return &smartermail.Error{Reason: reason} }

func split(address string) (name, domain string) {
	i := strings.LastIndexByte(address, '@')
	if i < 0 {
		return address, ""
	}
	return address[:i], strings.ToLower(address[i+1:])
}

func (s *Service) mailboxes(ctx context.Context, t *queue.Task) error {
	if t.Blocked {
		return failure("too_many_attempts")
	}
	if t.AdminSealed == nil {
		return failure("admin_access_missing")
	}
	pw, err := s.Master.Open(t.WrappedKey, t.AdminSealed, vault.Bound{Mailbox: t.TransferID, Side: "admin", Host: t.AdminHost, User: t.AdminUser})
	if err != nil {
		return failure("admin_access_missing")
	}
	c, err := smartermail.Open(ctx, s.Web, t.AdminHost, t.AdminUser, pw)
	if err != nil {
		return err
	}
	there, err := c.Users(ctx)
	if err != nil {
		return err
	}
	_, domain := split(t.AdminUser)
	if t.Kind == "create" {
		return s.create(ctx, t, c, there, domain)
	}
	all, err := s.Queue.Boxes(ctx, t.TransferID)
	if err != nil {
		return err
	}
	for _, b := range all {
		// The administrator only sees, and only creates, in their own domain.
		if name, d := split(b.User); d == domain {
			if err := s.Queue.SetPresence(ctx, b.ID, b.User, there[strings.ToLower(name)], t.AdminHost == t.DestHost); err != nil {
				return err
			}
		}
	}
	return nil
}

func (s *Service) create(ctx context.Context, t *queue.Task, c *smartermail.Client, there map[string]bool, domain string) error {
	todo, err := s.Queue.ToCreate(ctx, t.TransferID)
	if err != nil {
		return err
	}
	for _, b := range todo {
		name, d := split(b.User)
		if d != domain {
			return failure("admin_not_domain_admin")
		}
		bound := vault.Bound{Mailbox: b.ID, Side: "dest", Host: t.DestHost, User: b.User}
		var pw string
		// A stored password was given for the destination server. It is never sent
		// to an administration address that is not that same server.
		if b.Sealed != nil && t.AdminHost != t.DestHost {
			if !b.Generated {
				if err := s.Queue.NotCreated(ctx, t, b, "dest_box_password_elsewhere"); err != nil {
					return err
				}
				continue
			}
			if err := s.Queue.DropGenerated(ctx, b.ID); err != nil {
				return err
			}
			b.Sealed = nil
		}
		if b.Sealed != nil {
			if pw, err = s.Master.Open(t.WrappedKey, b.Sealed, bound); err != nil {
				if err := s.Queue.NotCreated(ctx, t, b, "passwords_outdated"); err != nil {
					return err
				}
				continue
			}
		} else {
			pw, b.Generated = vault.NewPassword(), true
			sealed, err := vault.Seal(t.TenantKey, bound, pw)
			if err != nil {
				return err
			}
			if err := s.Queue.KeepGenerated(ctx, t, b, sealed); err != nil {
				return err
			}
		}
		var made error = smartermail.ErrExists
		if !there[strings.ToLower(name)] {
			made = c.Create(ctx, name, pw)
		}
		if errors.Is(made, smartermail.ErrExists) && b.Sealed != nil && b.Generated {
			// Created just before an interruption: the password chosen then opens it.
			ok, err := c.Accepts(ctx, b.User, pw)
			if err != nil {
				return err
			}
			if ok {
				made = nil
			}
		}
		if made == nil {
			if err := s.Queue.Created(ctx, t, b); err != nil {
				return err
			}
			continue
		}
		var e *smartermail.Error
		if !errors.As(made, &e) || !strings.HasPrefix(e.Reason, "dest_box_") {
			// No clear answer: the mailbox may exist, its password is kept.
			return made
		}
		if err := s.Queue.DropGenerated(ctx, b.ID); err != nil {
			return err
		}
		reason := e.Reason
		if there[strings.ToLower(name)] {
			reason = "" // someone else created it since the comparison
		}
		if err := s.Queue.NotCreated(ctx, t, b, reason); err != nil {
			return err
		}
		if errors.Is(made, smartermail.ErrLimit) {
			return made // the next ones would be refused as well
		}
	}
	return nil
}

func (s *Service) handover(ctx context.Context, t *queue.Task) error {
	if time.Since(t.Created) > handoverWait {
		return failure("interrupted")
	}
	return s.Queue.Handover(ctx, t, func(all []queue.Box) ([]byte, error) {
		list := make([][2]string, 0, len(all))
		for _, b := range all {
			pw, err := s.Master.Open(t.WrappedKey, b.Sealed, vault.Bound{Mailbox: b.ID, Side: "dest", Host: t.DestHost, User: b.User})
			if err != nil {
				return nil, err
			}
			list = append(list, [2]string{b.User, pw})
		}
		raw, err := json.Marshal(list)
		if err != nil {
			return nil, err
		}
		return vault.SealFor(t.PublicKey, raw)
	})
}
