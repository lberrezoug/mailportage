// Package imapc is a minimal IMAP client: login, folder list and quota.
// It never reads or changes messages.
package imapc

import (
	"bufio"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"net"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"mailportage/internal/job"
)

const (
	maxLiteral = 1 << 20
	maxAnswer  = 8 << 20 // a whole answer, for example the list of folders
)

type Error struct{ Reason, Detail string }

func (e *Error) Error() string { return e.Reason + ": " + e.Detail }

func fail(reason string, err error) *Error { return &Error{reason, err.Error()} }

type client struct {
	c    net.Conn
	r    *bufio.Reader
	n    int
	caps map[string]bool
}

// Inspect logs in and returns what the server says about the mailbox.
func Inspect(s job.Side, password string, ca []byte) job.SideReport {
	rep, err := inspect(s, password, ca)
	if err != nil {
		var e *Error
		if !errors.As(err, &e) {
			e = fail("protocol", err)
		}
		return job.SideReport{Reason: e.Reason, Detail: e.Detail}
	}
	rep.OK = true
	return rep
}

func inspect(s job.Side, password string, ca []byte) (rep job.SideReport, err error) {
	conf := &tls.Config{ServerName: s.Host, InsecureSkipVerify: s.Insecure, MinVersion: tls.VersionTLS12}
	if len(ca) > 0 {
		conf.RootCAs = x509.NewCertPool()
		conf.RootCAs.AppendCertsFromPEM(ca)
	}
	conn, err := net.DialTimeout("tcp", net.JoinHostPort(s.Host, strconv.Itoa(s.Port)), 30*time.Second)
	if err != nil {
		return rep, fail("connect", err)
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(2 * time.Minute))
	c := &client{}
	start := func(nc net.Conn) error {
		t := tls.Client(nc, conf)
		if err := t.Handshake(); err != nil {
			var cert *tls.CertificateVerificationError
			var rec tls.RecordHeaderError
			if errors.As(err, &cert) || errors.As(err, &rec) || strings.Contains(err.Error(), "tls:") {
				return fail("tls", err)
			}
			return fail("connect", err)
		}
		c.c, c.r = t, bufio.NewReader(t)
		return nil
	}
	if s.StartTLS {
		c.c, c.r = conn, bufio.NewReader(conn)
		if _, err := c.line(); err != nil {
			return rep, fail("connect", err)
		}
		if _, err := c.cmd("STARTTLS"); err != nil {
			return rep, fail("tls", err)
		}
		if c.r.Buffered() > 0 {
			return rep, &Error{"tls", "data received before encryption"}
		}
		if err := start(conn); err != nil {
			return rep, err
		}
	} else {
		if err := start(conn); err != nil {
			return rep, err
		}
		if _, err := c.line(); err != nil {
			return rep, fail("connect", err)
		}
	}
	if err := c.capability(); err != nil {
		return rep, fail("protocol", err)
	}
	login := c.login
	if s.OAuth {
		login = c.token
	}
	if err := login(s.User, password); err != nil {
		var no *noError
		if errors.As(err, &no) {
			return rep, fail("auth", err)
		}
		return rep, fail("connect", err)
	}
	if err := c.capability(); err != nil {
		return rep, fail("protocol", err)
	}
	if rep.Folders, err = c.list(); err != nil {
		var no *noError
		if errors.As(err, &no) {
			return rep, fail("auth", err) // signed in, but the mailbox stays closed
		}
		return rep, fail("protocol", err)
	}
	c.count(rep.Folders)
	if c.caps["QUOTA"] {
		rep.QuotaUsed, rep.QuotaMax = c.quota()
	}
	c.cmd("LOGOUT")
	return rep, nil
}

type noError struct{ text string }

func (e *noError) Error() string { return e.text }

// line reads one response line; literals are inlined as quoted strings.
func (c *client) line() (string, error) {
	var b strings.Builder
	for {
		s, err := c.r.ReadString('\n')
		if err != nil {
			return "", err
		}
		s = strings.TrimRight(s, "\r\n")
		if b.Len()+len(s) > maxLiteral {
			return "", errors.New("response too long")
		}
		i := strings.LastIndexByte(s, '{')
		if i < 0 || !strings.HasSuffix(s, "}") {
			b.WriteString(s)
			return b.String(), nil
		}
		n, err := strconv.Atoi(strings.TrimSuffix(s[i+1:len(s)-1], "+"))
		if err != nil || n < 0 || n > maxLiteral {
			b.WriteString(s)
			return b.String(), nil
		}
		lit := make([]byte, n)
		if _, err := io.ReadFull(c.r, lit); err != nil {
			return "", err
		}
		b.WriteString(s[:i])
		b.WriteString(quote(string(lit)))
	}
}

func (c *client) cmd(format string, a ...any) ([]string, error) {
	c.n++
	tag := fmt.Sprintf("m%d", c.n)
	if _, err := fmt.Fprintf(c.c, tag+" "+format+"\r\n", a...); err != nil {
		return nil, err
	}
	var out []string
	size := 0
	for {
		l, err := c.line()
		if err != nil {
			return nil, err
		}
		if rest, ok := strings.CutPrefix(l, tag+" "); ok {
			if strings.HasPrefix(strings.ToUpper(rest), "OK") {
				return out, nil
			}
			return nil, &noError{rest}
		}
		if size += len(l); len(out) > 100_000 || size > maxAnswer {
			return nil, errors.New("answer too long")
		}
		out = append(out, l)
	}
}

func (c *client) capability() error {
	lines, err := c.cmd("CAPABILITY")
	if err != nil {
		return err
	}
	c.caps = map[string]bool{}
	for _, l := range lines {
		if rest, ok := strings.CutPrefix(l, "* CAPABILITY "); ok {
			for _, f := range strings.Fields(strings.ToUpper(rest)) {
				c.caps[f] = true
			}
		}
	}
	return nil
}

func quote(s string) string {
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`).Replace(s) + `"`
}

// token signs in with an OAuth access token.
func (c *client) token(user, token string) error {
	if strings.ContainsAny(user+token, "\r\n\x00\x01") {
		return &noError{"invalid character in credentials"}
	}
	c.n++
	tag := fmt.Sprintf("m%d", c.n)
	msg := base64.StdEncoding.EncodeToString([]byte("user=" + user + "\x01auth=Bearer " + token + "\x01\x01"))
	if _, err := fmt.Fprintf(c.c, "%s AUTHENTICATE XOAUTH2 %s\r\n", tag, msg); err != nil {
		return err
	}
	detail := ""
	for {
		l, err := c.line()
		if err != nil {
			return err
		}
		if rest, ok := strings.CutPrefix(l, "+ "); ok {
			// The server explains the refusal, then waits for an empty line.
			if b, err := base64.StdEncoding.DecodeString(strings.TrimSpace(rest)); err == nil && len(b) < 1000 {
				detail = " " + string(b)
			}
			if _, err := fmt.Fprint(c.c, "\r\n"); err != nil {
				return err
			}
			continue
		}
		if rest, ok := strings.CutPrefix(l, tag+" "); ok {
			if strings.HasPrefix(strings.ToUpper(rest), "OK") {
				return nil
			}
			return &noError{rest + detail}
		}
	}
}

func (c *client) login(user, pass string) error {
	if strings.ContainsAny(user+pass, "\r\n\x00") {
		return &noError{"invalid character in credentials"}
	}
	if c.caps["AUTH=PLAIN"] && c.caps["SASL-IR"] {
		_, err := c.cmd("AUTHENTICATE PLAIN %s", base64.StdEncoding.EncodeToString([]byte("\x00"+user+"\x00"+pass)))
		return err
	}
	_, err := c.cmd("LOGIN %s %s", quote(user), quote(pass))
	return err
}

func (c *client) list() ([]job.Folder, error) {
	cmd := `LIST "" "*"`
	if c.caps["SPECIAL-USE"] && c.caps["LIST-EXTENDED"] {
		cmd = `LIST "" "*" RETURN (SPECIAL-USE)`
	}
	lines, err := c.cmd("%s", cmd)
	if err != nil {
		return nil, err
	}
	var out []job.Folder
	for _, l := range lines {
		if f, ok := parseList(l); ok {
			out = append(out, f)
		}
	}
	return out, nil
}

var listRE = regexp.MustCompile(`(?is)^\* LIST \(([^)]*)\) (NIL|"(?:\\.|[^"\\])*") (.+)$`)

func parseList(l string) (job.Folder, bool) {
	m := listRE.FindStringSubmatch(l)
	if m == nil {
		return job.Folder{}, false
	}
	f := job.Folder{Name: unquote(m[3]), Attrs: strings.Fields(m[1])}
	if !strings.EqualFold(m[2], "NIL") {
		f.Sep = unquote(m[2])
	}
	return f, f.Name != ""
}

func unquote(s string) string {
	if len(s) < 2 || s[0] != '"' {
		return s
	}
	// Extended LIST data may follow the closing quote.
	var b strings.Builder
	for i := 1; i < len(s); i++ {
		switch s[i] {
		case '\\':
			if i++; i < len(s) {
				b.WriteByte(s[i])
			}
		case '"':
			return b.String()
		default:
			b.WriteByte(s[i])
		}
	}
	return b.String()
}

var statusRE = regexp.MustCompile(`(?i)\(MESSAGES (\d+)\)\s*$`)

// count asks the size of each folder: it decides how much memory a copy needs.
func (c *client) count(folders []job.Folder) {
	start := time.Now()
	for i, f := range folders {
		if i >= 2000 || time.Since(start) > 2*time.Minute {
			return
		}
		if slices.ContainsFunc(f.Attrs, func(a string) bool { return strings.EqualFold(a, `\Noselect`) || strings.EqualFold(a, `\NonExistent`) }) {
			continue
		}
		c.c.SetDeadline(time.Now().Add(30 * time.Second))
		lines, err := c.cmd("STATUS %s (MESSAGES)", quote(f.Name))
		var no *noError
		if err != nil && !errors.As(err, &no) {
			return
		}
		for _, l := range lines {
			if m := statusRE.FindStringSubmatch(l); m != nil {
				folders[i].Messages, _ = strconv.ParseInt(m[1], 10, 64)
			}
		}
	}
}

var quotaRE = regexp.MustCompile(`(?i)STORAGE (\d+) (\d+)`)

func (c *client) quota() (used, limit int64) {
	lines, err := c.cmd("GETQUOTAROOT INBOX")
	if err != nil {
		return 0, 0
	}
	for _, l := range lines {
		if m := quotaRE.FindStringSubmatch(l); m != nil {
			used, _ = strconv.ParseInt(m[1], 10, 64)
			limit, _ = strconv.ParseInt(m[2], 10, 64)
		}
	}
	return used, limit
}
