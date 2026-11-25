package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"runtime/debug"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

const (
	serverStopGrace = 10 * time.Second
	queueStopGrace  = 8 * time.Second
	artisanGrace    = 5 * time.Second
	backupLimit     = 10 * time.Minute
	scheduleLimit   = 10 * time.Minute
	healthLimit     = 90 * time.Second
	maxEarlyExits   = 4
)

var (
	errCancelled    = errors.New("cancelled")
	errStillRunning = errors.New("another copy is still starting or closing; please try again in a minute")
)

// app is the whole running launcher.
type app struct {
	l        layout
	log      *logFile
	tray     *tray
	edge     edgeWindow
	repair   bool
	port     int
	token    string
	env      []string // set once before the server, queue and scheduler start
	commands chan command

	ctx    context.Context // ends when the launcher is closing
	cancel context.CancelFunc
	quick  atomic.Bool // Windows is shutting down: do not wait for anything

	backupMu sync.Mutex

	mu       sync.Mutex
	stopping bool
	tasks    []*task
}

// task is a background loop that returns soon after its context ends.
type task struct {
	cancel context.CancelFunc
	done   chan struct{}
}

func main() { os.Exit(run(os.Args[1:])) }

func run(args []string) int {
	a := &app{commands: make(chan command, 16)}
	a.ctx, a.cancel = context.WithCancel(context.Background())
	for _, arg := range args {
		a.repair = a.repair || arg == "--repair"
	}

	var err error
	if a.l, err = newLayout(os.Getenv("LOCALAPPDATA"), version, payloadHash); err == nil {
		// Process paths are reported without links, so compare against the real folder (see sweepOrphans).
		if real, linkErr := filepath.EvalSymlinks(os.Getenv("LOCALAPPDATA")); linkErr == nil {
			a.l, err = newLayout(real, version, payloadHash)
		}
	}
	if err == nil {
		err = a.l.prepareData()
	}
	if err == nil {
		a.log, err = openLog(filepath.Join(a.l.logs, "launcher.log"))
	}
	if err != nil {
		messageBox("The clinic could not start.\n\n"+err.Error(), mbOK|mbIconError)
		return 1
	}
	a.keepCrashReport()

	inst, err := waitForInstance(15 * time.Second)
	if errors.Is(err, errAlreadyRunning) {
		return 0
	}
	if err != nil {
		a.log.printf("single instance check: %v", err)
		messageBox("The clinic could not start.\n\n"+errStillRunning.Error(), mbOK|mbIconError)
		return 1
	}
	a.log.printf("launcher %s starting", version)
	stopWatch := make(chan struct{})
	go inst.watch(a.commands, stopWatch)

	if a.tray, err = startTray(a.commands, "Starting…", a.endSession); err != nil {
		close(stopWatch)
		return a.fail(err)
	}
	err = a.loop()
	close(stopWatch)
	a.stopAll(false)
	a.tray.close()
	if err != nil {
		return a.fail(err)
	}
	a.log.printf("launcher closed")
	return 0
}

// A GUI program has no console, so a Go panic would otherwise leave no trace.
func (a *app) keepCrashReport() {
	f, err := os.OpenFile(filepath.Join(a.l.logs, "crash.log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o644)
	if err != nil {
		return
	}
	debug.SetCrashOutput(f, debug.CrashOptions{}) // keeps its own handle
	f.Close()
}

func waitForInstance(limit time.Duration) (*instance, error) {
	for deadline := time.Now().Add(limit); ; time.Sleep(250 * time.Millisecond) {
		inst, err := acquire()
		if err == nil || errors.Is(err, errAlreadyRunning) || time.Now().After(deadline) {
			return inst, err
		}
	}
}

func (a *app) fail(err error) int {
	a.log.printf("could not start: %v", err)
	messageBox(fmt.Sprintf("The clinic could not start.\n\n%v\n\nDetails are in:\n%s", err, a.l.logs), mbOK|mbIconError)
	return 1
}

// loop runs until the launcher should close. The error is a failed start.
func (a *app) loop() error {
	started := make(chan error, 1)
	go func() { started <- a.start() }()
	ready := false
	for {
		select {
		case err := <-started:
			if errors.Is(err, errCancelled) {
				return nil
			}
			if err != nil {
				return err
			}
			ready = true
			a.log.printf("started on port %d", a.port)
			go a.watchShutdownRequest()
			a.openWindow()
			a.tray.hideSplash()
		case c := <-a.commands:
			if c == cmdLogs {
				a.openFolder(a.l.logs)
				continue
			}
			if !ready {
				if c == cmdExit {
					// The current step, perhaps a database update, is always allowed to finish.
					a.tray.setSplash("Closing…")
					a.cancel()
				}
				continue
			}
			switch c {
			case cmdOpen:
				a.openWindow()
			case cmdBackup:
				go a.backupNow()
			case cmdFolder:
				go a.openBackupFolder()
			case cmdExit:
				if a.backupBeforeExit() {
					return nil
				}
			case cmdShutdownRequest:
				a.log.printf("exit requested from inside the app")
				return nil
			}
		}
	}
}

// start brings everything up; it returns errCancelled when the user chose Exit meanwhile.
func (a *app) start() error {
	began := time.Now()
	step := func(name string, f func() error) error {
		if a.ctx.Err() != nil {
			return errCancelled
		}
		at := time.Now()
		err := f()
		a.log.printf("%s: %d ms", name, time.Since(at).Milliseconds())
		return err
	}
	os.Remove(a.l.shutdown())

	if err := step("clean up after a crash", func() error {
		killed, err := sweepOrphans(a.l.appRoot)
		if killed > 0 || err != nil {
			a.log.printf("leftover processes ended: %d, error: %v", killed, err)
		}
		return nil
	}); err != nil {
		return err
	}
	if err := step("extract", a.extract); err != nil {
		return err
	}
	if err := step("configure", a.configure); err != nil {
		return err
	}
	a.tray.setSplash("Updating database…")
	if err := step("migrate", a.migrate); err != nil {
		return err
	}
	a.tray.setSplash("Starting…")
	var exits atomic.Int32
	if err := step("server", func() error {
		server, err := a.serverService(&exits)
		if err != nil {
			return err
		}
		a.startTask(server.run)
		return a.waitHealthy(&exits)
	}); err != nil {
		return err
	}
	if err := step("background work", func() error {
		queue, err := a.queueService()
		if err != nil {
			return err
		}
		a.startTask(queue.run)
		a.startTask(a.schedule)
		return nil
	}); err != nil {
		return err
	}
	a.log.printf("ready after %d ms", time.Since(began).Milliseconds())
	a.startTask(func(context.Context) {
		a.l.cleanOld(func(path string, err error) { a.log.printf("removed old program files %s: %v", path, err) })
	})
	return nil
}

func (a *app) extract() error {
	if !a.repair && extracted(a.l.versionDir, payloadHash) {
		return nil
	}
	a.tray.setSplash("Preparing the program, this happens only once…")
	zr, err := payloadReader()
	if err != nil {
		return err
	}
	if err := install(zr, a.l.versionDir, payloadHash); err != nil {
		return fmt.Errorf("the program files could not be unpacked: %w", err)
	}
	return nil
}

func (a *app) configure() error {
	var err error
	if a.port, err = pickPort(); err != nil {
		return err
	}
	if a.token, err = newToken(); err != nil {
		return err
	}
	ini, err := phpIni(a.l)
	if err != nil {
		return err
	}
	caddy, err := caddyConfig(a.l, a.port)
	if err != nil {
		return err
	}
	if err := os.WriteFile(filepath.Join(a.l.phpDir, "php.ini"), []byte(ini), 0o644); err != nil {
		return err
	}
	// The key does not exist before the very first artisan call, which creates it.
	a.env = childEnv(a.l, os.LookupEnv, a.port, a.token, "")
	return os.WriteFile(a.l.caddyfile(), []byte(caddy), 0o644)
}

func (a *app) migrate() error {
	// Background context: a database update is never interrupted.
	if out, err := a.artisan(context.Background(), 0, "migrate", "--force", "--no-interaction"); err != nil {
		a.log.printf("migrate failed: %v\r\n%s", err, out)
		return errors.New("the database could not be updated")
	}
	key, err := readAppKey(a.l.appKey())
	if err != nil {
		return fmt.Errorf("the security key could not be read: %w", err)
	}
	a.env = childEnv(a.l, os.LookupEnv, a.port, a.token, key)
	return nil
}

// spawn starts a hidden child in the app folder.
func (a *app) spawn(out io.Writer, exe string, args ...string) (*proc, error) {
	cmd := exec.Command(exe, args...)
	cmd.Dir = a.l.app
	cmd.Env = a.env
	cmd.Stdout, cmd.Stderr = out, out
	return startProc(cmd)
}

// artisan runs one command to its end. limit 0 means none; when ctx ends it gets a moment and is then killed.
func (a *app) artisan(ctx context.Context, limit time.Duration, args ...string) (string, error) {
	out := &tailBuffer{}
	p, err := a.spawn(out, a.l.php(), append([]string{"artisan"}, args...)...)
	if err != nil {
		return "", err
	}
	var timeout <-chan time.Time
	if limit > 0 {
		timer := time.NewTimer(limit)
		defer timer.Stop()
		timeout = timer.C
	}
	select {
	case <-p.done():
		return out.String(), p.err
	case <-timeout:
		p.kill()
		return out.String(), fmt.Errorf("took longer than %s", limit)
	case <-ctx.Done():
		if !a.quick.Load() && p.wait(artisanGrace) {
			return out.String(), p.err
		}
		p.kill()
		return out.String(), errCancelled
	}
}

// startTask refuses new work once the launcher is closing.
func (a *app) startTask(f func(context.Context)) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.stopping {
		return
	}
	ctx, cancel := context.WithCancel(context.Background())
	t := &task{cancel: cancel, done: make(chan struct{})}
	a.tasks = append(a.tasks, t)
	go func() {
		defer close(t.done)
		f(ctx)
	}()
}

// stopAll ends the background work in reverse order: scheduler, queue worker, server.
func (a *app) stopAll(quick bool) {
	if quick {
		a.quick.Store(true)
	}
	a.cancel()
	a.mu.Lock()
	a.stopping = true
	tasks := a.tasks
	a.tasks = nil
	a.mu.Unlock()
	if quick {
		for _, t := range tasks {
			t.cancel()
		}
	} else {
		a.edge.close(5 * time.Second)
	}
	for i := len(tasks) - 1; i >= 0; i-- {
		tasks[i].cancel()
		select {
		case <-tasks[i].done:
		case <-time.After(30 * time.Second):
			a.log.printf("a background task did not stop in time")
		}
	}
}

// endSession runs on the tray thread while Windows signs out, which allows about five seconds. Whatever is
// left then dies with our process because of the kill-on-close jobs.
func (a *app) endSession() {
	done := make(chan struct{})
	go func() {
		a.stopAll(true)
		close(done)
	}()
	select {
	case <-done:
	case <-time.After(4 * time.Second):
	}
	a.log.printf("closed because Windows is shutting down")
}

func (a *app) serverService(exits *atomic.Int32) (*service, error) {
	out, err := openLog(filepath.Join(a.l.logs, "server.log"))
	if err != nil {
		return nil, err
	}
	first := true
	return newService("server", a.log.printf, func() (child, error) {
		if !first {
			exits.Add(1)
		}
		first = false
		p, err := a.spawn(out, a.l.frankenphp(), "run", "--config", a.l.caddyfile())
		if err != nil {
			return nil, err // not p: a nil *proc inside the interface would not compare as nil
		}
		return p, nil
	}, func(c child) { c.stop(a.grace(serverStopGrace)) }), nil
}

func (a *app) queueService() (*service, error) {
	out, err := openLog(filepath.Join(a.l.logs, "queue.log"))
	if err != nil {
		return nil, err
	}
	return newService("queue worker", a.log.printf, func() (child, error) {
		p, err := a.spawn(out, a.l.php(), "artisan", "queue:work", "--sleep=3", "--max-time=3600")
		if err != nil {
			return nil, err
		}
		return p, nil
	}, a.stopQueue), nil
}

// stopQueue lets the current job finish: queue:restart makes the worker leave after it.
func (a *app) stopQueue(c child) {
	if !a.quick.Load() {
		if out, err := a.artisan(context.Background(), queueStopGrace, "queue:restart"); err != nil {
			a.log.printf("queue:restart failed: %v\r\n%s", err, out)
		}
		select {
		case <-c.done():
			return
		case <-time.After(queueStopGrace):
		}
	}
	c.stop(0)
}

func (a *app) grace(normal time.Duration) time.Duration {
	if a.quick.Load() {
		return 2 * time.Second
	}
	return normal
}

// schedule runs the Laravel scheduler once in every minute. A run that takes longer skips minutes instead of
// overlapping.
func (a *app) schedule(ctx context.Context) {
	for {
		select {
		case <-ctx.Done():
			return
		case <-time.After(untilNextMinute(time.Now())):
		}
		if out, err := a.artisan(ctx, scheduleLimit, "schedule:run", "--no-interaction"); err != nil && ctx.Err() == nil {
			a.log.printf("schedule:run failed: %v\r\n%s", err, out)
		}
	}
}

// waitHealthy wants 200 with the launch cookie and 403 without: that is our own server, with its guard on.
func (a *app) waitHealthy(exits *atomic.Int32) error {
	client := &http.Client{
		Timeout:       30 * time.Second, // the first page on a slow disk
		Transport:     &http.Transport{Proxy: nil, DisableKeepAlives: true},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	last := "no answer"
	for deadline := time.Now().Add(healthLimit); time.Now().Before(deadline); {
		if exits.Load() >= maxEarlyExits {
			return errors.New("the server keeps stopping; an antivirus program may be blocking it")
		}
		without, err := a.probe(client, false)
		with := 0
		if err == nil && without == http.StatusForbidden {
			with, err = a.probe(client, true)
		}
		if err == nil && with == http.StatusOK {
			return nil
		}
		last = fmt.Sprintf("status %d/%d, error: %v", without, with, err)
		select {
		case <-a.ctx.Done():
			return errCancelled
		case <-time.After(250 * time.Millisecond):
		}
	}
	return fmt.Errorf("the server did not become ready (%s)", last)
}

func (a *app) probe(client *http.Client, withCookie bool) (int, error) {
	req, err := http.NewRequestWithContext(a.ctx, http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d/up", a.port), nil)
	if err != nil {
		return 0, err
	}
	if withCookie {
		req.AddCookie(&http.Cookie{Name: launchCookie, Value: cookieValue(a.token)})
	}
	res, err := client.Do(req)
	if err != nil {
		return 0, err
	}
	res.Body.Close()
	return res.StatusCode, nil
}

func (a *app) openWindow() {
	if a.edge.focus() {
		return
	}
	url := fmt.Sprintf("http://127.0.0.1:%d/_launch?token=%s", a.port, a.token)
	if err := a.edge.open(url, a.l.edge()); err != nil {
		a.log.printf("open window: %v", err)
		messageBox("No web browser could be opened.\n\nPlease install Microsoft Edge.", mbOK|mbIconWarning)
	}
}

func (a *app) openFolder(path string) {
	if info, err := os.Stat(path); err != nil || !info.IsDir() {
		a.tray.balloon("The folder does not exist yet.")
		return
	}
	if err := shellOpen(path); err != nil {
		a.log.printf("open %s: %v", path, err)
	}
}

func (a *app) backup(args ...string) error {
	a.backupMu.Lock()
	defer a.backupMu.Unlock()
	out, err := a.artisan(context.Background(), backupLimit, append([]string{"clinic:desktop-backup"}, args...)...)
	if err != nil {
		a.log.printf("backup failed: %v\r\n%s", err, out)
	}
	return err
}

func (a *app) backupNow() {
	a.tray.balloon("Backing up…")
	if err := a.backup("--force"); err != nil {
		a.tray.balloon("The backup failed. Choose Logs for details.")
		return
	}
	a.tray.balloon("The backup is ready.")
}

func (a *app) openBackupFolder() {
	out, err := a.artisan(a.ctx, time.Minute, "clinic:desktop-backup", "--folder")
	if err != nil {
		a.log.printf("backup folder: %v\r\n%s", err, out)
		a.tray.balloon("The backup folder could not be found. Choose Logs for details.")
		return
	}
	a.openFolder(strings.TrimSpace(out))
}

// backupBeforeExit reports whether to go on closing.
func (a *app) backupBeforeExit() bool {
	a.tray.balloon("Saving a backup and closing…")
	if a.backup() == nil {
		return true
	}
	return messageBox("Today's backup could not be made.\n\nExit anyway?", mbYesNo|mbIconWarning) == idYes
}

// watchShutdownRequest notices the Exit button inside the app, which has already made its own backup.
func (a *app) watchShutdownRequest() {
	ticker := time.NewTicker(time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-a.ctx.Done():
			return
		case <-ticker.C:
		}
		if _, err := os.Stat(a.l.shutdown()); err == nil {
			os.Remove(a.l.shutdown())
			a.tray.send(cmdShutdownRequest)
		}
	}
}
