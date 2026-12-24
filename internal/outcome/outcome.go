// Package outcome turns the end of a run into one status and one reason code.
// imapsync returns the code of its most frequent error only, so the final
// statistics are always read as well.
package outcome

import "mailportage/internal/progress"

type Status string

const (
	Success  Status = "success"
	Warnings Status = "warnings"
	Paused   Status = "paused_quota"
	Failed   Status = "failed"
	Stopped  Status = "stopped"
)

type Outcome struct {
	Status Status `json:"status"`
	Reason string `json:"reason,omitempty"`
	// Retry is true for network trouble only, never for a refused password.
	Retry bool `json:"retry"`
}

type End struct {
	Code     int
	Stopped  bool // asked by a person
	TimedOut bool
	State    progress.State
}

func Classify(e End) Outcome {
	s := e.State
	switch {
	case e.Stopped:
		return Outcome{Status: Stopped}
	case s.AuthLost != "":
		return Outcome{Status: Failed, Reason: s.AuthLost + "_auth"}
	case e.Code == 161:
		return Outcome{Status: Failed, Reason: "source_auth"}
	case e.Code == 162:
		return Outcome{Status: Failed, Reason: "dest_auth"}
	case e.TimedOut:
		return Outcome{Status: Failed, Reason: "timeout", Retry: true}
	case s.LimitReached:
		return Outcome{Status: Paused, Reason: "transfer_limit"}
	case e.Code == 113:
		return Outcome{Status: Failed, Reason: "dest_full"}
	case e.Code != 0 && s.NetworkErrors > 0 || e.Code == 141:
		return Outcome{Status: Failed, Reason: "connection_lost", Retry: true}
	case s.TooManyErrors || e.Code == 112:
		return Outcome{Status: Failed, Reason: "too_many_errors"}
	}
	switch e.Code {
	case 0:
		if !s.Complete {
			return Outcome{Status: Failed, Reason: "unreadable_report"}
		}
		if s.Errors > 0 || s.MissingOnDest > 0 {
			return Outcome{Status: Warnings, Reason: "messages_missing"}
		}
		if s.NoHeader > 0 {
			return Outcome{Status: Warnings, Reason: "messages_without_identity"}
		}
		if s.SourceDups > 0 {
			// Usually true copies, but it may be another message that reuses an
			// identifier: never call that a plain success.
			return Outcome{Status: Warnings, Reason: "duplicates_ignored"}
		}
		return Outcome{Status: Success}
	case 101:
		return Outcome{Status: Failed, Reason: "source_unreachable", Retry: true}
	case 102:
		return Outcome{Status: Failed, Reason: "dest_unreachable", Retry: true}
	case 10:
		return Outcome{Status: Failed, Reason: "connection_lost", Retry: true}
	case 12:
		return Outcome{Status: Failed, Reason: "tls"}
	case 16:
		return Outcome{Status: Failed, Reason: "auth"}
	case 111, 114, 115, 116, 117, 119, 120, 121:
		if s.Complete {
			return Outcome{Status: Warnings, Reason: map[int]string{
				111: "errors", 114: "append_refused", 115: "source_unreadable", 116: "folder_refused",
				117: "folder_unreadable", 119: "virus", 120: "flags", 121: "search"}[e.Code]}
		}
		return Outcome{Status: Failed, Reason: "errors"}
	case 137:
		return Outcome{Status: Failed, Reason: "out_of_memory", Retry: true}
	case 6, 143:
		return Outcome{Status: Failed, Reason: "interrupted", Retry: true}
	}
	return Outcome{Status: Failed, Reason: "internal"}
}
