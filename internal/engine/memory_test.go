package engine

import (
	"testing"

	"mailportage/internal/job"
)

func TestMemoryFollowsTheLargestFolder(t *testing.T) {
	f := func(n ...int64) (out []job.Folder) {
		for _, m := range n {
			out = append(out, job.Folder{Messages: m})
		}
		return out
	}
	e := &Engine{}
	small := e.memory(f(100, 50), nil, 0)
	big := e.memory(f(100_000), f(100_000), 0)                     // measured peak: 990 MB
	split := e.memory(f(100_000, 100_000), f(100_000, 100_000), 0) // measured peak: 1002 MB
	if small != minMemoryMB || big < 1200 || big > 1600 || split < big || split > big+200 {
		t.Fatal(small, big, split)
	}
	if e.memory(f(5_000_000), nil, 0) != 4096 || e.memory(nil, nil, 2000) != 2000 || (&Engine{Config: Config{MaxMemoryMB: 8000}}).memory(nil, nil, 9000) != 8000 {
		t.Fatal("bounds")
	}
}
