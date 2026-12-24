package engine

import (
	"bytes"
	"context"
	"fmt"
	"os/exec"
	"strings"
)

func docker(ctx context.Context, args ...string) (string, error) {
	var out, errb bytes.Buffer
	c := exec.CommandContext(ctx, "docker", args...)
	c.Stdout, c.Stderr = &out, &errb
	if err := c.Run(); err != nil {
		return "", fmt.Errorf("docker %s: %w: %s", args[0], err, strings.TrimSpace(errb.String()))
	}
	return strings.TrimSpace(out.String()), nil
}

// hardening applies to every container the runner starts.
func hardening(mem, cpus string) []string {
	return []string{"--read-only", "--cap-drop=ALL", "--security-opt=no-new-privileges",
		"--user=65534:65534", "--pids-limit=64", "--memory=" + mem, "--memory-swap=" + mem,
		"--cpus=" + cpus, "--log-driver=none", "--restart=no"}
}
