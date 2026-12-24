// Package smartermail creates mailboxes with the account of a domain
// administrator. It only ever lists and adds: no call here changes or removes
// an existing mailbox.
package smartermail

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/netip"
	"strings"
	"time"

	"mailportage/internal/netguard"
	"mailportage/internal/relay"
)

// Error carries a reason code that the pages translate.
type Error struct{ Reason string }

func (e *Error) Error() string { return e.Reason }

var (
	ErrRefused      = &Error{Reason: "admin_refused"}
	ErrTwoFactor    = &Error{Reason: "admin_two_factor"}
	ErrNotAdmin     = &Error{Reason: "admin_not_domain_admin"}
	ErrUnreachable  = &Error{Reason: "admin_unreachable"}
	ErrCertificate  = &Error{Reason: "admin_certificate"}
	ErrOtherProduct = &Error{Reason: "admin_not_smartermail"}
	ErrExists       = &Error{Reason: "dest_box_name_taken"}
	ErrLimit        = &Error{Reason: "dest_box_limit"}
	ErrPassword     = &Error{Reason: "dest_box_password_rules"}
	ErrNotCreated   = &Error{Reason: "dest_box_not_created"}
)

// Transport reaches public addresses only, by HTTPS, with the same check as the
// gateway of the copies. It never follows a proxy.
func Transport(allow []netip.Prefix, roots *x509.CertPool) http.RoundTripper {
	r := &relay.Relay{Allow: allow, Resolve: func(ctx context.Context, h string) ([]netip.Addr, error) {
		return net.DefaultResolver.LookupNetIP(ctx, "ip", h)
	}}
	return &http.Transport{
		DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
			host, _, err := net.SplitHostPort(addr)
			if err != nil {
				return nil, err
			}
			return r.Dial(ctx, relay.Route{Host: host, Port: 443})
		},
		TLSClientConfig:        &tls.Config{RootCAs: roots, MinVersion: tls.VersionTLS12},
		TLSHandshakeTimeout:    20 * time.Second,
		ResponseHeaderTimeout:  60 * time.Second,
		MaxResponseHeaderBytes: 64 << 10,
		IdleConnTimeout:        30 * time.Second,
	}
}

type Client struct {
	base, user, password, token string
	http                        *http.Client
}

// Open signs in as the administrator of one domain.
func Open(ctx context.Context, t http.RoundTripper, host, user, password string) (*Client, error) {
	h, err := netguard.Hostname(host)
	if err != nil {
		return nil, ErrUnreachable
	}
	c := &Client{base: "https://" + h + "/api/v1/", user: user, password: password, http: &http.Client{Transport: t, Timeout: 90 * time.Second,
		// The password must not follow a redirection to another server.
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}}
	return c, c.signIn(ctx)
}

type answer struct {
	Success       bool     `json:"success"`
	Message       string   `json:"message"`
	AccessToken   string   `json:"accessToken"`
	IsDomainAdmin bool     `json:"isDomainAdmin"`
	Usernames     []string `json:"usernames"`
	known         bool     // the answer has the shape of this product
}

func (c *Client) call(ctx context.Context, method, path, token string, body any) (int, answer, error) {
	var a answer
	var in io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return 0, a, err
		}
		in = bytes.NewReader(b)
	}
	rq, err := http.NewRequestWithContext(ctx, method, c.base+path, in)
	if err != nil {
		return 0, a, err
	}
	rq.Header.Set("Content-Type", "application/json")
	if token != "" {
		rq.Header.Set("Authorization", "Bearer "+token)
	}
	rs, err := c.http.Do(rq)
	if err != nil {
		// The text of the error is dropped: it names addresses.
		var cert *tls.CertificateVerificationError
		if errors.As(err, &cert) {
			return 0, a, ErrCertificate
		}
		return 0, a, ErrUnreachable
	}
	defer rs.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(rs.Body, 16<<20))
	if err != nil || rs.StatusCode >= 500 || rs.StatusCode == http.StatusTooManyRequests {
		return rs.StatusCode, a, ErrUnreachable
	}
	var shape struct{ Success *bool }
	a.known = json.Unmarshal(raw, &shape) == nil && shape.Success != nil && json.Unmarshal(raw, &a) == nil
	return rs.StatusCode, a, nil
}

func (c *Client) signIn(ctx context.Context) error {
	_, a, err := c.call(ctx, http.MethodPost, "auth/authenticate-user", "", map[string]string{"username": c.user, "password": c.password})
	switch {
	case err != nil:
		return err
	case !a.known:
		return ErrOtherProduct
	case strings.HasPrefix(a.Message, "TWO_FACTOR"):
		return ErrTwoFactor // announced as a success, with a token that is good for nothing
	case !a.Success:
		return ErrRefused
	case !a.IsDomainAdmin || a.AccessToken == "":
		return ErrNotAdmin
	}
	c.token = a.AccessToken
	return nil
}

// ask signs in again once: a token lasts a quarter of an hour, less than the
// creation of a few hundred mailboxes.
func (c *Client) ask(ctx context.Context, method, path string, body any) (answer, error) {
	for again := false; ; again = true {
		status, a, err := c.call(ctx, method, path, c.token, body)
		if err != nil {
			return a, err
		}
		if status == http.StatusUnauthorized && !again {
			if err := c.signIn(ctx); err != nil {
				return a, err
			}
			continue
		}
		if status == http.StatusUnauthorized || status == http.StatusForbidden {
			return a, ErrNotAdmin
		}
		if !a.known {
			return a, ErrOtherProduct
		}
		return a, nil
	}
}

// Users returns the names of the domain, in lower case, without the domain.
func (c *Client) Users(ctx context.Context) (map[string]bool, error) {
	a, err := c.ask(ctx, http.MethodGet, "settings/domain/list-usernames/", nil)
	if err != nil {
		return nil, err
	}
	if !a.Success || len(a.Usernames) == 0 {
		return nil, ErrOtherProduct // the administrator is always there
	}
	out := make(map[string]bool, len(a.Usernames))
	for _, u := range a.Usernames {
		out[strings.ToLower(u)] = true
	}
	return out, nil
}

// Create adds one ordinary mailbox. The server refuses a name already in use,
// even by an alias, so nothing can be overwritten.
func (c *Client) Create(ctx context.Context, name, password string) error {
	a, err := c.ask(ctx, http.MethodPost, "settings/domain/user-put", map[string]any{"userData": map[string]any{"userName": name, "password": password,
		"securityFlags": map[string]any{"authType": 0, "isDomainAdmin": false}}})
	switch {
	case err != nil:
		return err
	case a.Success:
		return nil
	case strings.Contains(a.Message, "ALREADY_EXISTS"):
		return ErrExists
	case strings.Contains(a.Message, "LIMIT"):
		return ErrLimit
	case strings.Contains(a.Message, "PASSWORD"):
		return ErrPassword
	}
	return ErrNotCreated
}

// Accepts tells whether a password opens a mailbox of the same server.
func (c *Client) Accepts(ctx context.Context, user, password string) (bool, error) {
	_, a, err := c.call(ctx, http.MethodPost, "auth/authenticate-user", "", map[string]string{"username": user, "password": password})
	return err == nil && a.known && a.Success, err
}
