package msoauth

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

const id = "11111111-2222-3333-4444-555555555555"

func TestTokenAndErrors(t *testing.T) {
	status, body := 200, `{"token_type":"Bearer","expires_in":3599,"access_token":"abc.def"}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		r.ParseForm()
		if r.URL.Path != "/"+id+"/oauth2/v2.0/token" || r.Form.Get("grant_type") != "client_credentials" || r.Form.Get("scope") != scope || r.Form.Get("client_secret") != "s&c=r+t" {
			t.Errorf("request %s %v", r.URL, r.Form)
		}
		w.WriteHeader(status)
		fmt.Fprint(w, body)
	}))
	defer srv.Close()
	c := &Client{Authority: srv.URL}
	app := App{id, id, "s&c=r+t"}
	tok, err := c.Token(context.Background(), app)
	if err != nil || tok.Value != "abc.def" || time.Until(tok.Expires) < 58*time.Minute {
		t.Fatal(tok, err)
	}
	for _, x := range []struct {
		status int
		body   string
		reason string
		retry  bool
	}{
		{401, `{"error":"invalid_client","error_description":"AADSTS7000215: Invalid client secret provided. s&c=r+t"}`, "ms_secret_invalid", false},
		{401, `{"error_description":"AADSTS7000222: expired"}`, "ms_secret_expired", false},
		{400, `{"error_description":"AADSTS700016: not found"}`, "ms_app_unknown", false},
		{400, `{"error_description":"AADSTS90002: Tenant"}`, "ms_directory_unknown", false},
		{400, `{"error_description":"AADSTS1: other"}`, "ms_refused", false},
		{503, `oops`, "ms_unreachable", true},
		{200, `{"expires_in":10}`, "ms_refused", false},
		{200, `{"access_token":"a\nb","expires_in":10}`, "ms_refused", false},
	} {
		status, body = x.status, x.body
		_, err := c.Token(context.Background(), app)
		var e *Error
		if !errors.As(err, &e) || e.Reason != x.reason || e.Retry != x.retry || strings.Contains(err.Error(), "s&c") {
			t.Errorf("%s: %v", x.body, err)
		}
	}
	if _, err := c.Token(context.Background(), App{"../../evil", id, "x"}); err == nil {
		t.Error("bad directory accepted")
	}
}

func TestKeepRenewsBeforeExpiry(t *testing.T) {
	n := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		n++
		if n == 2 {
			w.WriteHeader(500)
			return
		}
		fmt.Fprintf(w, `{"expires_in":2,"access_token":"t%d"}`, n)
	}))
	defer srv.Close()
	ctx, cancel := context.WithTimeout(context.Background(), 4500*time.Millisecond)
	defer cancel()
	var got []string
	failures := 0
	(&Client{Authority: srv.URL}).Keep(ctx, App{id, id, "x"}, Token{"t0", time.Now().Add(2 * time.Second)}, func(s string) { got = append(got, s) }, func(error) { failures++ })
	if len(got) < 2 || got[0] != "t1" || got[1] != "t3" || failures != 1 {
		t.Fatal(got, failures)
	}
}
