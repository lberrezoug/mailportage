package service

import (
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
