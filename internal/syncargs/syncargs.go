// Package syncargs builds the imapsync argument list. There is no way to pass
// an arbitrary option: only the fields below exist.
package syncargs

import (
	"errors"
	"fmt"
	"strings"

	"mailportage/internal/folders"
	"mailportage/internal/job"
	"mailportage/internal/netguard"
)

type Spec struct {
	Source, Dest job.Side
	Plan         folders.Plan
	// AfterCutover keeps the read/unread state already changed on the destination.
	AfterCutover bool
	// MaxBytes stops the run cleanly once reached, 0 = no limit.
	MaxBytes  int64
	SizesOnly bool
	DryRun    bool
}

func clean(s string) error {
	if s == "" || len(s) > 1000 || strings.ContainsFunc(s, func(r rune) bool { return r < 32 || r == 127 }) {
		return errors.New("invalid value")
	}
	return nil
}

func side(n int, s job.Side) ([]string, error) {
	h, err := netguard.Hostname(s.Host)
	if err != nil {
		return nil, err
	}
	if err := clean(s.User); err != nil {
		return nil, fmt.Errorf("user%d: %w", n, err)
	}
	mode := "ssl"
	if s.StartTLS {
		mode = "tls"
	}
	// Every value is glued to its option with "=", so it can never be read as an option.
	a := []string{
		fmt.Sprintf("--host%d=%s", n, h),
		fmt.Sprintf("--port%d=%d", n, s.Port),
		fmt.Sprintf("--%s%d", mode, n),
		fmt.Sprintf("--user%d=%s", n, s.User),
	}
	if s.OAuth {
		// imapsync reads the file again each time it has to sign in.
		a = append(a, fmt.Sprintf("--oauthaccesstoken%d=%s", n, s.PassFile))
	} else {
		a = append(a, fmt.Sprintf("--passfile%d=%s", n, s.PassFile))
	}
	if s.Insecure {
		return append(a, fmt.Sprintf("--sslargs%d=SSL_verify_mode=0", n)), nil
	}
	// imapsync does not check certificates by default, and does not check the
	// name at all with STARTTLS: both are requested explicitly.
	a = append(a,
		fmt.Sprintf("--sslargs%d=SSL_verify_mode=1", n),
		fmt.Sprintf("--sslargs%d=SSL_verifycn_scheme=imap", n),
		fmt.Sprintf("--sslargs%d=SSL_verifycn_name=%s", n, h))
	if s.CAFile != "" {
		a = append(a, fmt.Sprintf("--sslargs%d=SSL_ca_file=%s", n, s.CAFile))
	}
	return a, nil
}

func Build(s Spec) ([]string, error) {
	a := []string{"--nosslcheck", "--noreleasecheck", "--nolog", "--noemailreport1", "--noemailreport2",
		"--tmpdir=" + job.TmpDir, "--pidfile=" + job.TmpDir + "/imapsync.pid"}
	for n, sd := range []job.Side{s.Source, s.Dest} {
		x, err := side(n+1, sd)
		if err != nil {
			return nil, err
		}
		a = append(a, x...)
	}
	if len(s.Plan.Folders) == 0 {
		return nil, errors.New("no folder to copy")
	}
	// Message-Id only. imapsync also uses Received by default, but SmarterMail
	// (build 9847) never returns that header in a partial fetch: every such
	// message would be copied again at each run.
	a = append(a, "--useheader=Message-Id", "--addheader", "--subscribeall",
		// A message marked as deleted at the source must not arrive marked for deletion.
		`--regexflag=s/\\Deleted//gi`)
	if s.Plan.Labels {
		a = append(a, "--skipcrossduplicates")
	} else {
		a = append(a, "--noskipcrossduplicates")
	}
	if s.AfterCutover {
		a = append(a, "--noresyncflags")
	}
	if s.MaxBytes > 0 {
		a = append(a, fmt.Sprintf("--exitwhenover=%d", s.MaxBytes))
	}
	if s.SizesOnly {
		a = append(a, "--justfoldersizes")
	}
	if s.DryRun {
		a = append(a, "--dry")
	}
	a = append(a, "--folderfirst=INBOX")
	add := func(opt, v string) error {
		if err := clean(v); err != nil {
			return fmt.Errorf("%s: %w", opt, err)
		}
		a = append(a, "--"+opt+"="+v)
		return nil
	}
	for _, f := range s.Plan.Folders {
		if err := add("folder", f); err != nil {
			return nil, err
		}
	}
	for _, f := range s.Plan.Last {
		if err := add("folderlast", f); err != nil {
			return nil, err
		}
	}
	for _, m := range s.Plan.Map {
		if err := add("f1f2", m[0]+"="+m[1]); err != nil {
			return nil, err
		}
	}
	return a, nil
}
