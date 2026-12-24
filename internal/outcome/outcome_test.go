package outcome

import (
	"testing"

	"mailportage/internal/progress"
)

func TestClassify(t *testing.T) {
	ok := progress.State{Complete: true}
	cases := []struct {
		name string
		end  End
		want Outcome
	}{
		{"clean", End{State: ok}, Outcome{Status: Success}},
		{"exit 0 without report is not a success", End{}, Outcome{Failed, "unreadable_report", false}},
		{"exit 0 with errors", End{State: progress.State{Complete: true, Errors: 1}}, Outcome{Warnings, "messages_missing", false}},
		{"exit 0 with missing messages", End{State: progress.State{Complete: true, MissingOnDest: 2}}, Outcome{Warnings, "messages_missing", false}},
		{"source password", End{Code: 161}, Outcome{Failed, "source_auth", false}},
		{"dest password", End{Code: 162}, Outcome{Failed, "dest_auth", false}},
		{"password wins over timeout", End{Code: 161, TimedOut: true}, Outcome{Failed, "source_auth", false}},
		{"network", End{Code: 101}, Outcome{Failed, "source_unreachable", true}},
		{"quota even if another error is more frequent", End{Code: 111, State: progress.State{Complete: true, LimitReached: true, Errors: 3}}, Outcome{Paused, "transfer_limit", false}},
		{"full mailbox", End{Code: 113, State: ok}, Outcome{Failed, "dest_full", false}},
		{"partial", End{Code: 114, State: ok}, Outcome{Warnings, "append_refused", false}},
		{"partial without report", End{Code: 114}, Outcome{Failed, "errors", false}},
		{"stopped", End{Code: 143, Stopped: true}, Outcome{Status: Stopped}},
		{"cut during the copy", End{Code: 141, State: progress.State{Complete: true, Errors: 1, MissingOnDest: 44}}, Outcome{Failed, "connection_lost", true}},
		{"network errors", End{Code: 114, State: progress.State{Complete: true, Errors: 2, NetworkErrors: 1}}, Outcome{Failed, "connection_lost", true}},
		{"identical twins", End{State: progress.State{Complete: true, SourceDups: 2}}, Outcome{Warnings, "duplicates_ignored", false}},
		{"password changed during the copy", End{Code: 143, State: progress.State{AuthLost: "dest", NetworkErrors: 3}}, Outcome{Failed, "dest_auth", false}},
		{"unknown", End{Code: 77, State: ok}, Outcome{Failed, "internal", false}},
	}
	for _, c := range cases {
		if got := Classify(c.end); got != c.want {
			t.Errorf("%s: %+v", c.name, got)
		}
	}
}
