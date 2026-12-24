// Package relay forwards TCP connections from a job container to one fixed
// server. The address is checked on the very connection that is used, so a DNS
// answer that changes after validation has no effect.
package relay

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/netip"
	"strconv"
	"strings"
	"sync"
	"time"

	"mailportage/internal/netguard"
)

type Route struct {
	Listen int
	Host   string
	Port   int
}

// ParseRoute reads "10001=imap.example.com:993".
func ParseRoute(s string) (Route, error) {
	l, target, ok := strings.Cut(s, "=")
	if !ok {
		return Route{}, errors.New("bad route")
	}
	h, p, ok := strings.Cut(target, ":")
	if !ok {
		return Route{}, errors.New("bad route")
	}
	lp, err1 := strconv.Atoi(l)
	port, err2 := strconv.Atoi(p)
	host, err3 := netguard.Hostname(h)
	if err := errors.Join(err1, err2, err3, netguard.Port(port)); err != nil {
		return Route{}, err
	}
	return Route{Listen: lp, Host: host, Port: port}, nil
}

type Relay struct {
	Allow    []netip.Prefix
	Resolve  func(ctx context.Context, host string) ([]netip.Addr, error)
	Limiter  *Limiter
	MaxConns int
	Idle     time.Duration
	Log      func(event, detail string)
}

// Dial resolves the host, drops every forbidden address, then connects to a
// checked address (never to the name).
func (r *Relay) Dial(ctx context.Context, rt Route) (net.Conn, error) {
	addrs, err := r.Resolve(ctx, rt.Host)
	if err != nil {
		return nil, fmt.Errorf("resolve: %w", err)
	}
	var last error = errors.New("no address")
	for _, a := range addrs {
		if err := netguard.Check(a, r.Allow); err != nil {
			last = err
			continue
		}
		d := net.Dialer{Timeout: 20 * time.Second}
		c, err := d.DialContext(ctx, "tcp", netip.AddrPortFrom(a.Unmap(), uint16(rt.Port)).String())
		if err == nil {
			return c, nil
		}
		last = err
	}
	return nil, last
}

func (r *Relay) Serve(ctx context.Context, ln net.Listener, rt Route) error {
	go func() { <-ctx.Done(); ln.Close() }()
	slots := make(chan struct{}, r.MaxConns)
	for {
		c, err := ln.Accept()
		if err != nil {
			if ctx.Err() != nil {
				return nil
			}
			return err
		}
		select {
		case slots <- struct{}{}:
			go func() { defer func() { <-slots }(); r.handle(ctx, c, rt) }()
		default:
			r.Log("busy", rt.Host)
			c.Close()
		}
	}
}

func (r *Relay) handle(ctx context.Context, in net.Conn, rt Route) {
	defer in.Close()
	out, err := r.Dial(ctx, rt)
	if err != nil {
		if errors.Is(err, netguard.ErrDenied) {
			r.Log("denied", rt.Host)
		} else {
			r.Log("unreachable", rt.Host)
		}
		return
	}
	defer out.Close()
	var wg sync.WaitGroup
	wg.Add(2)
	cp := func(dst, src net.Conn) {
		defer wg.Done()
		r.pipe(ctx, dst, src)
		if t, ok := dst.(*net.TCPConn); ok {
			t.CloseWrite()
		}
	}
	go cp(out, in)
	go cp(in, out)
	wg.Wait()
}

func (r *Relay) pipe(ctx context.Context, dst, src net.Conn) {
	buf := make([]byte, 32<<10)
	for {
		// Activity in either direction keeps both alive.
		deadline := time.Now().Add(r.Idle)
		src.SetDeadline(deadline)
		dst.SetDeadline(deadline)
		n, err := src.Read(buf)
		if n > 0 {
			if r.Limiter.Wait(ctx, n) != nil {
				return
			}
			if _, werr := dst.Write(buf[:n]); werr != nil {
				return
			}
		}
		if err != nil {
			if !errors.Is(err, io.EOF) {
				dst.Close()
			}
			return
		}
	}
}

// Limiter caps the total bytes per second of a job. A nil Limiter is unlimited.
type Limiter struct {
	mu   sync.Mutex
	rate float64
	next time.Time
}

func NewLimiter(bytesPerSecond int) *Limiter {
	if bytesPerSecond <= 0 {
		return nil
	}
	return &Limiter{rate: float64(bytesPerSecond)}
}

func (l *Limiter) Wait(ctx context.Context, n int) error {
	if l == nil {
		return nil
	}
	l.mu.Lock()
	now := time.Now()
	if l.next.Before(now) {
		l.next = now
	}
	wait := l.next.Sub(now)
	l.next = l.next.Add(time.Duration(float64(n) / l.rate * float64(time.Second)))
	l.mu.Unlock()
	if wait <= 0 {
		return nil
	}
	t := time.NewTimer(wait)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-t.C:
		return nil
	}
}
