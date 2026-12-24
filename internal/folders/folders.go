// Package folders decides what to copy, in which order and where, from the
// folder attributes given by the servers. Translated names are never guessed.
package folders

import (
	"slices"
	"strings"

	"mailportage/internal/job"
)

type Options struct {
	Google      bool
	IncludeJunk bool
	IncludeBin  bool
	ArchiveName string // destination of messages that are only in "All mail"
}

type Skipped struct {
	Name   string `json:"name"`
	Reason string `json:"reason"`
}

type Plan struct {
	Folders  []string    `json:"folders"`
	Last     []string    `json:"last,omitempty"`
	Map      [][2]string `json:"map,omitempty"`
	Skipped  []Skipped   `json:"skipped,omitempty"`
	Warnings []string    `json:"warnings,omitempty"`
	// Labels is true when one message can be listed in several folders.
	Labels bool `json:"labels"`
}

func has(f job.Folder, attr string) bool {
	return slices.ContainsFunc(f.Attrs, func(a string) bool { return strings.EqualFold(a, attr) })
}

func find(in []job.Folder, attr string) (job.Folder, bool) {
	i := slices.IndexFunc(in, func(f job.Folder) bool { return has(f, attr) })
	if i < 0 {
		return job.Folder{}, false
	}
	return in[i], true
}

func control(r rune) bool { return r < 32 || r == 127 }

func Build(src, dst []job.Folder, o Options) Plan {
	dst = slices.DeleteFunc(slices.Clone(dst), func(f job.Folder) bool { return strings.ContainsFunc(f.Name, control) })
	if o.ArchiveName == "" {
		o.ArchiveName = "Archives"
	}
	var p Plan
	_, p.Labels = find(src, `\All`)
	if o.Google && !p.Labels {
		// "Show in IMAP" is off for All Mail: archived messages are invisible.
		p.Warnings = append(p.Warnings, "all_mail_hidden")
	}
	if o.Google {
		// Gmail can hide everything beyond a number of messages per folder.
		for _, f := range src {
			if slices.Contains([]int64{1000, 2000, 5000, 10000}, f.Messages) {
				p.Warnings = append(p.Warnings, "gmail_folder_limit")
				break
			}
		}
	}
	skip := func(f job.Folder, why string) { p.Skipped = append(p.Skipped, Skipped{f.Name, why}) }
	for _, f := range src {
		switch {
		case has(f, `\Noselect`), has(f, `\NonExistent`):
			continue
		case strings.ContainsFunc(f.Name, control):
			f.Name = strings.Map(func(r rune) rune {
				if control(r) {
					return '?'
				}
				return r
			}, f.Name)
			skip(f, "invalid_name")
			continue
		case has(f, `\Junk`) && !o.IncludeJunk:
			skip(f, "junk")
			continue
		case has(f, `\Trash`) && !o.IncludeBin:
			skip(f, "trash")
			continue
		case p.Labels && (has(f, `\Flagged`) || has(f, `\Important`)):
			skip(f, "view") // same messages as in \All, kept with their flag
			continue
		}
		p.Folders = append(p.Folders, f.Name)
		if has(f, `\All`) {
			p.Last = append(p.Last, f.Name)
			target := o.ArchiveName
			if d, ok := find(dst, `\Archive`); ok {
				target = d.Name
			}
			p.mapTo(f.Name, target)
			continue
		}
		for _, a := range []string{`\Sent`, `\Drafts`, `\Junk`, `\Trash`, `\Archive`} {
			if has(f, a) {
				if d, ok := find(dst, a); ok {
					p.mapTo(f.Name, d.Name)
				}
				break
			}
		}
	}
	return p
}

func (p *Plan) mapTo(from, to string) {
	if strings.Contains(from, "=") {
		p.Warnings = append(p.Warnings, "unmapped_folder")
		return
	}
	p.Map = append(p.Map, [2]string{from, to})
}
