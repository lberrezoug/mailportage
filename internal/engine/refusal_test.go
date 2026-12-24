package engine

import "testing"

func TestRefusal(t *testing.T) {
	for in, want := range map[string]string{
		"NO [ALERT] Application-specific password required: https://support.google.com/accounts/answer/185833 (Failure)":                                "app_password_required",
		"NO [AUTHENTICATIONFAILED] Invalid credentials (Failure)":                                                                                       "auth",
		"NO [ALERT] Your account is not enabled for IMAP use. Please visit your Gmail settings page and enable your account for IMAP access. (Failure)": "imap_disabled",
		"NO [ALERT] Please log in via your web browser: https://support.google.com/mail/accounts/answer/78754 (Failure)":                                "account_blocked",
		"NO LOGIN failed. Account is blocked. Login to your account via a web browser":                                                                  "account_blocked",
		"BAD User is authenticated but not connected.":                                                                                                  "mailbox_closed",
		"NO [ALERT] Too many simultaneous connections. (Failure)":                                                                                       "busy",
		"NO LOGIN failed.":                         "auth",
		"NO AUTHENTICATE failed. BasicAuthBlocked": "basic_auth_disabled",
	} {
		if got, retry := refusal(in); got != want || retry != (want == "busy") {
			t.Errorf("%q: %s %v", in, got, retry)
		}
	}
}
