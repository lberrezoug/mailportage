//go:build e2e

// Package e2e runs the engine against throwaway IMAP servers.
package e2e

import (
	"bufio"
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"math/big"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"

	"mailportage/internal/engine"
)

const (
	labNet   = "mp-lab"
	srcHost  = "imap.source.test"
	dovHost  = "imap.dovecot.test"
	smHost   = "mail.smarter.test"
	sm2Host  = "mail.second.test"
	evilHost = "imap.hostile.test" // played by the test program itself
	smImage  = "smartertools/smartermail:100.0.9847"
	dovImage = "dovecot/dovecot:2.4.5"
	// Characters that break naive scripts: separators, quotes, shell, accents, trailing space.
	pass = `p;a,s"s#$H\é'x-- Z9 `
)

var (
	caPEM  []byte
	labDir string
	caPool = x509.NewCertPool()
	eng    *engine.Engine
)

func sh(args ...string) (string, error) {
	b, err := exec.Command("docker", args...).CombinedOutput()
	if err != nil {
		return string(b), fmt.Errorf("docker %s: %w: %s", strings.Join(args, " "), err, b)
	}
	return strings.TrimSpace(string(b)), nil
}

func must(args ...string) string {
	o, err := sh(args...)
	if err != nil {
		panic(err)
	}
	return o
}

func makeCerts(dir string) {
	caKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	ca := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "lab"}, NotBefore: time.Now().Add(-time.Hour),
		NotAfter: time.Now().Add(24 * time.Hour), IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign}
	der, _ := x509.CreateCertificate(rand.Reader, ca, ca, &caKey.PublicKey, caKey)
	caPEM = pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})
	caPool.AppendCertsFromPEM(caPEM)
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	leaf := &x509.Certificate{SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: srcHost}, NotBefore: time.Now().Add(-time.Hour),
		NotAfter: time.Now().Add(24 * time.Hour), DNSNames: []string{srcHost, dovHost, smHost, sm2Host, "webmail.second.test", evilHost},
		KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}}
	der, _ = x509.CreateCertificate(rand.Reader, leaf, ca, &key.PublicKey, caKey)
	kb, _ := x509.MarshalPKCS8PrivateKey(key)
	os.WriteFile(filepath.Join(dir, "cert.pem"), pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), 0o644)
	os.WriteFile(filepath.Join(dir, "key.pem"), pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: kb}), 0o644)
}

const dovConf = `
ssl_server_cert_file = /etc/dovecot/lab-cert.pem
ssl_server_key_file = /etc/dovecot/lab-key.pem
service imap-login {
  inet_listener imaps {
    port = 993
  }
}
auth_mechanisms = plain login xoauth2
oauth2 {
  introspection_mode = post
  introspection_url = http://mp-lab-ms/introspect
  force_introspection = yes
  active_attribute = active
  active_value = true
}
passdb oauth2 {
  mechanisms_filter = xoauth2
}
namespace inbox {
  mailbox "[Gmail]/Tous les messages" {
    special_use = \All
  }
  mailbox "[Gmail]/Messages envoyés" {
    special_use = \Sent
  }
  mailbox "[Gmail]/Corbeille" {
    special_use = \Trash
  }
  mailbox "[Gmail]/Suivis" {
    special_use = \Flagged
  }
}
`

func dovecot(dir, name, host string) {
	must("create", "--name", name, "--label", "mp.lab=1", "--network", labNet, "--network-alias", host,
		"-e", "USER_PASSWORD={PLAIN}"+pass, dovImage)
	conf := filepath.Join(dir, "zz-lab.conf")
	os.WriteFile(conf, []byte(dovConf), 0o644)
	must("cp", conf, name+":/etc/dovecot/conf.d/zz-lab.conf")
	must("cp", filepath.Join(dir, "cert.pem"), name+":/etc/dovecot/lab-cert.pem")
	must("cp", filepath.Join(dir, "key.pem"), name+":/etc/dovecot/lab-key.pem")
	must("start", name)
}

// smarter is a throwaway SmarterMail with one domain.
type smarter struct{ name, host, domain string }

const smAdmin = "Lab-only-Admin-123!"

func (m smarter) api(path, token string, body any) (map[string]any, error) {
	b, _ := json.Marshal(body)
	rq, _ := http.NewRequest("POST", "http://"+m.name+"/api/v1/"+path, bytes.NewReader(b))
	rq.Header.Set("Content-Type", "application/json")
	if token != "" {
		rq.Header.Set("Authorization", "Bearer "+token)
	}
	r, err := http.DefaultClient.Do(rq)
	if err != nil {
		return nil, err
	}
	defer r.Body.Close()
	var out map[string]any
	json.NewDecoder(r.Body).Decode(&out)
	if ok, _ := out["success"].(bool); !ok {
		return out, fmt.Errorf("%s: %s %v", path, r.Status, out)
	}
	return out, nil
}

func (m smarter) login(user string) (string, error) {
	o, err := m.api("auth/authenticate-user", "", map[string]string{"username": user, "password": smAdmin})
	if err != nil {
		return "", err
	}
	return o["accessToken"].(string), nil
}

func (m smarter) add(token, user, password string) error {
	_, err := m.api("settings/domain/user-put", token, map[string]any{"userData": map[string]any{"userName": user, "password": password,
		"securityFlags": map[string]any{"authType": 0, "isDomainAdmin": false}}})
	return err
}

var smUsers = []string{"u1", "u2", "u3", "u4", "u5", "u6", "u7", "u8", "u9"}

// start returns the token of postmaster, the administrator of the domain.
func (m smarter) start(dir string) (string, error) {
	must("run", "-d", "--name", m.name, "--label", "mp.lab=1", "--network", labNet, "--memory", "3g", smImage)
	must("create", "--name", m.name+"-tls", "--label", "mp.lab=1", "--network", labNet, "--network-alias", m.host,
		"--network-alias", "webmail."+m.domain, "mp-labtls:dev", m.name+":143", m.name+":80")
	must("cp", filepath.Join(dir, "cert.pem"), m.name+"-tls:/cert.pem")
	must("cp", filepath.Join(dir, "key.pem"), m.name+"-tls:/key.pem")
	must("start", m.name+"-tls")
	var err error
	for range 90 {
		if _, err = m.api("settings/sysadmin/setup-wizard-save", "", map[string]string{"username": "admin", "password": smAdmin, "dataPath": "/app/Data"}); err == nil {
			break
		}
		time.Sleep(time.Second)
	}
	if err != nil {
		return "", err
	}
	tok, err := m.login("admin")
	if err != nil {
		return "", err
	}
	if _, err = m.api("settings/sysadmin/domain-put", tok, map[string]any{"domainData": map[string]any{"name": m.domain,
		"path": "/app/Data/Domains/" + m.domain, "hostname": m.host, "isEnabled": true}, "adminUsername": "postmaster", "adminPassword": smAdmin}); err != nil {
		return "", err
	}
	return m.login("postmaster@" + m.domain)
}

func smartermail(dir string) error {
	m := smarter{"mp-lab-sm", smHost, "smarter.test"}
	tok, err := m.start(dir)
	for _, u := range smUsers {
		if err == nil {
			err = m.add(tok, u, pass)
		}
	}
	return err
}

func teardown() {
	eng.Cleanup(context.Background())
	if ids, _ := sh("ps", "-aq", "--filter", "label=mp.lab"); ids != "" {
		sh(append([]string{"rm", "-f", "-v"}, strings.Fields(ids)...)...)
	}
	host, _ := os.Hostname()
	sh("network", "disconnect", "-f", labNet, host)
	sh("network", "rm", labNet)
}

func TestMain(m *testing.M) {
	eng = &engine.Engine{Config: engine.Config{JobImage: "mp-job:dev", RelayImage: "mp-relay:dev", EgressNetwork: labNet, MaxDuration: 10 * time.Minute}}
	teardown()
	dir, _ := os.MkdirTemp("", "lab")
	makeCerts(dir)
	labDir = dir
	eng.ExtraCA = caPEM
	if d := os.Getenv("LOG_DIR"); d != "" {
		os.WriteFile(filepath.Join(d, "ca.pem"), caPEM, 0o644)
	}
	must("network", "create", "--internal", "--label", "mp.lab=1", labNet)
	eng.AllowCIDR = []string{must("network", "inspect", "-f", "{{(index .IPAM.Config 0).Subnet}}", labNet)}
	host, _ := os.Hostname()
	must("network", "connect", "--alias", evilHost, labNet, host)
	dovecot(dir, "mp-lab-src", srcHost)
	dovecot(dir, "mp-lab-dov", dovHost)
	if err := smartermail(dir); err != nil {
		fmt.Println("smartermail:", err)
		teardown()
		os.Exit(1)
	}
	code := m.Run()
	if os.Getenv("KEEP_LAB") == "" {
		teardown()
	}
	os.Exit(code)
}

// box is a direct IMAP connection used to prepare and check mailboxes.
type box struct {
	t *testing.T
	c *tls.Conn
	r *bufio.Reader
	n int
}

func open(t *testing.T, host, user string) *box {
	t.Helper()
	var c *tls.Conn
	var err error
	for range 40 {
		if c, err = tls.Dial("tcp", host+":993", &tls.Config{RootCAs: caPool}); err == nil {
			break
		}
		time.Sleep(500 * time.Millisecond)
	}
	if err != nil {
		t.Fatal(err)
	}
	b := &box{t: t, c: c, r: bufio.NewReader(c)}
	b.r.ReadString('\n')
	q := strings.NewReplacer(`\`, `\\`, `"`, `\"`)
	b.cmd(`LOGIN "` + user + `" "` + q.Replace(pass) + `"`)
	t.Cleanup(func() { c.Close() })
	return b
}

func (b *box) try(cmd string) (string, error) {
	b.n++
	tag := fmt.Sprintf("t%d", b.n)
	b.c.SetDeadline(time.Now().Add(time.Minute))
	fmt.Fprintf(b.c, "%s %s\r\n", tag, cmd)
	return b.until(tag)
}

func (b *box) until(tag string) (string, error) {
	var sb strings.Builder
	for {
		l, err := b.r.ReadString('\n')
		if err != nil {
			return sb.String(), err
		}
		if strings.HasPrefix(l, tag+" ") {
			if !strings.HasPrefix(l, tag+" OK") {
				return sb.String(), fmt.Errorf("%s", strings.TrimSpace(l))
			}
			return sb.String(), nil
		}
		sb.WriteString(l)
	}
}

func (b *box) cmd(c string) string {
	b.t.Helper()
	o, err := b.try(c)
	if err != nil {
		b.t.Fatalf("%.60s: %v", c, err)
	}
	return o
}

func (b *box) add(folder, flags, msg string) {
	b.t.Helper()
	b.n++
	tag := fmt.Sprintf("t%d", b.n)
	fmt.Fprintf(b.c, "%s APPEND \"%s\" (%s) {%d}\r\n", tag, folder, flags, len(msg))
	if l, _ := b.r.ReadString('\n'); !strings.HasPrefix(l, "+") {
		b.t.Fatalf("append: %s", l)
	}
	io.WriteString(b.c, msg+"\r\n")
	if _, err := b.until(tag); err != nil {
		b.t.Fatal(err)
	}
}

var (
	existsRE = regexp.MustCompile(`\* (\d+) EXISTS`)
	markRE   = regexp.MustCompile(`(?m)^X-Mark: (\S+)`)
)

func (b *box) count(folder string) int {
	b.t.Helper()
	o, err := b.try(`SELECT "` + folder + `"`)
	if err != nil {
		return -1
	}
	n, _ := strconv.Atoi(existsRE.FindStringSubmatch(o)[1])
	return n
}

// marks returns how many times each test message is present.
func (b *box) marks(folder string) map[string]int {
	b.t.Helper()
	out := map[string]int{}
	if b.count(folder) <= 0 {
		return out
	}
	for _, m := range markRE.FindAllStringSubmatch(b.cmd("FETCH 1:* (BODY.PEEK[HEADER])"), -1) {
		out[strings.TrimSpace(m[1])]++
	}
	return out
}

func message(mark string, size int) string {
	return "From: a@example.com\r\nTo: b@example.com\r\nDate: Mon, 02 Nov 2026 10:00:00 +0000\r\nSubject: Test " + mark +
		"\r\nMessage-ID: <" + mark + "@source.test>\r\nX-Mark: " + mark + "\r\n\r\n" + strings.Repeat("0123456789abcdef\r\n", size/18+1)
}

func (b *box) fill(folder, prefix string, n, size int) {
	b.t.Helper()
	for i := range n {
		b.add(folder, "", message(fmt.Sprintf("%s%d", prefix, i), size))
	}
}

// microsoft starts the token service; tokens last the given number of seconds.
func microsoft(t *testing.T, life int) {
	t.Helper()
	sh("rm", "-f", "mp-lab-ms")
	must("run", "-d", "--name", "mp-lab-ms", "--label", "mp.lab=1", "--network", labNet, "--entrypoint", "/labms", "mp-labtls:dev", strconv.Itoa(life))
	t.Cleanup(func() { sh("rm", "-f", "mp-lab-ms") })
	for range 50 {
		if r, err := http.Get("http://mp-lab-ms/issued"); err == nil {
			r.Body.Close()
			return
		}
		time.Sleep(100 * time.Millisecond)
	}
	t.Fatal("token service did not start")
}

func labms(path string) string {
	r, err := http.Get("http://mp-lab-ms/" + path)
	if err != nil {
		return err.Error()
	}
	defer r.Body.Close()
	b, _ := io.ReadAll(r.Body)
	return string(b)
}

func request(srcUser, dstHost, dstUser string) engine.Request {
	return engine.Request{Source: engine.Endpoint{Host: srcHost, Port: 993, User: srcUser, Password: pass},
		Dest: engine.Endpoint{Host: dstHost, Port: 993, User: dstUser, Password: pass}}
}

func run(t *testing.T, ctx context.Context, rq engine.Request, ev engine.Events) engine.Result {
	t.Helper()
	var logs []string
	outer := ev.Log
	ev.Log = func(l string) {
		logs = append(logs, l)
		if outer != nil {
			outer(l)
		}
	}
	res, err := eng.Run(ctx, rq, ev)
	if d := os.Getenv("LOG_DIR"); d != "" {
		f, _ := os.OpenFile(filepath.Join(d, strings.ReplaceAll(t.Name(), "/", "_")+".log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o666)
		fmt.Fprintln(f, strings.Join(logs, "\n"))
		f.Close()
	}
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("%s %s code=%d copied=%d transferred=%d skipped=%d errors=%d missing=%d noheader=%d dups=%d in %s", res.Status, res.Reason, res.Code,
		res.State.Copied, res.State.Transferred, res.State.Skipped, res.State.Errors, res.State.MissingOnDest, res.State.NoHeader, res.State.SourceDups, res.Took.Round(time.Millisecond))
	for _, e := range res.State.ErrorLines {
		t.Log("  ", e)
	}
	return res
}
