package vault

import (
	"crypto/rand"
	"encoding/base64"
	"errors"
	"fmt"
	"regexp"
	"strings"
	"testing"

	"golang.org/x/crypto/nacl/box"
)

func TestOpenOnlyForTheRightUse(t *testing.T) {
	_, priv, _ := Generate()
	m, err := ParseMaster([]byte(priv + "\n"))
	if err != nil {
		t.Fatal(err)
	}
	tpub, tpriv, _ := box.GenerateKey(rand.Reader)
	wrapped, _ := box.SealAnonymous(nil, tpriv[:], &m.public, rand.Reader)
	b := Bound{"id", "source", "mail.example.org", "é@example.org"}
	msg := fmt.Sprintf(`{"v":1,"mailbox":"id","side":"source","host":"mail.example.org","user":"é@example.org","password":%q}`,
		base64.StdEncoding.EncodeToString([]byte("s e\xffcret")))
	sealed, _ := box.SealAnonymous(nil, []byte(msg), tpub, rand.Reader)
	if p, err := m.Open(wrapped, sealed, b); err != nil || p != "s e\xffcret" {
		t.Fatal(p, err)
	}
	for _, other := range []Bound{{"other", b.Side, b.Host, b.User}, {b.Mailbox, "dest", b.Host, b.User}, {b.Mailbox, b.Side, "evil.example", b.User}, {b.Mailbox, b.Side, b.Host, "x"}} {
		if _, err := m.Open(wrapped, sealed, other); !errors.Is(err, ErrMoved) {
			t.Errorf("%+v: %v", other, err)
		}
	}
	_, priv2, _ := Generate()
	m2, _ := ParseMaster([]byte(priv2))
	if _, err := m2.Open(wrapped, sealed, b); !errors.Is(err, ErrUnreadable) {
		t.Error("opened with another master key")
	}
	if _, err := ParseMaster([]byte("short")); err == nil {
		t.Error("bad key accepted")
	}
}

func TestGeneratedPasswords(t *testing.T) {
	_, priv, _ := Generate()
	m, _ := ParseMaster([]byte(priv))
	tpub, tpriv, _ := box.GenerateKey(rand.Reader)
	wrapped, _ := box.SealAnonymous(nil, tpriv[:], &m.public, rand.Reader)
	b := Bound{"id", "dest", "mail.example.org", "a@example.org"}
	form := regexp.MustCompile(`^[A-Za-z][A-Za-z2-9]{4}(-[A-Za-z2-9]{5}){3}$`)
	seen := map[string]bool{}
	for range 2000 {
		p := NewPassword()
		if !form.MatchString(p) || seen[p] || strings.ToLower(p) == p || strings.ToUpper(p) == p || !strings.ContainsAny(p, digits) {
			t.Fatal("weak or repeated password")
		}
		seen[p] = true
	}
	sealed, err := Seal(tpub[:], b, "x-1")
	if err != nil {
		t.Fatal(err)
	}
	if p, err := m.Open(wrapped, sealed, b); err != nil || p != "x-1" {
		t.Error(p, err)
	}
}
