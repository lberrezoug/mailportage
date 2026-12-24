package folders

import (
	"encoding/json"
	"reflect"
	"strings"
	"testing"

	"mailportage/internal/job"
)

func f(name string, attrs ...string) job.Folder {
	return job.Folder{Name: name, Sep: "/", Attrs: attrs}
}

var smarter = []job.Folder{f("INBOX", `\INBOX`), f("Deleted Items", `\Trash`), f("Sent Items", `\Sent`),
	f("Junk E-Mail", `\Junk`), f("Drafts", `\Drafts`)}

func TestFrenchGmail(t *testing.T) {
	src := []job.Folder{f("INBOX"), f("[Gmail]", `\Noselect`), f("[Gmail]/Tous les messages", `\All`),
		f("[Gmail]/Messages envoy&AOk-s", `\Sent`), f("[Gmail]/Corbeille", `\Trash`), f("[Gmail]/Spam", `\Junk`),
		f("[Gmail]/Suivis", `\Flagged`), f("[Gmail]/Important", `\Important`), f("Clients/ACME")}
	p := Build(src, smarter, Options{Google: true})
	if want := []string{"INBOX", "[Gmail]/Tous les messages", "[Gmail]/Messages envoy&AOk-s", "Clients/ACME"}; !reflect.DeepEqual(p.Folders, want) {
		t.Errorf("folders %q", p.Folders)
	}
	if !reflect.DeepEqual(p.Last, []string{"[Gmail]/Tous les messages"}) || !p.Labels {
		t.Errorf("last %q labels %v", p.Last, p.Labels)
	}
	if want := [][2]string{{"[Gmail]/Tous les messages", "Archives"}, {"[Gmail]/Messages envoy&AOk-s", "Sent Items"}}; !reflect.DeepEqual(p.Map, want) {
		t.Errorf("map %q", p.Map)
	}
	if len(p.Skipped) != 4 || len(p.Warnings) != 0 {
		t.Errorf("skipped %v warnings %v", p.Skipped, p.Warnings)
	}
}

func TestGmailWithoutAllMailWarns(t *testing.T) {
	if p := Build([]job.Folder{f("INBOX")}, nil, Options{Google: true}); !reflect.DeepEqual(p.Warnings, []string{"all_mail_hidden"}) {
		t.Fatal(p.Warnings)
	}
}

func TestGmailFolderLimitIsNoticed(t *testing.T) {
	src := []job.Folder{f("INBOX"), f("All", `\All`)}
	src[1].Messages = 2000
	if p := Build(src, nil, Options{Google: true}); !reflect.DeepEqual(p.Warnings, []string{"gmail_folder_limit"}) {
		t.Fatal(p.Warnings)
	}
	src[1].Messages = 2001
	if p := Build(src, nil, Options{Google: true}); p.Warnings != nil {
		t.Fatal(p.Warnings)
	}
}

func TestGenericKeepsFlaggedAndOptionalFolders(t *testing.T) {
	src := []job.Folder{f("INBOX"), f("Starred", `\Flagged`), f("Junk", `\Junk`), f("Trash", `\Trash`), f("bad\nname")}
	p := Build(src, smarter, Options{IncludeJunk: true, IncludeBin: true})
	if !reflect.DeepEqual(p.Folders, []string{"INBOX", "Starred", "Junk", "Trash"}) || p.Labels {
		t.Fatalf("%+v", p)
	}
}

func TestControlCharactersStayOut(t *testing.T) {
	p := Build([]job.Folder{f("Sent", `\Sent`), f("a\x00b")}, []job.Folder{f("Se\x00nt", `\Sent`)}, Options{})
	b, _ := json.Marshal(p)
	if strings.Contains(string(b), `\u0000`) || len(p.Map) != 0 || len(p.Skipped) != 1 || p.Skipped[0].Name != "a?b" {
		t.Errorf("%s", b)
	}
}
