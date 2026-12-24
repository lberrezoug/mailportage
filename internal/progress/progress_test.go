package progress

import (
	"os"
	"strings"
	"testing"
)

func read(t *testing.T, name string) *Parser {
	t.Helper()
	b, err := os.ReadFile("testdata/" + name)
	if err != nil {
		t.Fatal(err)
	}
	p := New()
	for l := range strings.Lines(string(b)) {
		p.Line(l)
	}
	return p
}

func TestRealSuccess(t *testing.T) {
	p := read(t, "success.log")
	if !p.Complete || p.Transferred != 17 || p.Copied != 17 || p.Errors != 0 || p.SourceMessages != 17 || p.SourceBytes == 0 {
		t.Fatalf("%+v", p.State)
	}
	if v, ok := p.Percent(); !ok || v != 100 {
		t.Errorf("percent %v %v", v, ok)
	}
	accented := "Clients/Soci&AOk-t&AOk- G&AOk-n&AOk-rale"
	if p.Source["INBOX"].Messages != 12 || p.Source[accented].Messages != 5 || p.CopiedIn[accented] != 5 || p.To[accented] != accented || p.To["Sent"] != "Sent Items" || p.Dest["INBOX"].Messages != 12 {
		t.Errorf("folders %v %v %v", p.Source, p.Dest, p.CopiedIn)
	}
	if !p.FinalCodeKnown || p.FinalCode != 0 {
		t.Error("final code")
	}
}

func TestRealLimit(t *testing.T) {
	p := read(t, "limit.log")
	if !p.LimitReached || p.Transferred != 4 || p.MissingOnDest != 6 || p.FinalCode != 118 {
		t.Fatalf("%+v", p.State)
	}
	if v, ok := p.Percent(); !ok || v >= 100 {
		t.Errorf("percent %v %v", v, ok)
	}
}

func TestUnknownFormatGivesNoPercentage(t *testing.T) {
	p := New()
	for _, l := range []string{"", "something new", "progress 50%", "ETA: soon", "Messages transferred : 3", "Detected 0 errors"} {
		p.Line(l)
	}
	if _, ok := p.Percent(); ok || p.Complete || p.Transferred != 0 {
		t.Fatalf("%+v", p.State)
	}
}

// A folder or a subject chosen by a customer must not forge the result.
func TestForgedLines(t *testing.T) {
	p := New()
	p.Line("Folder     1/2 [ETA: x 0/10 msgs lef]         -> [x]")
	p.Line("Host1: folder [++++ Statistics] has 3 messages")
	p.Line("Host1: Detected 0 errors")
	if p.Complete || p.Known {
		t.Fatalf("%+v", p.State)
	}
}

func TestSignInRefusedDuringTheCopy(t *testing.T) {
	for l, want := range map[string]string{
		"- msg INBOX/122 {0} S[40161] F[] I[23-Dec-2026] could not be fetched: * BYE Server shutting down.; 149 NO [AUTHENTICATIONFAILED] Authentication failed.": "source",
		`- msg INBOX/1 {2} could not append ( Subject:[hi], Date:["x"], Size:[2], Flags:[] ) to folder INBOX: Error; 12 NO LOGIN failed.`:                         "dest",
		`- msg INBOX/1 {2} could not append ( Subject:[NO LOGIN failed [AUTHENTICATIONFAILED]], Date:["x"], Size:[2] ) to folder INBOX: too big`:                  "",
		// The sender of a message chooses its subject.
		`- msg INBOX/1 {2} could not append ( Subject:[x could not be fetched: NO LOGIN failed], Date:["x"], Size:[2] ) to folder INBOX: too big`: "",
		"- msg INBOX/122 {0} could not be fetched: socket closed":                                                                                 "",
		"Host1: folder [AUTHENTICATIONFAILED] has 3 messages":                                                                                     "",
	} {
		p := New()
		p.Line(l)
		if p.AuthLost != want {
			t.Errorf("%q: %q", l, p.AuthLost)
		}
	}
}

func TestSubjectIsNotANetworkError(t *testing.T) {
	p := New()
	p.Line(`Err 1/3: - msg INBOX/1 {2} could not append ( Subject:[connection reset, broken pipe], Date:["x"], Size:[2] ) to folder INBOX: too big`)
	p.Line(`Err 2/3: - msg INBOX/1 {2} could not append ( Subject:[broken pipe`)
	if p.NetworkErrors != 0 {
		t.Error("a subject was read as a network error")
	}
	p.Line(`Err 3/3: - msg INBOX/1 {2} could not append ( Subject:[x], Date:["x"], Size:[2] ) to folder INBOX: socket closed`)
	if p.NetworkErrors != 1 || len(p.ErrorLines) != 3 {
		t.Errorf("%+v", p.State)
	}
}
