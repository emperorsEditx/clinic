package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"syscall"
	"time"
	"unsafe"
)

const (
	createNewProcessGroup = 0x00000200
	createNoWindow        = 0x08000000

	processTerminate    = 0x0001
	processSetQuota     = 0x0100
	processQueryLimited = 0x1000
	processSynchronize  = 0x00100000

	jobExtendedLimitInformation = 9
	jobKillOnClose              = 0x2000
	ctrlBreakEvent              = 1
)

type jobLimits struct {
	perProcessUserTime, perJobUserTime int64
	limitFlags                         uint32
	minWorkingSet, maxWorkingSet       uintptr
	activeProcessLimit                 uint32
	affinity                           uintptr
	priorityClass, schedulingClass     uint32
	ioCounters                         [6]uint64
	processMemory, jobMemory           uintptr
	peakProcessMemory, peakJobMemory   uintptr
}

// newJob returns a job whose processes die with its last handle, so a crash of the launcher leaves none.
func newJob() (syscall.Handle, error) {
	h, _, err := pCreateJobObject.Call(0, 0)
	if h == 0 {
		return 0, err
	}
	limits := jobLimits{limitFlags: jobKillOnClose}
	r, _, err := pSetInformationJobObject.Call(h, jobExtendedLimitInformation,
		uintptr(unsafe.Pointer(&limits)), unsafe.Sizeof(limits))
	if r == 0 {
		syscall.CloseHandle(syscall.Handle(h))
		return 0, err
	}
	return syscall.Handle(h), nil
}

func assignToJob(job syscall.Handle, pid int) error {
	p, err := syscall.OpenProcess(processTerminate|processSetQuota, false, uint32(pid))
	if err != nil {
		return err
	}
	defer syscall.CloseHandle(p)
	if r, _, err := pAssignProcessToJobObject.Call(uintptr(job), uintptr(p)); r == 0 {
		return err
	}
	return nil
}

// proc is a hidden console child in its own process group and kill-on-close job.
type proc struct {
	cmd      *exec.Cmd
	finished chan struct{}
	err      error // valid once finished is closed

	mu  sync.Mutex
	job syscall.Handle
}

func startProc(cmd *exec.Cmd) (*proc, error) {
	job, err := newJob()
	if err != nil {
		return nil, err
	}
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: createNewProcessGroup | createNoWindow}
	cmd.WaitDelay = 5 * time.Second
	if err := cmd.Start(); err != nil {
		syscall.CloseHandle(job)
		return nil, err
	}
	// A child that already ended cannot be assigned; Wait reports its result either way.
	assignErr := assignToJob(job, cmd.Process.Pid)
	p := &proc{cmd: cmd, job: job, finished: make(chan struct{})}
	go func() {
		p.err = cmd.Wait()
		p.closeJob()
		close(p.finished)
	}()
	if assignErr != nil {
		select {
		case <-p.finished:
		case <-time.After(2 * time.Second):
			cmd.Process.Kill()
			return nil, assignErr
		}
	}
	return p, nil
}

func (p *proc) closeJob() {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.job != 0 {
		syscall.CloseHandle(p.job)
		p.job = 0
	}
}

func (p *proc) done() <-chan struct{} { return p.finished }

func (p *proc) kill() {
	p.mu.Lock()
	if p.job != 0 {
		pTerminateJobObject.Call(uintptr(p.job), 1)
	}
	p.mu.Unlock()
	<-p.finished
}

func (p *proc) wait(limit time.Duration) bool {
	select {
	case <-p.finished:
		return true
	case <-time.After(limit):
		return false
	}
}

// stop asks politely with Ctrl+Break (Caddy finishes open requests) and then kills.
func (p *proc) stop(grace time.Duration) {
	if grace > 0 {
		sendCtrlBreak(p.cmd.Process.Pid)
		if p.wait(grace) {
			return
		}
	}
	p.kill()
}

var consoleMu sync.Mutex

// A process can be attached to only one console, hence the lock. The event goes to the child's process
// group only, which the launcher is not part of.
func sendCtrlBreak(pid int) {
	consoleMu.Lock()
	defer consoleMu.Unlock()
	if r, _, _ := pAttachConsole.Call(uintptr(pid)); r == 0 {
		return
	}
	pGenerateConsoleCtrlEvent.Call(ctrlBreakEvent, uintptr(pid))
	pFreeConsole.Call()
}

func processImage(h syscall.Handle) string {
	var buf [1024]uint16
	n := uint32(len(buf))
	r, _, _ := pQueryFullProcessImage.Call(uintptr(h), 0, uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&n)))
	if r == 0 {
		return ""
	}
	return syscall.UTF16ToString(buf[:n])
}

// sweepOrphans ends PHP/FrankenPHP processes a crashed launcher left behind. Only programs inside our own
// app folder match; another PHP on the PC is never touched.
func sweepOrphans(appRoot string) (killed int, err error) {
	snap, err := syscall.CreateToolhelp32Snapshot(syscall.TH32CS_SNAPPROCESS, 0)
	if err != nil {
		return 0, err
	}
	defer syscall.CloseHandle(snap)
	prefix := strings.ToLower(appRoot + string(filepath.Separator))
	var entry syscall.ProcessEntry32
	entry.Size = uint32(unsafe.Sizeof(entry))
	for err = syscall.Process32First(snap, &entry); err == nil; err = syscall.Process32Next(snap, &entry) {
		switch strings.ToLower(syscall.UTF16ToString(entry.ExeFile[:])) {
		case "php.exe", "frankenphp.exe":
		default:
			continue
		}
		h, openErr := syscall.OpenProcess(processQueryLimited|processTerminate|processSynchronize, false, entry.ProcessID)
		if openErr != nil {
			continue
		}
		if strings.HasPrefix(strings.ToLower(processImage(h)), prefix) && syscall.TerminateProcess(h, 1) == nil {
			syscall.WaitForSingleObject(h, 5000)
			killed++
		}
		syscall.CloseHandle(h)
	}
	if errors.Is(err, syscall.ERROR_NO_MORE_FILES) {
		err = nil
	}
	return killed, err
}

func findEdge() string {
	const key = `SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\msedge.exe`
	var candidates []string
	for _, root := range []syscall.Handle{syscall.HKEY_LOCAL_MACHINE, syscall.HKEY_CURRENT_USER} {
		if path, err := regString(root, key); err == nil {
			candidates = append(candidates, strings.Trim(path, `"`))
		}
	}
	for _, name := range []string{"ProgramFiles(x86)", "ProgramFiles", "LOCALAPPDATA"} {
		if base := os.Getenv(name); base != "" {
			candidates = append(candidates, filepath.Join(base, `Microsoft\Edge\Application\msedge.exe`))
		}
	}
	for _, path := range candidates {
		if info, err := os.Stat(path); err == nil && info.Mode().IsRegular() {
			return path
		}
	}
	return ""
}

// edgeWindow opens the app window. One job covers every window so Exit can close exactly those.
type edgeWindow struct {
	mu  sync.Mutex
	job syscall.Handle
}

func (e *edgeWindow) open(url, profile string) error {
	path := findEdge()
	if path == "" {
		return shellOpen(url)
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.job == 0 {
		job, err := newJob()
		if err != nil {
			return err
		}
		e.job = job
	}
	cmd := exec.Command(path, "--app="+url, "--user-data-dir="+profile, "--no-first-run", "--no-default-browser-check")
	if err := cmd.Start(); err != nil {
		return shellOpen(url)
	}
	// When the profile is already open, this process only passes the URL on and ends at once.
	assignToJob(e.job, cmd.Process.Pid)
	go cmd.Wait()
	return nil
}

func (e *edgeWindow) close(grace time.Duration) {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.job == 0 {
		return
	}
	for deadline := time.Now().Add(grace); time.Now().Before(deadline); time.Sleep(100 * time.Millisecond) {
		if count, _ := e.eachWindow(true); count == 0 {
			break
		}
	}
	syscall.CloseHandle(e.job)
	e.job = 0
}

// One callback for the life of the process: Go never frees callbacks.
var (
	enumJob   syscall.Handle
	enumCount int
	enumFirst uintptr // topmost window found
	enumClose bool
	enumProc  = sync.OnceValue(func() uintptr {
		return syscall.NewCallback(func(hwnd, _ uintptr) uintptr {
			if visible, _, _ := pIsWindowVisible.Call(hwnd); visible == 0 {
				return 1
			}
			var pid uint32
			pGetWindowThreadProcessID.Call(hwnd, uintptr(unsafe.Pointer(&pid)))
			h, err := syscall.OpenProcess(processQueryLimited, false, pid)
			if err != nil {
				return 1
			}
			defer syscall.CloseHandle(h)
			var in int32
			if r, _, _ := pIsProcessInJob.Call(uintptr(h), uintptr(enumJob), uintptr(unsafe.Pointer(&in))); r != 0 && in != 0 {
				enumCount++
				if enumFirst == 0 {
					enumFirst = hwnd
				}
				if enumClose {
					pPostMessage.Call(hwnd, wmClose, 0, 0)
				}
			}
			return 1
		})
	})
)

// eachWindow counts our open windows and may ask them to close. It is called with e.mu held, which also guards
// the enum variables (there is one edgeWindow).
func (e *edgeWindow) eachWindow(closeThem bool) (count int, first uintptr) {
	enumJob, enumCount, enumFirst, enumClose = e.job, 0, 0, closeThem
	pEnumWindows.Call(enumProc(), 0)
	return enumCount, enumFirst
}

// focus brings an already open window to the front instead of opening another one.
func (e *edgeWindow) focus() bool {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.job == 0 {
		return false
	}
	_, hwnd := e.eachWindow(false)
	if hwnd == 0 {
		return false
	}
	if iconic, _, _ := pIsIconic.Call(hwnd); iconic != 0 {
		pShowWindow.Call(hwnd, swRestore)
	}
	pSetForegroundWindow.Call(hwnd)
	return true
}
