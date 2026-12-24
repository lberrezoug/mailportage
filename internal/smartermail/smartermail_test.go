package smartermail

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

type fake func(*http.Request) (*http.Response, error)

func (f fake) RoundTrip(r *http.Request) (*http.Response, error) { return f(r) }

func say(status int, body string) *http.Response {
	w := httptest.NewRecorder()
	w.WriteHeader(status)
	io.WriteString(w, body)
	return w.Result()
}

const admin = `{"success":true,"isDomainAdmin":true,"accessToken":"t"}`

func TestSignInAnswers(t *testing.T) {
	for body, want := range map[string]error{
		admin: nil,
		`{"success":false,"message":"USERNAME_OR_PASSWORD_INCORRECT"}`:                                                    ErrRefused,
		`{"success":true,"isAdmin":true,"isDomainAdmin":false,"accessToken":"t","message":"TWO_FACTOR_REQUIRED|rfc6238"}`: ErrTwoFactor,
		`{"success":true,"isDomainAdmin":false,"accessToken":"t"}`:                                                        ErrNotAdmin,
		`{"success":true,"isAdmin":true,"isDomainAdmin":false,"accessToken":"t","message":""}`:                            ErrNotAdmin,
		`<html>webmail</html>`: ErrOtherProduct,
		`{"status":"ok"}`:      ErrOtherProduct,
	} {
		_, err := Open(context.Background(), fake(func(*http.Request) (*http.Response, error) { return say(200, body), nil }), "mail.example.org", "a@example.org", "p")
		if err != want && !(err == nil && want == nil) {
			t.Errorf("%s: %v, want %v", body, err, want)
		}
	}
}

func TestThePasswordNeverFollowsARedirection(t *testing.T) {
	n := 0
	_, err := Open(context.Background(), fake(func(r *http.Request) (*http.Response, error) {
		n++
		rs := say(307, "")
		rs.Header.Set("Location", "https://evil.example/")
		return rs, nil
	}), "mail.example.org", "a@example.org", "p")
	if n != 1 || err != ErrOtherProduct {
		t.Errorf("%d requests, %v", n, err)
	}
}

func TestAnExpiredTokenIsRenewedOnce(t *testing.T) {
	signIns, puts := 0, 0
	c, err := Open(context.Background(), fake(func(r *http.Request) (*http.Response, error) {
		if strings.HasSuffix(r.URL.Path, "authenticate-user") {
			signIns++
			return say(200, admin), nil
		}
		if puts++; puts == 1 {
			return say(401, `{"success":false}`), nil
		}
		var in struct {
			UserData struct {
				UserName      string
				SecurityFlags struct{ IsDomainAdmin bool }
			}
		}
		json.NewDecoder(r.Body).Decode(&in)
		if in.UserData.UserName != "new" || in.UserData.SecurityFlags.IsDomainAdmin {
			t.Errorf("sent %+v", in)
		}
		return say(200, `{"success":true}`), nil
	}), "mail.example.org", "a@example.org", "p")
	if err != nil {
		t.Fatal(err)
	}
	if err := c.Create(context.Background(), "new", "x"); err != nil || signIns != 2 || puts != 2 {
		t.Error(err, signIns, puts)
	}
}

func TestInternalAddressesAreRefused(t *testing.T) {
	for _, h := range []string{"localhost.localdomain", "127.0.0.1", "db"} {
		if _, err := Open(context.Background(), Transport(nil, nil), h, "a@example.org", "p"); !errors.Is(err, ErrUnreachable) {
			t.Errorf("%s: %v", h, err)
		}
	}
}
