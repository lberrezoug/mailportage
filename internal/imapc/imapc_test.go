package imapc

import (
	"bufio"
	"reflect"
	"strings"
	"testing"

	"mailportage/internal/job"
)

func TestParseList(t *testing.T) {
	cases := map[string]job.Folder{
		`* LIST (\HasNoChildren \All) "/" "[Gmail]/Tous les messages"`: {Name: "[Gmail]/Tous les messages", Sep: "/", Attrs: []string{`\HasNoChildren`, `\All`}},
		`* LIST (\Marked \INBOX) "/" INBOX`:                            {Name: "INBOX", Sep: "/", Attrs: []string{`\Marked`, `\INBOX`}},
		`* LIST () NIL "a\"b\\c"`:                                      {Name: `a"b\c`, Attrs: []string{}},
		`* LIST () "\\" "x) y"`:                                        {Name: "x) y", Sep: `\`, Attrs: []string{}},
		`* LIST () "." "--delete2"`:                                    {Name: "--delete2", Sep: ".", Attrs: []string{}},
	}
	for in, want := range cases {
		if got, ok := parseList(in); !ok || !reflect.DeepEqual(got, want) {
			t.Errorf("%s: %+v", in, got)
		}
	}
	if _, ok := parseList("* OK hello"); ok {
		t.Error("not a list line")
	}
}

func TestLiteralIsInlined(t *testing.T) {
	c := &client{r: bufio.NewReader(strings.NewReader("* LIST () \"/\" {5}\r\na\"b c\r\nnext\r\n"))}
	l, err := c.line()
	if err != nil {
		t.Fatal(err)
	}
	if f, ok := parseList(l); !ok || f.Name != `a"b c` {
		t.Fatalf("%q %+v", l, f)
	}
}
