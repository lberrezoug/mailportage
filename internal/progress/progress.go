// Package progress reads imapsync output line by line. It is the only place
// that knows the log format.
package progress

import (
	"regexp"
	"strconv"
	"strings"
)

type FolderSize struct {
	Messages int64 `json:"messages"`
	Bytes    int64 `json:"bytes"`
}

type State struct {
	// Known is false until imapsync gives a usable total: show "progress unavailable".
	Known     bool   `json:"known"`
	Left      int64  `json:"left"`
	Total     int64  `json:"total"`
	Folder    string `json:"folder,omitempty"`
	FolderNum int    `json:"folder_num"`
	FolderCnt int    `json:"folder_count"`

	Copied      int64 `json:"copied"`
	CopiedBytes int64 `json:"copied_bytes"`

	SourceMessages int64 `json:"source_messages"`
	SourceBytes    int64 `json:"source_bytes"`

	// Final statistics, valid only when Complete is true.
	Complete      bool  `json:"complete"`
	Transferred   int64 `json:"transferred"`
	Skipped       int64 `json:"skipped"`
	SourceDups    int64 `json:"source_duplicates"`
	CrossDups     int64 `json:"cross_duplicates"`
	NoHeader      int64 `json:"no_header"`
	MissingOnDest int64 `json:"missing_on_dest"`
	Errors        int64 `json:"errors"`
	NetworkErrors int64 `json:"network_errors"`
	// AuthLost names the side that refused to sign in again during the copy.
	AuthLost       string `json:"auth_lost,omitempty"`
	LimitReached   bool   `json:"limit_reached"`
	TooManyErrors  bool   `json:"too_many_errors"`
	FinalCode      int    `json:"final_code"`
	FinalCodeKnown bool   `json:"final_code_known"`

	Source     map[string]FolderSize `json:"source_folders,omitempty"`
	Dest       map[string]FolderSize `json:"dest_folders,omitempty"`
	CopiedIn   map[string]int64      `json:"copied_in,omitempty"`
	To         map[string]string     `json:"to,omitempty"` // destination of each folder
	ErrorLines []string              `json:"error_lines,omitempty"`
}

// Percent is meaningful only when ok is true.
func (s *State) Percent() (p float64, ok bool) {
	if !s.Known || s.Total <= 0 || s.Left < 0 || s.Left > s.Total {
		return 0, false
	}
	return 100 * float64(s.Total-s.Left) / float64(s.Total), true
}

type Parser struct {
	State
	listing bool
}

func New() *Parser {
	return &Parser{State: State{Source: map[string]FolderSize{}, Dest: map[string]FolderSize{}, CopiedIn: map[string]int64{}, To: map[string]string{}}}
}

var (
	etaRE    = regexp.MustCompile(`ETA: .*\s(-?\d+)/(\d+) msgs left\s*$`)
	msgRE    = regexp.MustCompile(`^msg .*\{(\d+)\}\s+copied to `)
	folderRE = regexp.MustCompile(`^Folder\s+(\d+)/(\d+) \[(.*?)\]\s+-> \[(.*?)\]\s*$`)
	sizeRE   = regexp.MustCompile(`^(Host[12]) folder\s+\d+/\d+ \[(.*)\]\s+Size:\s*(\d+) Messages:\s*(\d+) `)
	totalRE  = regexp.MustCompile(`^Host1 (Nb messages|Total size):\s+(\d+) `)
	statRE   = regexp.MustCompile(`^([A-Z][A-Za-z0-9 ()]+?)\s+:\s+(\d+)\b`)
	errsRE   = regexp.MustCompile(`^Detected (\d+) errors`)
	exitRE   = regexp.MustCompile(`^Exiting with return value (\d+) `)
	errRE    = regexp.MustCompile(`^Err \d+/\d+: (.*)$`)

	fetchRE   = regexp.MustCompile(`^- msg .*\bcould not be fetched: (.*)$`)
	appendRE  = regexp.MustCompile(`^- msg .*\bcould not append \(.*\) to folder .*?: (.*)$`)
	refusedRE = regexp.MustCompile(`(?i)\[AUTHENTICATIONFAILED\]|\bNO (LOGIN|AUTHENTICATE) failed|\bNO .*invalid credentials`)

	networkRE = regexp.MustCompile(`(?i)socket closed|unable to connect|connection (reset|refused|timed out)|broken pipe|not connected|timeout waiting|couldn't connect`)
)

// rawName keeps the IMAP name of "[raw] = [readable]".
func rawName(s string) string {
	raw, _, _ := strings.Cut(s, "] = [")
	return raw
}

// serverAnswer leaves out what the sender of a message wrote: the subject comes
// before the answer of the destination. The side is empty for another error.
func serverAnswer(l string) (side, answer string) {
	if !strings.HasPrefix(l, "- msg ") {
		return "", l
	}
	if strings.Contains(l, " could not append (") {
		if m := appendRE.FindStringSubmatch(l); m != nil {
			return "dest", m[1]
		}
		return "dest", ""
	}
	if m := fetchRE.FindStringSubmatch(l); m != nil {
		return "source", m[1]
	}
	return "", l
}

func num(s string) int64 { n, _ := strconv.ParseInt(s, 10, 64); return n }

// Line updates the state and reports whether something visible changed.
func (p *Parser) Line(l string) bool {
	l = strings.TrimRight(l, "\r\n")
	changed := false
	if m := etaRE.FindStringSubmatch(l); m != nil {
		p.Left, p.Total = num(m[1]), num(m[2])
		p.Known = p.Total > 0 && p.Left >= 0
		changed = true
	}
	if m := msgRE.FindStringSubmatch(l); m != nil {
		p.Copied++
		p.CopiedBytes += num(m[1])
		p.CopiedIn[p.Folder]++
		return true
	}
	if changed {
		return true
	}
	if m := folderRE.FindStringSubmatch(l); m != nil {
		p.FolderNum, p.FolderCnt, p.Folder = int(num(m[1])), int(num(m[2])), rawName(m[3])
		p.To[p.Folder] = rawName(m[4])
		return true
	}
	if m := sizeRE.FindStringSubmatch(l); m != nil {
		sizes := p.Source
		if m[1] == "Host2" {
			sizes = p.Dest
		}
		sizes[rawName(m[2])] = FolderSize{Messages: num(m[4]), Bytes: num(m[3])}
		return false
	}
	if m := totalRE.FindStringSubmatch(l); m != nil {
		if m[1] == "Total size" {
			p.SourceBytes = num(m[2])
		} else {
			p.SourceMessages = num(m[2])
		}
		return true
	}
	if p.AuthLost == "" && strings.HasPrefix(l, "- msg ") {
		if side, answer := serverAnswer(l); side != "" && refusedRE.MatchString(answer) {
			p.AuthLost = side
			return true
		}
	}
	if m := errRE.FindStringSubmatch(l); m != nil {
		if _, answer := serverAnswer(m[1]); networkRE.MatchString(answer) {
			p.NetworkErrors++
		}
		if len(p.ErrorLines) < 100 {
			p.ErrorLines = append(p.ErrorLines, m[1][:min(len(m[1]), 2000)])
		}
		return false
	}
	if strings.HasPrefix(l, "Maximum bytes transferred reached") {
		p.LimitReached = true
		return true
	}
	if strings.HasPrefix(l, "Maximum number of errors ") {
		p.TooManyErrors = true
		return true
	}
	if m := errsRE.FindStringSubmatch(l); m != nil {
		p.Errors, p.Complete = num(m[1]), p.listing
		return true
	}
	if m := exitRE.FindStringSubmatch(l); m != nil {
		p.FinalCode, p.FinalCodeKnown = int(num(m[1])), true
		return true
	}
	if l == "++++ Statistics" {
		p.listing = true
		return false
	}
	if !p.listing {
		return false
	}
	if m := statRE.FindStringSubmatch(l); m != nil {
		dst := map[string]*int64{
			"Messages transferred":                   &p.Transferred,
			"Messages skipped":                       &p.Skipped,
			"Messages found duplicate on host1":      &p.SourceDups,
			"Messages found crossduplicate on host2": &p.CrossDups,
			"Messages void (noheader) on host1":      &p.NoHeader,
			"Messages found in host1 not in host2":   &p.MissingOnDest,
		}[m[1]]
		if dst != nil {
			*dst = num(m[2])
		}
	}
	return false
}
