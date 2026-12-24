// Command jobinit is the first process of a job container. It receives the
// secrets on standard input, keeps them in memory (tmpfs) and removes them at
// the end. It stays the parent of imapsync: as process 1, imapsync could not
// stop itself on SIGTERM.
package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"strings"
	"sync/atomic"
	"syscall"
	"time"

	"mailportage/internal/imapc"
	"mailportage/internal/job"
)

func main() { os.Exit(run()) }

func fatal(err error) int {
	fmt.Fprintln(os.Stderr, "jobinit:", err)
	return 70
}

// write replaces each file in one step: a reader sees the old or the new one.
func write(files map[string][]byte) error {
	for f, data := range files {
		if filepath.Dir(f) != job.Dir {
			return errors.New("bad file path")
		}
		if strings.HasPrefix(filepath.Base(f), "p") {
			data = append(data, '\n')
		}
		if err := os.WriteFile(f+".new", data, 0o600); err != nil {
			return err
		}
		if err := os.Rename(f+".new", f); err != nil {
			return err
		}
	}
	return nil
}

func run() int {
	var p job.Payload
	in := json.NewDecoder(os.Stdin)
	if err := in.Decode(&p); err != nil {
		return fatal(errors.New("unreadable payload"))
	}
	if len(p.Inspect) > 0 {
		reports := make([]job.SideReport, len(p.Inspect))
		for i, s := range p.Inspect {
			if i > 0 && !reports[i-1].OK {
				// Only the first refusal is shown: do not try the next password for nothing.
				reports[i].Reason = "skipped"
				continue
			}
			reports[i] = imapc.Inspect(s, string(p.Files[s.PassFile]), p.Files[s.CAFile])
		}
		if err := json.NewEncoder(os.Stdout).Encode(reports); err != nil {
			return fatal(err)
		}
		return 0
	}
	defer func() {
		for f := range p.Files {
			os.Remove(f)
		}
	}()
	if err := os.MkdirAll(job.TmpDir, 0o700); err != nil {
		return fatal(err)
	}
	if err := write(p.Files); err != nil {
		return fatal(err)
	}
	go func() {
		for {
			var next job.Payload
			if in.Decode(&next) != nil {
				return
			}
			for f := range next.Files {
				if _, known := p.Files[f]; !known {
					delete(next.Files, f)
				}
			}
			if err := write(next.Files); err != nil {
				fatal(err)
			}
		}
	}()
	sig := make(chan os.Signal, 4)
	signal.Notify(sig, syscall.SIGTERM, syscall.SIGINT)
	cmd := exec.Command("/usr/bin/imapsync", p.Argv...)
	cmd.Dir = job.TmpDir
	cmd.Env = []string{"PATH=/usr/bin:/bin", "HOME=" + job.TmpDir, "LC_ALL=C.UTF-8"}
	cmd.Stdout, cmd.Stderr = os.Stdout, os.Stdout
	if err := cmd.Start(); err != nil {
		return fatal(err)
	}
	var stopping atomic.Bool
	go func() {
		<-sig
		stopping.Store(true)
		cmd.Process.Signal(syscall.SIGTERM)
		// imapsync prints its statistics, then can hang while saying goodbye to
		// the servers. Each message is added in one command: killing is safe.
		time.Sleep(8 * time.Second)
		cmd.Process.Kill()
	}()
	err := cmd.Wait()
	if stopping.Load() {
		return 128 + int(syscall.SIGTERM)
	}
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		if ws, ok := ee.Sys().(syscall.WaitStatus); ok && ws.Signaled() {
			return 128 + int(ws.Signal())
		}
		return ee.ExitCode()
	}
	if err != nil {
		return fatal(err)
	}
	return 0
}
