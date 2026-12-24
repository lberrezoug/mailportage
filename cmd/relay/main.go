// Command relay is the network gateway of one job.
package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"net"
	"net/netip"
	"os"
	"os/signal"
	"syscall"
	"time"

	"mailportage/internal/relay"
)

type list []string

func (l *list) String() string     { return fmt.Sprint(*l) }
func (l *list) Set(s string) error { *l = append(*l, s); return nil }

func main() {
	var routes, allow list
	flag.Var(&routes, "route", "listenPort=host:port (repeatable)")
	flag.Var(&allow, "allow-cidr", "extra allowed network, operator use only (repeatable)")
	rate := flag.Int("rate", 0, "bytes per second for the whole job, 0 = unlimited")
	flag.Parse()

	enc := json.NewEncoder(os.Stdout)
	log := func(event, detail string) { enc.Encode(map[string]string{"event": event, "detail": detail}) }
	fatal := func(err error) { log("fatal", err.Error()); os.Exit(1) }

	r := &relay.Relay{MaxConns: 8, Idle: 15 * time.Minute, Limiter: relay.NewLimiter(*rate), Log: log,
		Resolve: func(ctx context.Context, h string) ([]netip.Addr, error) {
			ctx, cancel := context.WithTimeout(ctx, 15*time.Second)
			defer cancel()
			return net.DefaultResolver.LookupNetIP(ctx, "ip", h)
		}}
	for _, a := range allow {
		p, err := netip.ParsePrefix(a)
		if err != nil {
			fatal(err)
		}
		r.Allow = append(r.Allow, p)
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	for _, s := range routes {
		rt, err := relay.ParseRoute(s)
		if err != nil {
			fatal(err)
		}
		ln, err := net.Listen("tcp", fmt.Sprintf(":%d", rt.Listen))
		if err != nil {
			fatal(err)
		}
		go r.Serve(ctx, ln, rt)
	}
	log("ready", "")
	<-ctx.Done()
}
