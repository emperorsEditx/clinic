package main

import (
	"errors"
	"runtime"
	"sync/atomic"
	"syscall"
	"unsafe"
)

type command int

const (
	cmdOpen command = iota + 1
	cmdBackup
	cmdFolder
	cmdLogs
	cmdExit
	cmdShutdownRequest // Exit button inside the app
)

const (
	wmDestroy         = 0x0002
	wmSetFont         = 0x0030
	wmQueryEndSession = 0x0011
	wmEndSession      = 0x0016
	wmNull            = 0x0000
	wmContextMenu     = 0x007B
	wmLButtonDblClk   = 0x0203
	wmRButtonUp       = 0x0205
	wmTray            = 0x8000 + 1
	wmHideSplash      = 0x8000 + 2
	wmQuitTray        = 0x8000 + 3

	nimAdd     = 0
	nimModify  = 1
	nimDelete  = 2
	nifMessage = 0x1
	nifIcon    = 0x2
	nifTip     = 0x4
	nifInfo    = 0x10

	wsPopup         = 0x80000000
	wsVisible       = 0x10000000
	wsBorder        = 0x00800000
	ssCenter        = 0x1
	ssCenterImage   = 0x200
	wsExTopmost     = 0x8
	wsExToolWindow  = 0x80
	defaultGUIFont  = 17
	smCXScreen      = 0
	smCYScreen      = 1
	mfString        = 0x0
	mfSeparator     = 0x800
	tpmReturnCmd    = 0x100
	tpmRightButton  = 0x2
	idiApplication  = 32512
	appIconResource = 1
)

type wndClassEx struct {
	size, style                        uint32
	wndProc                            uintptr
	clsExtra, wndExtra                 int32
	instance, icon, cursor, background uintptr
	menuName, className                *uint16
	iconSm                             uintptr
}

type winMsg struct {
	hwnd           uintptr
	message        uint32
	wParam, lParam uintptr
	time           uint32
	x, y           int32
	private        uint32
}

type notifyIconData struct {
	size             uint32
	hwnd             uintptr
	id, flags        uint32
	callbackMessage  uint32
	icon             uintptr
	tip              [128]uint16
	state, stateMask uint32
	info             [256]uint16
	version          uint32
	infoTitle        [64]uint16
	infoFlags        uint32
	guid             [16]byte
	balloonIcon      uintptr
}

// tray owns the notification icon, its menu and the start-up splash. All its windows live on one thread.
type tray struct {
	commands       chan command
	onEndSession   func()
	hwnd           uintptr
	splash         atomic.Uintptr
	icon           uintptr
	taskbarCreated uintptr
	closed         chan struct{}
}

// startTray returns once the icon is there.
func startTray(commands chan command, splashText string, onEndSession func()) (*tray, error) {
	t := &tray{commands: commands, onEndSession: onEndSession, closed: make(chan struct{})}
	ready := make(chan error, 1)
	go t.loop(splashText, ready)
	return t, <-ready
}

func (t *tray) loop(splashText string, ready chan<- error) {
	runtime.LockOSThread()
	defer close(t.closed)
	if err := t.create(splashText); err != nil {
		ready <- err
		return
	}
	ready <- nil
	var m winMsg
	for {
		r, _, _ := pGetMessage.Call(uintptr(unsafe.Pointer(&m)), 0, 0, 0)
		if int32(r) <= 0 {
			return
		}
		pTranslateMessage.Call(uintptr(unsafe.Pointer(&m)))
		pDispatchMessage.Call(uintptr(unsafe.Pointer(&m)))
	}
}

func (t *tray) create(splashText string) error {
	instance, _, _ := pGetModuleHandle.Call(0)
	if t.icon, _, _ = pLoadIcon.Call(instance, appIconResource); t.icon == 0 {
		t.icon, _, _ = pLoadIcon.Call(0, idiApplication)
	}
	t.taskbarCreated, _, _ = pRegisterWindowMessage.Call(uintptr(unsafe.Pointer(wide("TaskbarCreated"))))
	class := wide("ClinicMSLauncher")
	wc := wndClassEx{wndProc: syscall.NewCallback(t.wndProc), instance: instance, icon: t.icon, className: class}
	wc.size = uint32(unsafe.Sizeof(wc))
	if r, _, err := pRegisterClassEx.Call(uintptr(unsafe.Pointer(&wc))); r == 0 {
		return err
	}
	// A hidden top-level window (not message-only): those get the TaskbarCreated and end-session broadcasts.
	hwnd, _, err := pCreateWindowEx.Call(0, uintptr(unsafe.Pointer(class)), uintptr(unsafe.Pointer(wide(appTitle))),
		0, 0, 0, 0, 0, 0, 0, instance, 0)
	if hwnd == 0 {
		return err
	}
	t.hwnd = hwnd
	const width, height = 380, 90
	sx, _, _ := pGetSystemMetrics.Call(smCXScreen)
	sy, _, _ := pGetSystemMetrics.Call(smCYScreen)
	splash, _, _ := pCreateWindowEx.Call(wsExTopmost|wsExToolWindow, uintptr(unsafe.Pointer(wide("STATIC"))),
		uintptr(unsafe.Pointer(wide(splashText))), wsPopup|wsVisible|wsBorder|ssCenter|ssCenterImage,
		(sx-width)/2, (sy-height)/2, width, height, hwnd, 0, instance, 0)
	if splash != 0 {
		font, _, _ := pGetStockObject.Call(defaultGUIFont)
		pSendMessage.Call(splash, wmSetFont, font, 1)
		t.splash.Store(splash)
	}
	t.addIcon() // may fail while Explorer is still starting; TaskbarCreated adds it then
	return nil
}

func (t *tray) data(flags uint32) notifyIconData {
	d := notifyIconData{hwnd: t.hwnd, id: 1, flags: flags, callbackMessage: wmTray, icon: t.icon}
	d.size = uint32(unsafe.Sizeof(d))
	copyText(d.tip[:], appTitle)
	return d
}

func copyText(dst []uint16, text string) {
	src, err := syscall.UTF16FromString(text)
	if err != nil {
		return
	}
	n := copy(dst, src)
	dst[min(n, len(dst)-1)] = 0
}

func (t *tray) addIcon() {
	d := t.data(nifMessage | nifIcon | nifTip)
	pShellNotifyIcon.Call(nimAdd, uintptr(unsafe.Pointer(&d)))
}

// balloon shows a short notification next to the clock.
func (t *tray) balloon(text string) {
	d := t.data(nifInfo)
	copyText(d.info[:], text)
	copyText(d.infoTitle[:], appTitle)
	pShellNotifyIcon.Call(nimModify, uintptr(unsafe.Pointer(&d)))
}

func (t *tray) setSplash(text string) {
	if splash := t.splash.Load(); splash != 0 {
		pSetWindowText.Call(splash, uintptr(unsafe.Pointer(wide(text))))
	}
}

func (t *tray) hideSplash() { pPostMessage.Call(t.hwnd, wmHideSplash, 0, 0) }

func (t *tray) close() {
	pPostMessage.Call(t.hwnd, wmQuitTray, 0, 0)
	<-t.closed
}

// send never blocks the window thread; a full queue means the user clicked faster than work finishes.
func (t *tray) send(c command) {
	select {
	case t.commands <- c:
	default:
	}
}

func (t *tray) wndProc(hwnd, msg, wParam, lParam uintptr) uintptr {
	switch msg {
	case wmTray:
		switch lParam & 0xFFFF {
		case wmLButtonDblClk:
			t.send(cmdOpen)
		case wmRButtonUp, wmContextMenu:
			t.menu()
		}
		return 0
	case wmHideSplash:
		if splash := t.splash.Swap(0); splash != 0 {
			pDestroyWindow.Call(splash)
		}
		return 0
	case wmQuitTray:
		pDestroyWindow.Call(hwnd)
		return 0
	case wmDestroy:
		d := t.data(0)
		pShellNotifyIcon.Call(nimDelete, uintptr(unsafe.Pointer(&d)))
		pPostQuitMessage.Call(0)
		return 0
	case wmQueryEndSession:
		return 1
	case wmEndSession:
		if wParam != 0 {
			t.onEndSession()
		}
		return 0
	}
	if t.taskbarCreated != 0 && msg == t.taskbarCreated {
		t.addIcon()
		return 0
	}
	r, _, _ := pDefWindowProc.Call(hwnd, msg, wParam, lParam)
	return r
}

func (t *tray) menu() {
	menu, _, _ := pCreatePopupMenu.Call()
	if menu == 0 {
		return
	}
	defer pDestroyMenu.Call(menu)
	add := func(c command, text string) {
		pAppendMenu.Call(menu, mfString, uintptr(c), uintptr(unsafe.Pointer(wide(text))))
	}
	add(cmdOpen, "Open")
	add(cmdBackup, "Back up now")
	add(cmdFolder, "Open backup folder")
	add(cmdLogs, "Logs")
	pAppendMenu.Call(menu, mfSeparator, 0, 0)
	add(cmdExit, "Exit")
	var pt struct{ x, y int32 }
	pGetCursorPos.Call(uintptr(unsafe.Pointer(&pt)))
	// Both calls around TrackPopupMenu make the menu close when the user clicks elsewhere.
	pSetForegroundWindow.Call(t.hwnd)
	choice, _, _ := pTrackPopupMenu.Call(menu, tpmReturnCmd|tpmRightButton, uintptr(pt.x), uintptr(pt.y), 0, t.hwnd, 0)
	pPostMessage.Call(t.hwnd, wmNull, 0, 0)
	if choice != 0 {
		t.send(command(choice))
	}
}

var errAlreadyRunning = errors.New("already running")

// instance is the single-instance guard: a named mutex held for our lifetime, and an event that a second
// launch sets to ask for the window.
type instance struct{ mutex, event syscall.Handle }

const (
	mutexName       = `Local\ClinicMS.Launcher`
	eventName       = `Local\ClinicMS.Launcher.Open`
	eventModifyStat = 0x0002
)

// acquire returns errAlreadyRunning after it has asked the running copy to open its window.
func acquire() (*instance, error) {
	mutex, _, err := pCreateMutex.Call(0, 0, uintptr(unsafe.Pointer(wide(mutexName))))
	if mutex == 0 {
		return nil, err
	}
	if err == errorAlreadyExists {
		syscall.CloseHandle(syscall.Handle(mutex))
		event, _, err := pOpenEvent.Call(eventModifyStat, 0, uintptr(unsafe.Pointer(wide(eventName))))
		if event == 0 {
			return nil, err // starting up or shutting down: the caller tries again
		}
		pAllowSetForegroundWindow.Call(uintptr(0xFFFFFFFF)) // ASFW_ANY: let it come to the front
		pSetEvent.Call(event)
		syscall.CloseHandle(syscall.Handle(event))
		return nil, errAlreadyRunning
	}
	event, _, err := pCreateEvent.Call(0, 0, 0, uintptr(unsafe.Pointer(wide(eventName))))
	if event == 0 {
		syscall.CloseHandle(syscall.Handle(mutex))
		return nil, err
	}
	return &instance{syscall.Handle(mutex), syscall.Handle(event)}, nil
}

// watch forwards requests from later launches until stopped. It closes the event so that a launch during
// shutdown waits for us to finish instead of asking a closing app for a window.
func (i *instance) watch(commands chan<- command, stop <-chan struct{}) {
	defer syscall.CloseHandle(i.event)
	for {
		event, err := syscall.WaitForSingleObject(i.event, 500)
		select {
		case <-stop:
			return
		default:
		}
		if err != nil {
			return
		}
		if event == syscall.WAIT_OBJECT_0 {
			select {
			case commands <- cmdOpen:
			default:
			}
		}
	}
}
