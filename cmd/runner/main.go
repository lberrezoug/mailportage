// Command runner is the copy service.
//
//	runner serve     takes runs from the queue until it is stopped
//	runner keygen    creates the master key
//	runner cleanup   removes containers left by a crash
//	runner once      executes one copy described on standard input
package main

import (
	"context"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"net/netip"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"mailportage/internal/engine"
	"mailportage/internal/msoauth"
	"mailportage/internal/progress"
	"mailportage/internal/queue"
	"mailportage/internal/service"
	"mailportage/internal/smartermail"
	"mailportage/internal/vault"

	"github.com/jackc/pgx/v5/pgxpool"
)

func env(k, def string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return def
}

func serve(ctx context.Context, e *engine.Engine) error {
	key, err := os.ReadFile(env("MP_MASTER_KEY_FILE", "/run/secrets/master_key"))
	if err != nil {
		return err
	}
	master, err := vault.ParseMaster(key)
	if err != nil {
		return err
	}
	db, err := pgxpool.New(ctx, os.Getenv("MP_DATABASE_URL"))
	if err != nil {
		return errors.New("invalid MP_DATABASE_URL")
	}
	defer db.Close()
	roots, err := x509.SystemCertPool()
	if err != nil {
		return err
	}
	roots.AppendCertsFromPEM(e.ExtraCA)
	var allow []netip.Prefix
	for _, c := range e.AllowCIDR {
		p, err := netip.ParsePrefix(c)
		if err != nil {
			return errors.New("invalid MP_ALLOW_CIDR")
		}
		allow = append(allow, p)
	}
	s := &service.Service{Web: smartermail.Transport(allow, roots),
		Queue: &queue.Queue{DB: db}, Engine: e, Master: master, Log: slog.New(slog.NewJSONHandler(os.Stdout, nil)),
		Poll: 2 * time.Second, Backoff: service.DefaultBackoff}
	return s.Serve(ctx)
}

func main() {
	e := &engine.Engine{Config: engine.Config{
		JobImage: env("MP_JOB_IMAGE", "mp-job:dev"), RelayImage: env("MP_RELAY_IMAGE", "mp-relay:dev"),
		EgressNetwork: env("MP_EGRESS_NETWORK", "mp-egress"), MaxDuration: 24 * time.Hour,
		// Only for an operator whose own mail servers have private addresses.
		Microsoft: msoauth.Client{Authority: os.Getenv("MP_MICROSOFT_AUTHORITY")}, // empty: the public service
		AllowCIDR: strings.Fields(os.Getenv("MP_ALLOW_CIDR")),
	}}
	if f := os.Getenv("MP_EXTRA_CA_FILE"); f != "" {
		ca, err := os.ReadFile(f)
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		e.ExtraCA = ca
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	fatal := func(err error) {
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
	}
	command := ""
	if len(os.Args) == 2 {
		command = os.Args[1]
	}
	switch command {
	case "cleanup":
		fatal(e.Cleanup(ctx))
		return
	case "keygen":
		pub, priv, err := vault.Generate()
		fatal(err)
		fmt.Printf("public (web application)  %s\nprivate (copy service)    %s\n", pub, priv)
		return
	case "serve":
		fatal(serve(ctx, e))
		return
	case "once":
	default:
		fatal(errors.New("usage: runner serve|keygen|cleanup|once"))
	}
	var rq engine.Request
	if json.NewDecoder(os.Stdin).Decode(&rq) != nil {
		fmt.Fprintln(os.Stderr, "unreadable request")
		os.Exit(2)
	}
	enc := json.NewEncoder(os.Stdout)
	res, err := e.Run(ctx, rq, engine.Events{
		Log:      func(l string) { enc.Encode(map[string]string{"log": l}) },
		Progress: func(s progress.State) { enc.Encode(map[string]any{"progress": s}) },
	})
	if errors.Is(err, engine.ErrBusy) {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(3)
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	enc.Encode(map[string]any{"result": res})
}
