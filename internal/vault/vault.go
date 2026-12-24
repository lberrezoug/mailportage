// Package vault opens the passwords sealed by the web application.
package vault

import (
	"encoding/base64"
	"encoding/json"
	"errors"
	"math/big"
	"strings"

	"crypto/ecdh"
	"crypto/rand"

	"golang.org/x/crypto/nacl/box"
)

var (
	ErrUnreadable = errors.New("sealed password cannot be opened")
	// ErrMoved: the server or the user changed after the password was given.
	ErrMoved = errors.New("password was given for another server or user")
)

type Master struct{ public, private [32]byte }

func NewMaster(private []byte) (*Master, error) {
	k, err := ecdh.X25519().NewPrivateKey(private)
	if err != nil {
		return nil, errors.New("invalid master key")
	}
	m := &Master{}
	copy(m.private[:], private)
	copy(m.public[:], k.PublicKey().Bytes())
	return m, nil
}

// ParseMaster reads the content of the key file.
func ParseMaster(file []byte) (*Master, error) {
	b, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(file)))
	if err != nil {
		return nil, errors.New("invalid master key")
	}
	return NewMaster(b)
}

// Generate returns a new key pair, both halves in base64.
func Generate() (public, private string, err error) {
	pub, priv, err := box.GenerateKey(rand.Reader)
	if err != nil {
		return "", "", err
	}
	return base64.StdEncoding.EncodeToString(pub[:]), base64.StdEncoding.EncodeToString(priv[:]), nil
}

type Bound struct{ Mailbox, Side, Host, User string }

// Open returns the password only if it was sealed for exactly this use.
func (m *Master) Open(wrappedKey, sealed []byte, want Bound) (string, error) {
	key, ok := box.OpenAnonymous(nil, wrappedKey, &m.public, &m.private)
	if !ok {
		return "", ErrUnreadable
	}
	tenant, err := NewMaster(key)
	if err != nil {
		return "", ErrUnreadable
	}
	raw, ok := box.OpenAnonymous(nil, sealed, &tenant.public, &tenant.private)
	if !ok {
		return "", ErrUnreadable
	}
	var p struct {
		V                                   int
		Mailbox, Side, Host, User, Password string
	}
	if json.Unmarshal(raw, &p) != nil || p.V != 1 {
		return "", ErrUnreadable
	}
	if (Bound{p.Mailbox, p.Side, p.Host, p.User}) != want {
		return "", ErrMoved
	}
	pw, err := base64.StdEncoding.DecodeString(p.Password)
	if err != nil {
		return "", ErrUnreadable
	}
	return string(pw), nil
}

// Seal does what the web application does, for a password chosen here.
func Seal(tenantKey []byte, to Bound, password string) ([]byte, error) {
	raw, err := json.Marshal(map[string]any{"v": 1, "mailbox": to.Mailbox, "side": to.Side, "host": to.Host, "user": to.User,
		"password": base64.StdEncoding.EncodeToString([]byte(password))})
	if err != nil {
		return nil, err
	}
	return SealFor(tenantKey, raw)
}

func SealFor(key, raw []byte) ([]byte, error) {
	if len(key) != 32 {
		return nil, errors.New("invalid public key")
	}
	return box.SealAnonymous(nil, raw, (*[32]byte)(key), rand.Reader)
}

// Similar looking characters are left out: people copy these by hand.
const letters = "abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ"
const digits = "23456789"

// NewPassword has four groups such as kT7mq-Rw9xb: 110 bits, every kind of
// character that servers ask for, and a letter first so that no spreadsheet
// takes it for a formula.
func NewPassword() string {
	for {
		b := make([]byte, 0, 23)
		var lower, upper, digit bool
		for i := range 20 {
			if i > 0 && i%5 == 0 {
				b = append(b, '-')
			}
			set := letters + digits
			if i == 0 {
				set = letters
			}
			n, err := rand.Int(rand.Reader, big.NewInt(int64(len(set))))
			if err != nil {
				panic(err) // no randomness: nothing safe can be done
			}
			c := set[n.Int64()]
			lower, upper, digit = lower || c >= 'a', upper || c >= 'A' && c <= 'Z', digit || c <= '9'
			b = append(b, c)
		}
		if lower && upper && digit {
			return string(b)
		}
	}
}
