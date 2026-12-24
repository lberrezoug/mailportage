// Package service is the permanent copy service: it takes runs from the queue
// and executes them with the engine.
package service

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"log/slog"
	"net/http"
	"strings"
	"sync"
	"time"

	"mailportage/internal/engine"
	"mailportage/internal/folders"
	"mailportage/internal/msoauth"
	"mailportage/internal/outcome"
	"mailportage/internal/progress"
	"mailportage/internal/queue"
	"mailportage/internal/vault"
)

type Service struct {
	Queue  *queue.Queue
	Engine *engine.Engine
	Master *vault.Master
	Log    *slog.Logger
	Poll   time.Duration
	// Backoff gives the wait before each new attempt; its length is the limit.
	Backoff []time.Duration
	// Web reaches the administration pages of the destinations.
	Web http.RoundTripper

	active sync.Map // runs being executed
}

var DefaultBackoff = []time.Duration{time.Minute, 5 * time.Minute, 15 * time.Minute, time.Hour, 3 * time.Hour}

// Daily limits of the providers, with a margin below the published figures.
var readLimit = map[string]int64{"google": 2_000_000_000}
var writeLimit = map[string]int64{"google": 450_000_000}

const maxLog = 512 << 10

// Serve runs until ctx is cancelled, then stops the copies cleanly.
func (s *Service) Serve(ctx context.Context) error {
	// Two services on one database would clean up each other's containers.
	conn, err := s.Queue.DB.Acquire(ctx)
	if err != nil {
		return err
	}
	defer conn.Release()
	var alone bool
	if err := conn.QueryRow(ctx, `SELECT pg_try_advisory_lock(7203846)`).Scan(&alone); err != nil {
		return err
	}
	if !alone {
		return errors.New("another copy service is already running")
	}
	defer conn.Exec(context.WithoutCancel(ctx), `SELECT pg_advisory_unlock(7203846)`)

	if err := s.Engine.Cleanup(ctx); err != nil {
		return err
	}
	n, err := s.Queue.Recover(ctx, nil, 0)
	if err != nil {
		return err
	}
	if err := s.Queue.RecoverTasks(ctx); err != nil {
		return err
	}
	s.Log.Info("copy service started", "interrupted_runs", n)

	var wg sync.WaitGroup
	defer wg.Wait()
	slots, handovers := make(chan struct{}, 8), make(chan struct{}, 8) // short and light
	tick := time.NewTicker(s.Poll)
	defer tick.Stop()
	for {
		if err := s.Queue.Housekeeping(ctx); err != nil && ctx.Err() == nil {
			s.Log.Error("housekeeping", "error", err)
		}
		ids := []string{}
		s.active.Range(func(id, _ any) bool { ids = append(ids, id.(string)); return true })
		if n, err := s.Queue.Recover(ctx, ids, 5*time.Minute); err != nil && ctx.Err() == nil {
			s.Log.Error("lost runs", "error", err)
		} else if n > 0 {
			s.Log.Error("runs without a result were closed", "count", n)
		}
		for ctx.Err() == nil {
			j, err := s.Queue.Claim(ctx)
			if err != nil {
				if ctx.Err() == nil {
					s.Log.Error("claim", "error", err)
				}
				break
			}
			if j == nil {
				break
			}
			s.active.Store(j.ID, true)
			wg.Go(func() { defer s.active.Delete(j.ID); s.execute(ctx, j) })
		}
		s.tasks(ctx, &wg, handovers, true)
		s.tasks(ctx, &wg, slots, false)
		select {
		case <-ctx.Done():
			return nil
		case <-tick.C:
		}
	}
}

func account(side, host, user string) string {
	h := sha256.Sum256([]byte(side + "\n" + host + "\n" + strings.ToLower(user)))
	return hex.EncodeToString(h[:16])
}

func (s *Service) execute(ctx context.Context, j *queue.Job) {
	log := s.Log.With("run", j.ID, "tenant", j.TenantID)
	bg := context.WithoutCancel(ctx)
	end := s.copy(ctx, j)
	end.SecretDays = j.SecretDays
	log.Info("run finished", "kind", j.Kind, "status", end.Status, "reason", end.Reason, "retry", end.RetryAt != nil)
	for i := range 5 {
		if err := s.Queue.Finish(bg, j, end); err == nil {
			return
		} else {
			log.Error("cannot save the result", "error", err)
		}
		if i == 1 {
			// Whatever cannot be stored must not keep the run open.
			end = queue.End{Status: "failed", Reason: "internal", Refused: end.Refused, SecretDays: end.SecretDays}
		}
		time.Sleep(time.Duration(i+1) * time.Second)
	}
}

func failed(reason string) queue.End { return queue.End{Status: "failed", Reason: reason} }

func (s *Service) copy(ctx context.Context, j *queue.Job) queue.End {
	if !j.Allowed {
		return failed("destination_forbidden")
	}
	if j.Moved {
		return failed("passwords_outdated")
	}
	if j.Blocked {
		return failed("too_many_attempts")
	}
	if (j.SourceProfile == "microsoft") != (j.SourceApp != nil) || (j.DestProfile == "microsoft") != (j.DestApp != nil) {
		return failed("microsoft_access_missing")
	}
	if j.SourceSealed == nil && j.SourceApp == nil || j.DestSealed == nil && j.DestApp == nil {
		return failed("passwords_missing")
	}
	var apps [2]*msoauth.App
	for i, a := range []*queue.App{j.SourceApp, j.DestApp} {
		if a == nil {
			continue
		}
		secret, err := s.Master.Open(j.WrappedKey, a.Sealed, vault.Bound{Mailbox: j.TransferID, Side: []string{"source", "dest"}[i], Host: a.DirectoryID, User: a.ClientID})
		if err != nil {
			return failed("microsoft_access_missing")
		}
		apps[i] = &msoauth.App{Directory: a.DirectoryID, ClientID: a.ClientID, Secret: secret}
	}
	open := func(sealed []byte, side, host, user string) (string, error) {
		if sealed == nil || (side == "source" && apps[0] != nil) || (side == "dest" && apps[1] != nil) {
			return "", nil
		}
		return s.Master.Open(j.WrappedKey, sealed, vault.Bound{Mailbox: j.MailboxID, Side: side, Host: host, User: user})
	}
	src, err1 := open(j.SourceSealed, "source", j.SourceHost, j.SourceUser)
	dst, err2 := open(j.DestSealed, "dest", j.DestHost, j.DestUser)
	if err := errors.Join(err1, err2); errors.Is(err, vault.ErrMoved) {
		return failed("passwords_outdated")
	} else if err != nil {
		return failed("passwords_unreadable")
	}
	rq := engine.Request{
		Source:       engine.Endpoint{Host: j.SourceHost, Port: j.SourcePort, User: j.SourceUser, Password: src, Microsoft: apps[0], Insecure: j.SourceInsecure},
		Dest:         engine.Endpoint{Host: j.DestHost, Port: j.DestPort, User: j.DestUser, Password: dst, Microsoft: apps[1], Insecure: j.DestInsecure},
		Folders:      folders.Options{Google: j.SourceProfile == "google", IncludeJunk: j.IncludeJunk, IncludeBin: j.IncludeBin},
		AfterCutover: j.After, CheckOnly: j.Kind == "check", Scope: j.MailboxID,
		MinMemoryMB: map[bool]int{true: j.MemoryMB}[j.Kind == "sync"],
	}
	bg := context.WithoutCancel(ctx)
	accounts := []struct {
		key   string
		limit int64
	}{{account("source", j.SourceHost, j.SourceUser), readLimit[j.SourceProfile]}, {account("dest", j.DestHost, j.DestUser), writeLimit[j.DestProfile]}}
	if j.Kind == "sync" {
		for _, a := range accounts {
			if a.limit == 0 {
				continue
			}
			used, frees, err := s.Queue.Used(ctx, a.key)
			if err != nil {
				return failed("internal")
			}
			left := a.limit - used
			if left <= 0 {
				return queue.End{Status: "paused_quota", Reason: "transfer_limit", RetryAt: &frees}
			}
			if rq.MaxBytes == 0 || left < rq.MaxBytes {
				rq.MaxBytes = left
			}
		}
	}

	runCtx, cancel := context.WithCancel(ctx)
	defer cancel()
	var mu sync.Mutex
	var last *progress.State
	var lines []string
	size, dropped := 0, false
	done := make(chan struct{})
	var asked bool
	var wg sync.WaitGroup
	wg.Go(func() {
		t := time.NewTicker(2 * time.Second)
		defer t.Stop()
		for {
			select {
			case <-done:
				return
			case <-t.C:
			}
			mu.Lock()
			var p any
			if last != nil {
				p = summary(*last)
			}
			mu.Unlock()
			if stop, err := s.Queue.Beat(bg, j.ID, p); err == nil && stop {
				asked = true
				cancel()
			}
		}
	})
	res, err := s.Engine.Run(runCtx, rq, engine.Events{
		Log: func(l string) {
			mu.Lock()
			defer mu.Unlock()
			lines, size = append(lines, l), size+len(l)+1
			for size > maxLog {
				size -= len(lines[0]) + 1
				lines, dropped = lines[1:], true
			}
		},
		Progress: func(p progress.State) { mu.Lock(); last = &p; mu.Unlock() },
		Memory: func(mb int) bool {
			ok, err := s.Queue.Reserve(bg, j.ID, mb)
			if err != nil {
				s.Log.Error("memory", "error", err)
			}
			return ok
		},
	})
	close(done)
	wg.Wait()

	if res.State.CopiedBytes > 0 {
		for _, a := range accounts {
			if a.limit > 0 {
				if err := s.Queue.AddUse(bg, a.key, res.State.CopiedBytes); err != nil {
					s.Log.Error("usage", "error", err)
				}
			}
		}
	}
	text := strings.Join(lines, "\n")
	if dropped {
		text = "[...]\n" + text
	}
	e := queue.End{Status: string(res.Status), Reason: res.Reason, Code: res.Code, Log: text, Progress: summary(res.State),
		Report: bounded(map[string]any{"plan": res.Plan, "source_folders": res.State.Source, "dest_folders": res.State.Dest, "copied_in": res.State.CopiedIn, "to": res.State.To,
			"source_user": j.SourceUser, "errors": res.State.ErrorLines, "quota_used_kb": res.Dest.QuotaUsed, "quota_max_kb": res.Dest.QuotaMax, "seconds": int(res.Took.Seconds())})}
	e.Messages, e.Bytes, e.MemoryMB = res.State.SourceMessages, res.State.SourceBytes, res.MemoryMB
	e.Progressed = res.State.Copied > 0
	e.Refused = res.Refused
	if res.Untold && (asked || err != nil) {
		// Nobody knows what the servers answered: a stop must not hide a refusal.
		e.Refused = []string{"source", "dest"}
	}
	if res.Source.OK && res.Dest.OK {
		e.Warnings = append([]string{}, res.Plan.Warnings...)
	}
	if j.Kind == "check" && res.Status == outcome.Success && missingSpace(res) {
		e.Status, e.Reason = "failed", "dest_quota_low"
	}
	if res.Reason == "out_of_memory" {
		e.MemoryMB = min(2*e.MemoryMB, s.Engine.Ceiling())
	}
	if err != nil {
		s.Log.Error("engine", "run", j.ID, "error", err)
		e.Status, e.Reason, res.Retry = "failed", "internal", true
		if errors.Is(err, engine.ErrBusy) {
			e.Reason = "destination_busy"
		}
	}
	if ctx.Err() != nil && !asked && res.Status == outcome.Stopped {
		// The service itself is stopping: take the run up again next time.
		now := time.Now()
		e.Status, e.Reason, e.RetryAt = "failed", "interrupted", &now
		j.Attempt--
		return e
	}
	if e.Reason == "transfer_limit" {
		at := time.Now().Add(24 * time.Hour)
		for _, a := range accounts {
			if a.limit > 0 {
				if used, frees, err := s.Queue.Used(bg, a.key); err == nil && used >= a.limit {
					at = frees
				}
			}
		}
		e.RetryAt = &at
	}
	if e.Reason == "waiting_memory" {
		at := time.Now().Add(time.Minute)
		e.RetryAt = &at
		j.Attempt-- // not a failure
		return e
	}
	if res.Retry && (e.Progressed || j.Attempt <= len(s.Backoff)) {
		// A copy that moved forward is resumed quickly, however many times it takes:
		// a very large mailbox needs several days.
		wait := s.Backoff[0]
		if !e.Progressed {
			wait = s.Backoff[max(j.Attempt, 1)-1]
		}
		at := time.Now().Add(wait)
		e.RetryAt = &at
	}
	switch {
	case e.Reason == "dest_unreachable": // a lost connection may be the fault of the source
		s.Queue.Health(bg, j.TenantID, j.DestHost, false)
	case e.Status == "success" || e.Status == "warnings":
		s.Queue.Health(bg, j.TenantID, j.DestHost, true)
	}
	return e
}

const maxReport = 1 << 20

// bounded keeps the report small: the servers choose how many folders it lists.
func bounded(r map[string]any) map[string]any {
	// The folders go first: what was left out on purpose is worth more.
	for _, keys := range [][]string{nil, {"source_folders", "dest_folders", "copied_in", "to"}, {"plan"}} {
		for _, k := range keys {
			delete(r, k)
			r["truncated"] = true
		}
		if b, err := json.Marshal(r); err == nil && len(b) <= maxReport {
			break
		}
	}
	return r
}

// missingSpace compares what is still to copy with the room left. Servers that
// give no quota are not judged.
func missingSpace(res engine.Result) bool {
	if res.Dest.QuotaMax <= 0 {
		return false
	}
	var there int64
	for _, f := range res.State.Dest {
		there += f.Bytes
	}
	return res.State.SourceBytes-there > (res.Dest.QuotaMax-res.Dest.QuotaUsed)*1024
}

// summary keeps the live record small: folders and errors go to the report.
func summary(p progress.State) progress.State {
	p.Source, p.Dest, p.CopiedIn, p.To, p.ErrorLines = nil, nil, nil, nil, nil
	return p
}
