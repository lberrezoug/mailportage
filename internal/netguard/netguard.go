// Package netguard decides which network addresses a migration may reach.
package netguard

import (
	"errors"
	"fmt"
	"net/netip"
	"regexp"
	"strings"
)

var ErrDenied = errors.New("address not allowed")

// Ranges that are not covered by the netip helpers but are not public either.
var blocked = mustPrefixes(
	"0.0.0.0/8", "100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24",
	"198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24", "240.0.0.0/4",
	"64:ff9b::/96", "64:ff9b:1::/48", "100::/64", "2001::/23", "2001:db8::/32",
	"2002::/16", "3fff::/20", "5f00::/16", "fec0::/10",
)

func mustPrefixes(in ...string) []netip.Prefix {
	out := make([]netip.Prefix, len(in))
	for i, s := range in {
		out[i] = netip.MustParsePrefix(s)
	}
	return out
}

// Check accepts public unicast addresses, plus the operator's own allow list.
func Check(addr netip.Addr, allow []netip.Prefix) error {
	if addr.Zone() != "" {
		return fmt.Errorf("%w: %s", ErrDenied, addr)
	}
	addr = addr.Unmap()
	for _, p := range allow {
		if p.Contains(addr) {
			return nil
		}
	}
	if !addr.IsGlobalUnicast() || addr.IsPrivate() {
		return fmt.Errorf("%w: %s", ErrDenied, addr)
	}
	// Outside 2000::/3 no IPv6 address is publicly routed.
	if addr.Is6() && !netip.MustParsePrefix("2000::/3").Contains(addr) {
		return fmt.Errorf("%w: %s", ErrDenied, addr)
	}
	for _, p := range blocked {
		if p.Contains(addr) {
			return fmt.Errorf("%w: %s", ErrDenied, addr)
		}
	}
	return nil
}

var label = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)

// Hostname normalises a server name. IP addresses are refused: a certificate
// check needs a name, and nobody should type an internal address here.
func Hostname(s string) (string, error) {
	h := strings.TrimSuffix(strings.ToLower(strings.TrimSpace(s)), ".")
	if len(h) == 0 || len(h) > 253 {
		return "", errors.New("invalid server name")
	}
	if _, err := netip.ParseAddr(h); err == nil {
		return "", errors.New("a server name is required, not an IP address")
	}
	parts := strings.Split(h, ".")
	if len(parts) < 2 {
		return "", errors.New("invalid server name")
	}
	for _, p := range parts {
		if !label.MatchString(p) {
			return "", errors.New("invalid server name")
		}
	}
	// "127.1" and "0x7f.1" style names are read as addresses by some resolvers.
	if last := parts[len(parts)-1]; last[0] >= '0' && last[0] <= '9' {
		return "", errors.New("invalid server name")
	}
	return h, nil
}

// Port accepts the two IMAP ports only.
func Port(p int) error {
	if p != 143 && p != 993 {
		return errors.New("only ports 143 and 993 are allowed")
	}
	return nil
}
