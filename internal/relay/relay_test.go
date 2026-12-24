package relay

import (
	"context"
	"errors"
	"io"
	"net"
	"net/netip"
	"testing"
	"time"

	"mailportage/internal/netguard"
)

func resolver(ips ...string) func(context.Context, string) ([]netip.Addr, error) {
	return func(context.Context, string) ([]netip.Addr, error) {
		var out []netip.Addr
		for _, s := range ips {
			out = append(out, netip.MustParseAddr(s))
		}
		return out, nil
	}
}

func TestDialRefusesInternalAddresses(t *testing.T) {
	for _, ip := range []string{"127.0.0.1", "169.254.169.254", "10.0.0.1", "::1", "::ffff:192.168.0.1"} {
		r := &Relay{Resolve: resolver(ip)}
		if _, err := r.Dial(context.Background(), Route{Host: "evil.example.com", Port: 993}); !errors.Is(err, netguard.ErrDenied) {
			t.Errorf("%s: %v", ip, err)
		}
	}
}

func TestForwardsBothWays(t *testing.T) {
	up, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	go func() {
		c, _ := up.Accept()
		io.Copy(c, c)
		c.Close()
	}()
	port := up.Addr().(*net.TCPAddr).Port
	r := &Relay{Resolve: resolver("127.0.0.1"), Allow: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")},
		MaxConns: 2, Idle: 5 * time.Second, Log: func(a, b string) { t.Log(a, b) }}
	ln, _ := net.Listen("tcp", "127.0.0.1:0")
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go r.Serve(ctx, ln, Route{Host: "x.test", Port: port})
	c, err := net.Dial("tcp", ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	c.Write([]byte("hello"))
	c.(*net.TCPConn).CloseWrite()
	b, _ := io.ReadAll(c)
	if string(b) != "hello" {
		t.Fatalf("got %q", b)
	}
}

func TestParseRoute(t *testing.T) {
	if r, err := ParseRoute("10001=imap.example.com:993"); err != nil || r != (Route{10001, "imap.example.com", 993}) {
		t.Fatal(r, err)
	}
	for _, s := range []string{"", "1=a.com:22", "1=127.0.0.1:993", "1=a.com", "x=a.com:993"} {
		if _, err := ParseRoute(s); err == nil {
			t.Errorf("%q accepted", s)
		}
	}
}

func TestLimiter(t *testing.T) {
	l := NewLimiter(1000)
	start := time.Now()
	for range 4 {
		l.Wait(context.Background(), 100)
	}
	if d := time.Since(start); d < 280*time.Millisecond || d > time.Second {
		t.Fatalf("took %v", d)
	}
	if NewLimiter(0).Wait(context.Background(), 1<<30) != nil {
		t.Fatal("unlimited")
	}
}
