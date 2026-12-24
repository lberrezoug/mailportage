package syncargs

import (
	"regexp"
	"slices"
	"strings"
	"testing"

	"mailportage/internal/folders"
	"mailportage/internal/job"
)

func spec() Spec {
	return Spec{
		Source: job.Side{Host: "imap.example.com", Port: 10001, User: "a@example.com", PassFile: job.SourcePassFile},
		Dest:   job.Side{Host: "dest.example.com", Port: 10002, User: "b@example.com", PassFile: job.DestPassFile},
		Plan:   folders.Plan{Folders: []string{"INBOX"}},
	}
}

func TestOnlyKnownOptions(t *testing.T) {
	s := spec()
	s.Source.User = "--delete2"
	s.Dest.User = "x --expunge1; rm -rf / $(id)"
	s.Plan = folders.Plan{Folders: []string{"--delete1", "`id`"}, Last: []string{"--delete1"}, Map: [][2]string{{"--delete1", "--pipemess=id"}}, Labels: true}
	s.AfterCutover, s.MaxBytes = true, 5
	args, err := Build(s)
	if err != nil {
		t.Fatal(err)
	}
	known := regexp.MustCompile(`^--(nosslcheck|noreleasecheck|nolog|noemailreport[12]|tmpdir|pidfile|host[12]|port[12]|ssl[12]|tls[12]|user[12]|passfile[12]|oauthaccesstoken[12]|sslargs[12]|useheader|addheader|subscribeall|regexflag|(no)?skipcrossduplicates|noresyncflags|exitwhenover|folder|folderfirst|folderlast|f1f2)(=|$)`)
	for _, a := range args {
		if !known.MatchString(a) {
			t.Errorf("unexpected argument %q", a)
		}
	}
	if !slices.Contains(args, "--user1=--delete2") || !slices.Contains(args, "--noresyncflags") || !slices.Contains(args, "--exitwhenover=5") {
		t.Error(args)
	}
}

func TestCertificatesAreChecked(t *testing.T) {
	args, _ := Build(spec())
	all := strings.Join(args, " ")
	for _, want := range []string{"--ssl1", "--ssl2", "--sslargs1=SSL_verify_mode=1", "--sslargs2=SSL_verify_mode=1",
		"--sslargs1=SSL_verifycn_name=imap.example.com", "--sslargs2=SSL_verifycn_name=dest.example.com"} {
		if !strings.Contains(all, want) {
			t.Errorf("missing %s", want)
		}
	}
	s := spec()
	s.Source.Insecure = true
	args, _ = Build(s)
	if !slices.Contains(args, "--sslargs1=SSL_verify_mode=0") || !slices.Contains(args, "--sslargs2=SSL_verify_mode=1") {
		t.Error("the exception must apply to the source only")
	}
}

func TestRefusesBadValues(t *testing.T) {
	for name, change := range map[string]func(*Spec){
		"newline in user": func(s *Spec) { s.Source.User = "a\n--delete2" },
		"empty user":      func(s *Spec) { s.Dest.User = "" },
		"ip host":         func(s *Spec) { s.Source.Host = "127.0.0.1" },
		"no folder":       func(s *Spec) { s.Plan.Folders = nil },
		"bad folder":      func(s *Spec) { s.Plan.Folders = []string{"a\x00b"} },
	} {
		s := spec()
		change(&s)
		if _, err := Build(s); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
}
