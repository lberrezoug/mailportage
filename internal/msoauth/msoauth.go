// Package msoauth obtains Microsoft 365 access tokens with the client
// credentials flow. That flow has no refresh token: before a token expires, a
// new one is simply requested.
package msoauth

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"time"
)

const (
	DefaultAuthority = "https://login.microsoftonline.com"
	scope            = "https://outlook.office365.com/.default"
)

type App struct{ Directory, ClientID, Secret string }

type Token struct {
	Value   string
	Expires time.Time
}

// Error carries a reason code that the pages translate.
type Error struct {
	Reason string
	Detail string
	Retry  bool
}

func (e *Error) Error() string { return e.Reason + ": " + e.Detail }

type Client struct {
	Authority string
	HTTP      *http.Client
}

var guid = regexp.MustCompile(`^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$`)

// Microsoft error numbers, documented as "AADSTS error codes".
var reasons = map[string]string{
	"AADSTS90002":   "ms_directory_unknown",
	"AADSTS900023":  "ms_directory_unknown",
	"AADSTS700016":  "ms_app_unknown",
	"AADSTS7000215": "ms_secret_invalid",
	"AADSTS7000222": "ms_secret_expired",
	"AADSTS7000112": "ms_app_disabled",
	"AADSTS53003":   "ms_blocked_by_policy",
}

var code = regexp.MustCompile(`AADSTS\d+`)

func (c *Client) Token(ctx context.Context, a App) (Token, error) {
	if !guid.MatchString(a.Directory) || !guid.MatchString(a.ClientID) {
		return Token{}, &Error{Reason: "ms_directory_unknown", Detail: "invalid identifier"}
	}
	base := c.Authority
	if base == "" {
		base = DefaultAuthority
	}
	form := url.Values{"client_id": {a.ClientID}, "client_secret": {a.Secret}, "scope": {scope}, "grant_type": {"client_credentials"}}
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	rq, err := http.NewRequestWithContext(ctx, http.MethodPost, base+"/"+a.Directory+"/oauth2/v2.0/token", strings.NewReader(form.Encode()))
	if err != nil {
		return Token{}, err
	}
	rq.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	h := c.HTTP
	if h == nil {
		h = http.DefaultClient
	}
	asked := time.Now()
	rs, err := h.Do(rq)
	if err != nil {
		return Token{}, &Error{Reason: "ms_unreachable", Detail: "no answer", Retry: true}
	}
	defer rs.Body.Close()
	var out struct {
		AccessToken string `json:"access_token"`
		ExpiresIn   int64  `json:"expires_in"`
		Description string `json:"error_description"`
	}
	err = json.NewDecoder(io.LimitReader(rs.Body, 1<<20)).Decode(&out)
	if rs.StatusCode >= 500 || rs.StatusCode == http.StatusTooManyRequests {
		return Token{}, &Error{Reason: "ms_unreachable", Detail: rs.Status, Retry: true}
	}
	if rs.StatusCode != http.StatusOK {
		n := code.FindString(out.Description)
		reason := reasons[n]
		if reason == "" {
			reason = "ms_refused"
		}
		return Token{}, &Error{Reason: reason, Detail: n}
	}
	if err != nil || out.AccessToken == "" || strings.ContainsAny(out.AccessToken, "\r\n\x00\x01 ") || out.ExpiresIn <= 0 {
		return Token{}, &Error{Reason: "ms_refused", Detail: "unreadable answer"}
	}
	return Token{Value: out.AccessToken, Expires: asked.Add(time.Duration(out.ExpiresIn) * time.Second)}, nil
}

// Keep calls use with a fresh token well before each expiry, until ctx ends.
// A failure is retried: the current token stays valid meanwhile.
func (c *Client) Keep(ctx context.Context, a App, current Token, use func(string), failed func(error)) {
	for {
		wait := time.Until(current.Expires) / 2
		select {
		case <-ctx.Done():
			return
		case <-time.After(max(wait, time.Second)):
		}
		next, err := c.Token(ctx, a)
		if err != nil {
			if ctx.Err() != nil {
				return
			}
			failed(err)
			var e *Error
			if errors.As(err, &e) && !e.Retry {
				// The secret was revoked. Slow down, but notice if it is put right.
				select {
				case <-ctx.Done():
					return
				case <-time.After(time.Minute):
				}
			}
			continue
		}
		current = next
		use(next.Value)
	}
}
