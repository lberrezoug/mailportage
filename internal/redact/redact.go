// Package redact removes secrets and control characters from log lines.
package redact

import (
	"encoding/base64"
	"slices"
	"strings"
	"sync"
	"unicode/utf8"
)

const Mask = "[hidden]"

type Redactor struct {
	mu      sync.RWMutex
	secrets []string
}

func New(secrets ...string) *Redactor {
	r := &Redactor{}
	r.Add(secrets...)
	return r
}

// Add hides more secrets, for example a renewed token.
func (r *Redactor) Add(secrets ...string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	for _, s := range secrets {
		if s == "" {
			continue
		}
		escaped := strings.NewReplacer(`\`, `\\`, `"`, `\"`).Replace(s)
		r.secrets = append(r.secrets, s, escaped, base64.StdEncoding.EncodeToString([]byte(s)))
	}
	// Longest first, so that a secret contained in another leaves no remainder.
	slices.SortFunc(r.secrets, func(a, b string) int { return len(b) - len(a) })
}

func (r *Redactor) Line(s string) string {
	r.mu.RLock()
	defer r.mu.RUnlock()
	for _, x := range r.secrets {
		s = strings.ReplaceAll(s, x, Mask)
	}
	if !utf8.ValidString(s) {
		s = strings.ToValidUTF8(s, "?")
	}
	return strings.Map(func(c rune) rune {
		if c < 32 && c != '\t' || c >= 127 && c < 160 {
			return -1
		}
		return c
	}, s)
}
