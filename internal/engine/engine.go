// Package engine runs one mailbox synchronisation in throwaway containers.
package engine

import (
	"bufio"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/netip"
	"os/exec"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"mailportage/internal/folders"
	"mailportage/internal/job"
	"mailportage/internal/msoauth"
	"mailportage/internal/netguard"
	"mailportage/internal/outcome"
	"mailportage/internal/progress"
	"mailportage/internal/redact"
	"mailportage/internal/syncargs"
)

// ErrBusy means that a run is already active on the same destination mailbox.
var ErrBusy = errors.New("destination mailbox is already being synchronised")

const label = "mp.role"

type Config struct {
	JobImage, RelayImage string
	EgressNetwork        string        // network of the gateway, the job never joins it
	AllowCIDR            []string      // operator exception, empty in production
	ExtraCA              []byte        // private authority, tests only
	Rate                 int           // bytes per second per job, 0 = unlimited
	MaxDuration          time.Duration // per run
	MaxMemoryMB          int           // ceiling for one copy, 0 = 4096
	Subnets              netip.Prefix  // private range for the job networks, one /29 each
	CPUs                 string
	Microsoft            msoauth.Client
}

type Endpoint struct {
	Host     string `json:"host"`
	Port     int    `json:"port"`
	User     string `json:"user"`
	Password string `json:"password"`
	// Microsoft replaces the password: tokens are requested and renewed.
	Microsoft *msoauth.App `json:"microsoft,omitempty"`
	Insecure  bool         `json:"insecure,omitempty"` // exception granted by the service administrator
}

type Request struct {
	Source       Endpoint        `json:"source"`
	Dest         Endpoint        `json:"dest"`
	Folders      folders.Options `json:"folders"`
	AfterCutover bool            `json:"after_cutover"`
	MaxBytes     int64           `json:"max_bytes"`
	CheckOnly    bool            `json:"check_only"`
	MinMemoryMB  int             `json:"min_memory_mb,omitempty"` // raised after a copy ran out of memory
	Scope        string          `json:"scope,omitempty"`         // who checks: checks of others go on meanwhile
}

type Result struct {
	outcome.Outcome
	Code   int            `json:"code"`
	Source job.SideReport `json:"source"`
	Dest   job.SideReport `json:"dest"`
	Plan   folders.Plan   `json:"plan"`
	State  progress.State `json:"state"`
	Took   time.Duration  `json:"took_ns"`
	// MemoryMB is what the copy was given, computed from its largest folder.
	MemoryMB int `json:"memory_mb"`
	// Refused lists the sides that refused the password, even when another
	// problem is shown. Untold: the job ended before it could say.
	Refused []string `json:"refused,omitempty"`
	Untold  bool     `json:"untold,omitempty"`
}

// Events receives live data. Both functions may be nil.
type Events struct {
	Log      func(line string) // already cleaned
	Progress func(progress.State)
	Memory   func(mb int) bool // called once, before the copy starts; false = no room now
}

type Engine struct{ Config }

// LockName identifies a destination mailbox: one synchronisation at a time.
func LockName(host, user string) string {
	h := sha256.Sum256([]byte(strings.ToLower(strings.TrimSpace(host) + "\n" + strings.TrimSpace(user))))
	return "mp-" + hex.EncodeToString(h[:10])
}

func (e *Endpoint) check() error {
	h, err := netguard.Hostname(e.Host)
	if err != nil {
		return err
	}
	e.Host = h
	if err := netguard.Port(e.Port); err != nil {
		return err
	}
	if e.User == "" || (e.Password == "" && e.Microsoft == nil) || strings.ContainsAny(e.User+e.Password, "\r\n\x00") {
		return errors.New("invalid credentials")
	}
	return nil
}

// Run checks both accounts, then copies. Cancelling ctx stops the job cleanly.
func (e *Engine) Run(ctx context.Context, rq Request, ev Events) (res Result, err error) {
	start := time.Now()
	defer func() { res.Took = time.Since(start) }()
	if err := errors.Join(rq.Source.check(), rq.Dest.check()); err != nil {
		return res, err
	}
	tokens := map[string]msoauth.Token{}
	for side, ep := range map[string]*Endpoint{"source": &rq.Source, "dest": &rq.Dest} {
		if ep.Microsoft == nil {
			continue
		}
		t, err := e.Microsoft.Token(ctx, *ep.Microsoft)
		var me *msoauth.Error
		if errors.As(err, &me) {
			res.Outcome = outcome.Outcome{Status: outcome.Failed, Reason: side + "_" + me.Reason, Retry: me.Retry}
			return res, nil
		} else if err != nil {
			return res, err
		}
		tokens[side], ep.Password = t, t.Value
	}
	name := LockName(rq.Dest.Host, rq.Dest.User)
	if rq.CheckOnly && rq.Scope != "" {
		// A check writes nothing: it must not hold the mailbox of someone else.
		name = LockName("check", rq.Scope)
	}
	clean := redact.New(rq.Source.Password, rq.Dest.Password)
	bg := context.WithoutCancel(ctx)

	// Container names are unique for Docker, network names are not.
	// The gateway container therefore carries the lock of the mailbox.
	relay := name + "-relay"
	args := []string{"create", "--name", relay, "--label", label + "=relay", "--network", e.EgressNetwork}
	args = append(args, hardening("64m", "0.5")...)
	args = replaceLogDriver(args)
	args = append(args, e.RelayImage, fmt.Sprintf("--rate=%d", e.Rate))
	for _, c := range e.AllowCIDR {
		args = append(args, "--allow-cidr="+c)
	}
	args = append(args,
		fmt.Sprintf("--route=10001=%s:%d", rq.Source.Host, rq.Source.Port),
		fmt.Sprintf("--route=10002=%s:%d", rq.Dest.Host, rq.Dest.Port))
	if _, err := docker(ctx, args...); err != nil {
		if strings.Contains(err.Error(), "already in use") {
			return res, ErrBusy
		}
		return res, err
	}
	// A network can only be removed once the gateway has left it, and the lock
	// (the gateway name) must be released last.
	defer func() {
		docker(bg, "network", "disconnect", "-f", name, relay)
		docker(bg, "network", "rm", name)
		docker(bg, "rm", "-f", relay)
	}()

	docker(bg, "network", "rm", name) // leftover of a crash, we hold the lock
	if err := e.network(ctx, name); err != nil {
		return res, err
	}
	if _, err := docker(ctx, "network", "connect", name, relay); err != nil {
		return res, err
	}
	if _, err := docker(ctx, "start", relay); err != nil {
		return res, err
	}
	ip, err := docker(ctx, "inspect", "-f", fmt.Sprintf(`{{(index .NetworkSettings.Networks "%s").IPAddress}}`, name), relay)
	if err != nil || ip == "" {
		return res, fmt.Errorf("gateway has no address: %v", err)
	}
	if err := e.waitReady(ctx, relay); err != nil {
		return res, err
	}

	side := func(ep Endpoint, port int, file string) job.Side {
		s := job.Side{Host: ep.Host, Port: port, StartTLS: ep.Port == 143, User: ep.User, PassFile: file, Insecure: ep.Insecure, OAuth: ep.Microsoft != nil}
		if len(e.ExtraCA) > 0 {
			s.CAFile = job.CAFile
		}
		return s
	}
	src, dst := side(rq.Source, 10001, job.SourcePassFile), side(rq.Dest, 10002, job.DestPassFile)
	files := map[string][]byte{job.SourcePassFile: []byte(rq.Source.Password), job.DestPassFile: []byte(rq.Dest.Password)}
	if len(e.ExtraCA) > 0 {
		files[job.CAFile] = e.ExtraCA
	}

	var out bytes.Buffer
	res.Untold = true
	code, err := e.container(ctx, name, ip, rq, job.Payload{Files: files, Inspect: []job.Side{src, dst}}, minMemoryMB, 8*time.Minute, nil,
		func(l string) { out.WriteString(l + "\n") })
	if err != nil {
		return res, err
	}
	var reports []job.SideReport
	told := json.Unmarshal(out.Bytes(), &reports) == nil && len(reports) == 2
	if told {
		res.Untold = false
		for i, ep := range []Endpoint{rq.Source, rq.Dest} {
			reports[i].Detail = clean.Line(reports[i].Detail)
			if r, _ := refusal(reports[i].Detail); !reports[i].OK && reports[i].Reason == "auth" && ep.Microsoft == nil && r != "busy" {
				res.Refused = append(res.Refused, []string{"source", "dest"}[i])
			}
		}
	}
	if ctx.Err() != nil {
		res.Outcome = outcome.Outcome{Status: outcome.Stopped}
		return res, nil
	}
	if !told {
		return res, fmt.Errorf("account check failed (code %d)", code)
	}
	res.Source, res.Dest = reports[0], reports[1]
	denied, _ := docker(bg, "logs", relay)
	if o, bad := checkOutcome(res.Source, res.Dest, denied, rq); bad {
		res.Outcome = o
		return res, nil
	}
	res.Plan = folders.Build(res.Source.Folders, res.Dest.Folders, rq.Folders)
	argv, err := syncargs.Build(syncargs.Spec{Source: src, Dest: dst, Plan: res.Plan, AfterCutover: rq.AfterCutover,
		MaxBytes: rq.MaxBytes, SizesOnly: rq.CheckOnly})
	if err != nil {
		return res, err
	}

	res.MemoryMB = e.memory(res.Source.Folders, res.Dest.Folders, rq.MinMemoryMB)
	if ev.Memory != nil && !ev.Memory(res.MemoryMB) {
		res.Outcome = outcome.Outcome{Status: outcome.Failed, Reason: "waiting_memory", Retry: true}
		return res, nil
	}

	p := progress.New()
	limit := e.MaxDuration
	if limit <= 0 {
		limit = 24 * time.Hour
	}
	began := time.Now()
	renewed := make(chan map[string][]byte)
	keepCtx, stopKeeping := context.WithCancel(ctx)
	defer stopKeeping()
	for side, t := range tokens {
		ep, file := rq.Source, job.SourcePassFile
		if side == "dest" {
			ep, file = rq.Dest, job.DestPassFile
		}
		go e.Microsoft.Keep(keepCtx, *ep.Microsoft, t, func(v string) {
			clean.Add(v)
			select {
			case renewed <- map[string][]byte{file: []byte(v)}:
			case <-keepCtx.Done():
			}
		}, func(err error) {
			if ev.Log != nil {
				ev.Log("Access token of the " + side + " not renewed: " + clean.Line(err.Error()))
			}
		})
	}
	copyCtx, giveUp := context.WithCancel(ctx)
	defer giveUp()
	res.Code, err = e.container(copyCtx, name, ip, rq, job.Payload{Files: files, Argv: argv}, res.MemoryMB, limit, renewed, func(l string) {
		l = clean.Line(l) // servers choose folder names and answers: nothing raw goes further
		changed := p.Line(l)
		if p.AuthLost != "" {
			// imapsync would try the refused password dozens of times, and the
			// server would end up blocking the account.
			giveUp()
		}
		if ev.Log != nil {
			ev.Log(l)
		}
		if changed && ev.Progress != nil {
			ev.Progress(p.State)
		}
	})
	res.State = p.State
	if err != nil {
		return res, err
	}
	if rq.CheckOnly && res.Code == 0 && ctx.Err() == nil {
		res.Outcome = outcome.Outcome{Status: outcome.Success}
		return res, nil
	}
	res.Outcome = outcome.Classify(outcome.End{Code: res.Code, Stopped: ctx.Err() != nil,
		TimedOut: time.Since(began) >= limit, State: p.State})
	if side, ok := strings.CutSuffix(res.Reason, "_auth"); ok {
		res.Refused = append(res.Refused, side)
	}
	return res, nil
}

// refusal reads why a server refused to sign in: each cause has its own remedy.
func refusal(detail string) (reason string, retry bool) {
	d := strings.ToLower(detail)
	has := func(words ...string) bool {
		return slices.ContainsFunc(words, func(w string) bool { return strings.Contains(d, w) })
	}
	switch {
	case has("application-specific password"):
		return "app_password_required", false
	case has("not enabled for imap", "imap access is disabled", "imap is disabled", "imap not enabled", "imap access disabled"):
		return "imap_disabled", false
	case has("web browser", "weblogin", "account is blocked", "account locked", "account is locked", "account disabled", "account is disabled"):
		return "account_blocked", false
	case has("basicauth", "basic authentication"):
		return "basic_auth_disabled", false
	case has("authenticated but not connected"):
		return "mailbox_closed", false
	case has("too many simultaneous", "too many connections", "maximum number of connections", "throttled", "try again later", "[unavailable]", "[inuse]", "[limit]"):
		return "busy", true
	case has("password expired", "[expired]", "must change"):
		return "password_expired", false
	}
	return "auth", false
}

const minMemoryMB = 384

// memory follows measurements: about 165 MB at rest, then 8.5 KB per message of
// the largest folder once it exists on both sides, plus a little for the others.
func (e *Engine) memory(src, dst []job.Folder, atLeast int) int {
	var largest, total int64
	for _, side := range [][]job.Folder{src, dst} {
		var sum int64
		for _, f := range side {
			largest = max(largest, f.Messages)
			sum += f.Messages
		}
		total = max(total, sum)
	}
	return min(max(minMemoryMB, atLeast, 256+int((largest*11+total)/1024)), e.Ceiling())
}

// Ceiling is the most memory that one copy may use, in megabytes.
func (e *Engine) Ceiling() int {
	if e.MaxMemoryMB <= 0 {
		return 4096
	}
	return e.MaxMemoryMB
}

var nextSubnet atomic.Uint32

// network creates the private network of a job. Docker only has about thirty
// ranges of its own, so each network gets an explicit small one.
func (e *Engine) network(ctx context.Context, name string) error {
	pool := e.Subnets
	if !pool.IsValid() {
		pool = netip.MustParsePrefix("10.213.0.0/16")
	}
	base := binary.BigEndian.Uint32(pool.Masked().Addr().AsSlice())
	count := uint32(1) << (29 - pool.Bits())
	var err error
	for range 50 {
		var a [4]byte
		binary.BigEndian.PutUint32(a[:], base+(nextSubnet.Add(1)%count)*8)
		_, err = docker(ctx, "network", "create", "--internal", "--label", label+"=job", "--subnet", netip.PrefixFrom(netip.AddrFrom4(a), 29).String(),
			"-o", "com.docker.network.bridge.gateway_mode_ipv4=isolated", name)
		if err == nil || !strings.Contains(strings.ToLower(err.Error()), "overlap") {
			return err
		}
	}
	return err
}

func checkOutcome(src, dst job.SideReport, relayLog string, rq Request) (outcome.Outcome, bool) {
	fail := func(r string, retry bool) (outcome.Outcome, bool) {
		return outcome.Outcome{Status: outcome.Failed, Reason: r, Retry: retry}, true
	}
	refused := func(host string) bool {
		for l := range strings.Lines(relayLog) {
			var x struct{ Event, Detail string }
			if json.Unmarshal([]byte(l), &x) == nil && x.Event == "denied" && x.Detail == host {
				return true
			}
		}
		return false
	}
	for _, s := range []struct {
		r    job.SideReport
		name string
		host string
		app  bool
	}{{src, "source", rq.Source.Host, rq.Source.Microsoft != nil}, {dst, "dest", rq.Dest.Host, rq.Dest.Microsoft != nil}} {
		if s.r.OK {
			continue
		}
		if refused(s.host) {
			return fail(s.name+"_address_forbidden", false)
		}
		switch s.r.Reason {
		case "auth":
			reason, retry := refusal(s.r.Detail)
			if s.app && reason == "auth" {
				// Microsoft has just accepted the application: this mailbox is not in its list.
				reason = "mailbox_not_allowed"
			}
			return fail(s.name+"_"+reason, retry)
		case "tls":
			return fail(s.name+"_tls", false)
		case "connect":
			return fail(s.name+"_unreachable", true)
		}
		return fail(s.name+"_protocol", false)
	}
	return outcome.Outcome{}, false
}

func replaceLogDriver(a []string) []string {
	// The gateway log holds server names only and is read by the runner.
	for i := range a {
		if a[i] == "--log-driver=none" {
			a[i] = "--log-driver=local"
		}
	}
	return a
}

func (e *Engine) waitReady(ctx context.Context, relay string) error {
	for range 100 {
		if l, err := docker(ctx, "logs", relay); err != nil {
			return err
		} else if strings.Contains(l, `"ready"`) {
			return nil
		} else if strings.Contains(l, `"fatal"`) {
			return errors.New("gateway refused its settings")
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(50 * time.Millisecond):
		}
	}
	return errors.New("gateway did not start")
}

// readLine cuts a line that is too long: servers influence what a job prints.
func readLine(r *bufio.Reader, most int) (string, error) {
	var b []byte
	for {
		part, err := r.ReadSlice('\n')
		b = append(b, part[:min(len(part), most-len(b))]...)
		if !errors.Is(err, bufio.ErrBufferFull) {
			return string(b), err
		}
	}
}

// container runs the job image once and returns its exit code.
func (e *Engine) container(ctx context.Context, name, relayIP string, rq Request, p job.Payload, memoryMB int, limit time.Duration, renewed <-chan map[string][]byte, line func(string)) (int, error) {
	mem, cpus := fmt.Sprintf("%dm", memoryMB), e.CPUs
	if cpus == "" {
		cpus = "1"
	}
	args := []string{"run", "--rm", "-i", "--name", name, "--label", label + "=job", "--network", name}
	args = append(args, hardening(mem, cpus)...)
	args = append(args, "--stop-timeout=30", "--ipc=none", "--dns=127.0.0.1",
		"--tmpfs="+job.Dir+":rw,noexec,nosuid,nodev,size=256m,mode=0700,uid=65534,gid=65534",
		// imapsync insists on a writable /var/tmp when it runs in a container.
		"--tmpfs=/var/tmp:rw,noexec,nosuid,nodev,size=16m,mode=1777",
		"--add-host="+rq.Source.Host+":"+relayIP, "--add-host="+rq.Dest.Host+":"+relayIP, e.JobImage)
	in, err := json.Marshal(p)
	if err != nil {
		return 0, err
	}
	cmd := exec.Command("docker", args...)
	stdin, err := cmd.StdinPipe()
	if err != nil {
		return 0, err
	}
	var stderr bytes.Buffer
	cmd.Stderr = &stderr
	pipe, err := cmd.StdoutPipe()
	if err != nil {
		return 0, err
	}
	if err := cmd.Start(); err != nil {
		return 0, err
	}
	done := make(chan struct{})
	var wg sync.WaitGroup
	wg.Go(func() {
		defer stdin.Close()
		if _, err := stdin.Write(in); err != nil {
			return
		}
		for {
			select {
			case <-done:
				return
			case files := <-renewed:
				if b, err := json.Marshal(job.Payload{Files: files}); err != nil {
					return
				} else if _, err := stdin.Write(b); err != nil {
					return
				}
			}
		}
	})
	wg.Go(func() {
		t := time.NewTimer(limit)
		defer t.Stop()
		select {
		case <-done:
			return
		case <-ctx.Done():
		case <-t.C:
		}
		// The container may not exist yet when the stop is asked very early.
		for {
			docker(context.Background(), "stop", "-t", "30", name)
			select {
			case <-done:
				return
			case <-time.After(500 * time.Millisecond):
			}
		}
	})
	r := bufio.NewReaderSize(pipe, 64<<10)
	most := 64 << 10
	if len(p.Inspect) > 0 {
		most = 32 << 20 // one line with all the folders
	}
	for {
		l, err := readLine(r, most)
		if l != "" {
			line(strings.TrimRight(l, "\r\n"))
		}
		if err != nil {
			break
		}
	}
	io.Copy(io.Discard, pipe)
	werr := cmd.Wait()
	close(done)
	wg.Wait()
	var ee *exec.ExitError
	switch {
	case werr == nil:
		return 0, nil
	case errors.As(werr, &ee):
		if c := ee.ExitCode(); c == 125 || c == 70 {
			return c, fmt.Errorf("job container failed: %s", strings.TrimSpace(stderr.String()))
		}
		return ee.ExitCode(), nil
	}
	return 0, werr
}

// Cleanup removes everything a crashed runner left behind. Call it at start-up
// only, before any run: secrets lived in memory and vanish with the containers.
func (e *Engine) Cleanup(ctx context.Context) error {
	ids, err := docker(ctx, "ps", "-aq", "--filter", "label="+label)
	if err != nil {
		return err
	}
	for _, id := range strings.Fields(ids) {
		docker(ctx, "rm", "-f", id)
	}
	nets, err := docker(ctx, "network", "ls", "-q", "--filter", "label="+label)
	if err != nil {
		return err
	}
	for _, id := range strings.Fields(nets) {
		docker(ctx, "network", "rm", id)
	}
	return nil
}
