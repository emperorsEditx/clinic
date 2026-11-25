package main

import (
	"errors"
	"syscall"
	"unsafe"
)

var (
	kernel32 = syscall.NewLazyDLL("kernel32.dll")
	user32   = syscall.NewLazyDLL("user32.dll")
	shell32  = syscall.NewLazyDLL("shell32.dll")
	gdi32    = syscall.NewLazyDLL("gdi32.dll")

	pAssignProcessToJobObject = kernel32.NewProc("AssignProcessToJobObject")
	pAttachConsole            = kernel32.NewProc("AttachConsole")
	pCreateEvent              = kernel32.NewProc("CreateEventW")
	pCreateJobObject          = kernel32.NewProc("CreateJobObjectW")
	pCreateMutex              = kernel32.NewProc("CreateMutexW")
	pFreeConsole              = kernel32.NewProc("FreeConsole")
	pGenerateConsoleCtrlEvent = kernel32.NewProc("GenerateConsoleCtrlEvent")
	pGetModuleHandle          = kernel32.NewProc("GetModuleHandleW")
	pIsProcessInJob           = kernel32.NewProc("IsProcessInJob")
	pOpenEvent                = kernel32.NewProc("OpenEventW")
	pQueryFullProcessImage    = kernel32.NewProc("QueryFullProcessImageNameW")
	pSetEvent                 = kernel32.NewProc("SetEvent")
	pSetInformationJobObject  = kernel32.NewProc("SetInformationJobObject")
	pTerminateJobObject       = kernel32.NewProc("TerminateJobObject")

	pAllowSetForegroundWindow = user32.NewProc("AllowSetForegroundWindow")
	pAppendMenu               = user32.NewProc("AppendMenuW")
	pCreatePopupMenu          = user32.NewProc("CreatePopupMenu")
	pCreateWindowEx           = user32.NewProc("CreateWindowExW")
	pDefWindowProc            = user32.NewProc("DefWindowProcW")
	pDestroyMenu              = user32.NewProc("DestroyMenu")
	pDestroyWindow            = user32.NewProc("DestroyWindow")
	pDispatchMessage          = user32.NewProc("DispatchMessageW")
	pEnumWindows              = user32.NewProc("EnumWindows")
	pGetCursorPos             = user32.NewProc("GetCursorPos")
	pGetMessage               = user32.NewProc("GetMessageW")
	pGetSystemMetrics         = user32.NewProc("GetSystemMetrics")
	pGetWindowThreadProcessID = user32.NewProc("GetWindowThreadProcessId")
	pIsIconic                 = user32.NewProc("IsIconic")
	pIsWindowVisible          = user32.NewProc("IsWindowVisible")
	pLoadIcon                 = user32.NewProc("LoadIconW")
	pMessageBox               = user32.NewProc("MessageBoxW")
	pPostMessage              = user32.NewProc("PostMessageW")
	pPostQuitMessage          = user32.NewProc("PostQuitMessage")
	pRegisterClassEx          = user32.NewProc("RegisterClassExW")
	pRegisterWindowMessage    = user32.NewProc("RegisterWindowMessageW")
	pSendMessage              = user32.NewProc("SendMessageW")
	pSetForegroundWindow      = user32.NewProc("SetForegroundWindow")
	pSetWindowText            = user32.NewProc("SetWindowTextW")
	pShowWindow               = user32.NewProc("ShowWindow")
	pTrackPopupMenu           = user32.NewProc("TrackPopupMenu")
	pTranslateMessage         = user32.NewProc("TranslateMessage")

	pShellExecute    = shell32.NewProc("ShellExecuteW")
	pShellNotifyIcon = shell32.NewProc("Shell_NotifyIconW")
	pGetStockObject  = gdi32.NewProc("GetStockObject")
)

const (
	errorAlreadyExists = syscall.Errno(183)

	mbOK          = 0x0
	mbYesNo       = 0x4
	mbIconError   = 0x10
	mbIconWarning = 0x30
	mbSetFront    = 0x10000
	idYes         = 6

	swShowNormal = 1
	swRestore    = 9
	wmClose      = 0x0010
)

// wide converts text for a Win32 call; text with a NUL inside becomes empty.
func wide(s string) *uint16 {
	p, err := syscall.UTF16PtrFromString(s)
	if err != nil {
		p, _ = syscall.UTF16PtrFromString("")
	}
	return p
}

func messageBox(text string, flags uintptr) int {
	r, _, _ := pMessageBox.Call(0, uintptr(unsafe.Pointer(wide(text))), uintptr(unsafe.Pointer(wide(appTitle))),
		flags|mbSetFront)
	return int(r)
}

// shellOpen opens a folder, file or URL the way Explorer would.
func shellOpen(target string) error {
	r, _, _ := pShellExecute.Call(0, uintptr(unsafe.Pointer(wide("open"))), uintptr(unsafe.Pointer(wide(target))),
		0, 0, swShowNormal)
	if r <= 32 {
		return syscall.Errno(r)
	}
	return nil
}

func regString(root syscall.Handle, key string) (string, error) {
	var h syscall.Handle
	if err := syscall.RegOpenKeyEx(root, wide(key), 0, syscall.KEY_READ, &h); err != nil {
		return "", err
	}
	defer syscall.RegCloseKey(h)
	var buf [1024]uint16
	var typ uint32
	size := uint32(len(buf) * 2)
	if err := syscall.RegQueryValueEx(h, nil, nil, &typ, (*byte)(unsafe.Pointer(&buf[0])), &size); err != nil {
		return "", err
	}
	if typ != syscall.REG_SZ {
		return "", errors.New("unexpected registry type")
	}
	return syscall.UTF16ToString(buf[:size/2]), nil
}
