package netguard

import (
	"net/netip"
	"testing"
)

func TestCheck(t *testing.T) {
	bad := []string{"127.0.0.1", "10.0.0.1", "172.16.5.4", "192.168.1.1", "169.254.169.254", "100.64.0.1",
		"0.0.0.0", "224.0.0.1", "255.255.255.255", "::1", "::", "fe80::1", "fd00:ec2::254", "ff02::1",
		"::ffff:127.0.0.1", "::ffff:10.0.0.1", "64:ff9b::7f00:1", "2002:7f00:1::", "::127.0.0.1", "fe80::1%eth0"}
	for _, s := range bad {
		if Check(netip.MustParseAddr(s), nil) == nil {
			t.Errorf("%s must be denied", s)
		}
	}
	for _, s := range []string{"8.8.8.8", "142.250.1.108", "2a00:1450:4001::6c"} {
		if err := Check(netip.MustParseAddr(s), nil); err != nil {
			t.Errorf("%s: %v", s, err)
		}
	}
	allow := []netip.Prefix{netip.MustParsePrefix("10.9.0.0/16")}
	if Check(netip.MustParseAddr("10.9.1.1"), allow) != nil || Check(netip.MustParseAddr("10.8.1.1"), allow) == nil {
		t.Error("allow list not honoured")
	}
}

func TestHostname(t *testing.T) {
	if h, err := Hostname(" IMAP.Example.COM. "); err != nil || h != "imap.example.com" {
		t.Fatal(h, err)
	}
	for _, s := range []string{"", "localhost", "127.0.0.1", "::1", "127.1", "0x7f.1", "a b.com", "--host1.com", "x.com:993",
		"x.com/y", "x_y.com", "-a.com", "a..com", "x.com\n--delete2", "1.2.3.4.5"} {
		if h, err := Hostname(s); err == nil {
			t.Errorf("%q accepted as %q", s, h)
		}
	}
}

func TestPort(t *testing.T) {
	if Port(143) != nil || Port(993) != nil || Port(22) == nil || Port(0) == nil {
		t.Fatal("port policy")
	}
}
