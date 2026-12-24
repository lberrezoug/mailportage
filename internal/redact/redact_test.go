package redact

import (
	"strings"
	"testing"
)

func TestLine(t *testing.T) {
	r := New(`p"w\d`, "abc", "abcdef", "")
	for _, in := range []string{`x p"w\d y`, `LOGIN "p\"w\\d"`, "zz abcdef zz", "YWJjZGVm"} {
		out := r.Line(in)
		if !strings.Contains(out, Mask) || strings.Contains(out, "def") {
			t.Errorf("%q -> %q", in, out)
		}
	}
	if got := r.Line("a\x1b[31mb\r\xff"); got != "a[31mb?" {
		t.Errorf("%q", got)
	}
}
