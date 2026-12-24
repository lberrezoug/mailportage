package engine

import (
	"bufio"
	"io"
	"strings"
	"testing"
)

func TestReadLineCutsLongLines(t *testing.T) {
	r := bufio.NewReaderSize(strings.NewReader("ab\n"+strings.Repeat("x", 5000)+"\nend"), 16)
	for _, want := range []int{3, 100, 3} {
		l, err := readLine(r, 100)
		if len(l) != want {
			t.Errorf("%d bytes, want %d", len(l), want)
		}
		if (err == io.EOF) != (want == 3 && l == "end") {
			t.Error(err)
		}
	}
}
