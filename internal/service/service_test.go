package service

import (
	"strconv"
	"strings"
	"testing"

	"mailportage/internal/engine"
	"mailportage/internal/job"
	"mailportage/internal/progress"
)

func TestMissingSpace(t *testing.T) {
	r := func(source, there, usedKB, maxKB int64) engine.Result {
		return engine.Result{Dest: job.SideReport{QuotaUsed: usedKB, QuotaMax: maxKB},
			State: progress.State{SourceBytes: source, Dest: map[string]progress.FolderSize{"INBOX": {Bytes: there}}}}
	}
	if missingSpace(r(1<<40, 0, 0, 0)) || missingSpace(r(9<<20, 0, 0, 10<<10)) || missingSpace(r(20<<20, 15<<20, 15<<10, 21<<10)) {
		t.Error("there was enough room")
	}
	if !missingSpace(r(11<<20, 0, 0, 10<<10)) || !missingSpace(r(9<<20, 0, 5<<10, 10<<10)) {
		t.Error("lack of room not seen")
	}
}

func TestTheReportStaysSmall(t *testing.T) {
	many := map[string]progress.FolderSize{}
	for i := range 30_000 {
		many[strings.Repeat("x", 100)+strconv.Itoa(i)] = progress.FolderSize{}
	}
	r := bounded(map[string]any{"source_folders": many, "seconds": 3})
	if r["truncated"] != true || r["source_folders"] != nil || r["seconds"] != 3 {
		t.Error("too large")
	}
	if r := bounded(map[string]any{"plan": 1}); r["plan"] != 1 {
		t.Error("cut for nothing")
	}
}
