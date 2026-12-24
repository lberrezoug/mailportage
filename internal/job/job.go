// Package job holds the types exchanged between the runner and the job container.
package job

// Dir is the only writable place of the job container (memory, never disk).
const Dir = "/run/job"

const (
	SourcePassFile = Dir + "/p1"
	DestPassFile   = Dir + "/p2"
	CAFile         = Dir + "/ca.pem"
	TmpDir         = Dir + "/tmp"
)

type Side struct {
	Host     string `json:"host"`
	Port     int    `json:"port"` // relay port, not the public one
	StartTLS bool   `json:"starttls,omitempty"`
	User     string `json:"user"`
	PassFile string `json:"pass_file"`
	CAFile   string `json:"ca_file,omitempty"`
	Insecure bool   `json:"insecure,omitempty"`
	// OAuth: the file holds an access token that is renewed during the copy.
	OAuth bool `json:"oauth,omitempty"`
}

// Payload is sent on the standard input of the job container, so that nothing
// sensitive appears in "docker inspect", the environment or the process list.
// Later payloads on the same stream only replace files: renewed tokens.
type Payload struct {
	Files   map[string][]byte `json:"files"`
	Argv    []string          `json:"argv,omitempty"`
	Inspect []Side            `json:"inspect,omitempty"`
}

type Folder struct {
	Name  string   `json:"name"` // raw IMAP name (modified UTF-7)
	Sep   string   `json:"sep"`
	Attrs []string `json:"attrs"`
	// Messages is 0 when the server does not tell.
	Messages int64 `json:"messages,omitempty"`
}

type SideReport struct {
	OK        bool     `json:"ok"`
	Reason    string   `json:"reason,omitempty"` // connect, tls, auth, protocol
	Detail    string   `json:"detail,omitempty"`
	Folders   []Folder `json:"folders,omitempty"`
	QuotaUsed int64    `json:"quota_used_kb,omitempty"`
	QuotaMax  int64    `json:"quota_max_kb,omitempty"`
}
