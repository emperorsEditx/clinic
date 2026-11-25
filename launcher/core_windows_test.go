package main

import (
	"os/exec"
	"strings"
	"testing"
	"time"
	"unsafe"
)

// Windows checks these sizes; a wrong one makes the call fail at run time only.
func TestStructSizes(t *testing.T) {
	for _, c := range []struct {
		name      string
		got, want uintptr
	}{
		{"JOBOBJECT_EXTENDED_LIMIT_INFORMATION", unsafe.Sizeof(jobLimits{}), 144},
		{"NOTIFYICONDATAW", unsafe.Sizeof(notifyIconData{}), 976},
		{"WNDCLASSEXW", unsafe.Sizeof(wndClassEx{}), 80},
	} {
		if c.got != c.want {
			t.Errorf("%s is %d bytes, want %d", c.name, c.got, c.want)
		}
	}
}

func TestCopyTextTruncatesAndEndsWithZero(t *testing.T) {
	dst := make([]uint16, 8)
	copyText(dst, strings.Repeat("x", 50))
	if dst[7] != 0 || dst[6] != 'x' {
		t.Errorf("%v", dst)
	}
}

func TestProcEndsAndIsKilled(t *testing.T) {
	p, err := startProc(exec.Command("cmd", "/c", "exit 0"))
	if err != nil {
		t.Fatal(err)
	}
	if !p.wait(20 * time.Second) {
		t.Fatal("a process that exits is not noticed")
	}

	p, err = startProc(exec.Command("ping", "-n", "60", "127.0.0.1"))
	if err != nil {
		t.Fatal(err)
	}
	if p.wait(200 * time.Millisecond) {
		t.Fatal("ping ended by itself")
	}
	p.kill()
	if !p.wait(20 * time.Second) {
		t.Fatal("kill did not end the process")
	}
}
