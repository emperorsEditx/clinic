package main

import (
	"archive/zip"
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

func testLayout(t *testing.T) layout {
	t.Helper()
	l, err := newLayout(t.TempDir(), "1.2.3", "0123456789abcdef0123")
	if err != nil {
		t.Fatal(err)
	}
	return l
}

func write(t *testing.T, path, content string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

func read(t *testing.T, path string) string {
	t.Helper()
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func missing(path string) bool {
	_, err := os.Stat(path)
	return errors.Is(err, os.ErrNotExist)
}

func TestValidVersion(t *testing.T) {
	for _, v := range []string{"dev", "1.0.0", "1.2.3-rc.1", "2026-11"} {
		if !validVersion(v) {
			t.Errorf("%q should be valid", v)
		}
	}
	for _, v := range []string{"", ".", "..", "1..2", "1.0.", "-1", "a/b", `a\b`, "1 0", "1.0.old", "1.0.PARTIAL", strings.Repeat("1", 33)} {
		if validVersion(v) {
			t.Errorf("%q should be refused", v)
		}
	}
}

func TestNewLayout(t *testing.T) {
	base := t.TempDir()
	l, err := newLayout(base, "1.2.3", "0123456789abcdef0123")
	if err != nil {
		t.Fatal(err)
	}
	root := filepath.Join(base, "ClinicMS")
	for _, c := range []struct{ name, got, want string }{
		{"app", l.app, filepath.Join(root, "app", "1.2.3", "app")},
		{"bin", l.bin, filepath.Join(root, "app", "1.2.3", "bin")},
		{"data", l.data, filepath.Join(root, "data")},
		{"cache", l.cache, filepath.Join(root, "data", "cache", "0123456789ab")},
		{"database", l.database, filepath.Join(root, "data", "database", "database.sqlite")},
	} {
		if c.got != c.want {
			t.Errorf("%s = %s, want %s", c.name, c.got, c.want)
		}
	}
	if l, err := newLayout(base, "dev", ""); err != nil || filepath.Base(l.cache) != "dev" {
		t.Errorf("no hash: cache %s, %v", l.cache, err)
	}
	if _, err := newLayout("", "1.0.0", ""); err == nil {
		t.Error("an empty LOCALAPPDATA was accepted")
	}
	if _, err := newLayout(base, `..\..\x`, ""); err == nil {
		t.Error("a version that leaves the folder was accepted")
	}
}

func TestPrepareDataNeverOverwrites(t *testing.T) {
	l := testLayout(t)
	if err := l.prepareData(); err != nil {
		t.Fatal(err)
	}
	if read(t, l.database) != "" {
		t.Fatal("a new database should be empty")
	}
	for _, dir := range []string{l.logs, l.phpDir, l.cache, l.edge(), filepath.Join(l.storage(), "framework", "views"), filepath.Join(l.storage(), "app", "private")} {
		if missing(dir) {
			t.Errorf("%s was not created", dir)
		}
	}

	report := filepath.Join(l.storage(), "app", "private", "report.pdf")
	write(t, l.database, "patients")
	write(t, report, "lab")
	write(t, l.appKey(), "key")
	if err := l.prepareData(); err != nil {
		t.Fatal(err)
	}
	if read(t, l.database) != "patients" || read(t, report) != "lab" || read(t, l.appKey()) != "key" {
		t.Error("existing data was changed")
	}
}

func TestCleanOldKeepsDataAndCurrentVersion(t *testing.T) {
	l := testLayout(t)
	if err := l.prepareData(); err != nil {
		t.Fatal(err)
	}
	current := filepath.Join(l.app, "artisan")
	oldVersion := filepath.Join(l.appRoot, "1.0.0")
	oldCache := filepath.Join(filepath.Dir(l.cache), "ffff")
	write(t, current, "x")
	write(t, filepath.Join(oldVersion, "app", "artisan"), "x")
	write(t, filepath.Join(oldCache, "config.php"), "x")
	write(t, l.database, "patients")

	var reported []string
	l.cleanOld(func(path string, err error) {
		if err != nil {
			t.Errorf("%s: %v", path, err)
		}
		reported = append(reported, path)
	})
	if !missing(oldVersion) || !missing(oldCache) {
		t.Error("old folders are still there")
	}
	if missing(current) || missing(l.cache) || read(t, l.database) != "patients" {
		t.Error("something current was removed")
	}
	if len(reported) != 2 {
		t.Errorf("reported %v", reported)
	}
}

func TestChildEnv(t *testing.T) {
	l := testLayout(t)
	outside := map[string]string{
		"SystemRoot":       `C:\Windows`,
		"TEMP":             `C:\Temp`,
		"APP_KEY":          "stray",
		"DB_CONNECTION":    "mysql",
		"PHP_INI_SCAN_DIR": `C:\stray`,
		"PATH":             `C:\stray`,
	}
	lookup := func(name string) (string, bool) { v, ok := outside[name]; return v, ok }
	parse := func(key string) map[string]string {
		env := map[string]string{}
		for _, entry := range childEnv(l, lookup, 47811, "the-token", key) {
			name, value, ok := strings.Cut(entry, "=")
			if !ok {
				t.Fatalf("not NAME=value: %q", entry)
			}
			if _, dup := env[strings.ToUpper(name)]; dup {
				t.Errorf("%s is set twice", name)
			}
			env[strings.ToUpper(name)] = value
		}
		return env
	}

	env := parse("")
	for name, want := range map[string]string{
		"SYSTEMROOT":          `C:\Windows`,
		"TEMP":                `C:\Temp`,
		"PHPRC":               l.phpDir,
		"CLINIC_DESKTOP_MODE": "launcher",
		"CLINIC_DATA_PATH":    l.data,
		"CLINIC_LAUNCH_TOKEN": "the-token",
		"APP_ENV":             "production",
		"APP_DEBUG":           "false",
		"APP_URL":             "http://127.0.0.1:47811",
		"DB_CONNECTION":       "sqlite",
		"DB_DATABASE":         l.database,
		"APP_CONFIG_CACHE":    filepath.Join(l.cache, "config.php"),
		"APP_SERVICES_CACHE":  filepath.Join(l.cache, "services.php"),
		"QUEUE_CONNECTION":    "database",
	} {
		if env[name] != want {
			t.Errorf("%s = %q, want %q", name, env[name], want)
		}
	}
	if _, ok := env["APP_KEY"]; ok {
		t.Error("APP_KEY must stay unset until the app has made one")
	}
	if _, ok := env["PHP_INI_SCAN_DIR"]; ok {
		t.Error("a stray variable got through")
	}
	if strings.Contains(env["PATH"], "stray") || !strings.HasPrefix(env["PATH"], l.bin) {
		t.Errorf("PATH = %q", env["PATH"])
	}
	if got := parse("base64:abc")["APP_KEY"]; got != "base64:abc" {
		t.Errorf("APP_KEY = %q", got)
	}
}

func TestTokenAndCookie(t *testing.T) {
	a, err := newToken()
	if err != nil {
		t.Fatal(err)
	}
	b, _ := newToken()
	if len(a) != 64 || a == b {
		t.Errorf("tokens %q and %q", a, b)
	}
	// printf 'clinic-launch|abc' | sha256sum
	if got, want := cookieValue("abc"), "51fd151709546a4f5a12f7e6b40e7ccd882e31ba80c2f6fddf8238e588986378"; got != want {
		t.Errorf("cookieValue = %s, want %s", got, want)
	}
}

func TestQuoted(t *testing.T) {
	if got, err := quoted(`C:\Users\Dr Khan\x`); err != nil || got != `"C:/Users/Dr Khan/x"` {
		t.Errorf("%s, %v", got, err)
	}
	for _, bad := range []string{`a"b`, "a\nb", "a\rb", "a$b", "a{b"} {
		if _, err := quoted(bad); err == nil {
			t.Errorf("%q was accepted", bad)
		}
	}
}

func TestPhpIni(t *testing.T) {
	l := testLayout(t)
	ini, err := phpIni(l)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"memory_limit = 256M\r\n", "upload_max_filesize = 20M\r\n", "post_max_size = 25M\r\n", "extension = pdo_sqlite\r\n", "extension = intl\r\n", filepath.ToSlash(l.bin) + "/ext"} {
		if !strings.Contains(ini, want) {
			t.Errorf("php.ini has no %q", want)
		}
	}
	if strings.Contains(ini, "zend_extension") {
		t.Error("opcache must not be loaded from a missing file")
	}
	write(t, filepath.Join(l.bin, "ext", "php_opcache.dll"), "")
	if ini, _ = phpIni(l); !strings.Contains(ini, "zend_extension = opcache\r\n") {
		t.Error("opcache is not loaded")
	}
}

func TestCaddyConfig(t *testing.T) {
	l := testLayout(t)
	conf, err := caddyConfig(l, 47812)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"admin off", "auto_https off", "http://127.0.0.1:47812 {", "bind 127.0.0.1", "php_server", `root * "` + filepath.ToSlash(l.app) + `/public"`} {
		if !strings.Contains(conf, want) {
			t.Errorf("Caddyfile has no %q", want)
		}
	}
	if strings.Count(conf, "{") != strings.Count(conf, "}") {
		t.Error("unbalanced braces")
	}
}

func TestPickPort(t *testing.T) {
	first, err := pickPort()
	if err != nil {
		t.Fatal(err)
	}
	ln, err := net.Listen("tcp", net.JoinHostPort("127.0.0.1", strconv.Itoa(first)))
	if err != nil {
		t.Fatalf("port %d is not free: %v", first, err)
	}
	defer ln.Close()
	if second, err := pickPort(); err != nil || second == first {
		t.Errorf("port %d again, %v", second, err)
	}
}

func TestReadAppKey(t *testing.T) {
	path := filepath.Join(t.TempDir(), "app.key")
	if _, err := readAppKey(path); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("missing file: %v", err)
	}
	good := "base64:" + base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{7}, 32))
	write(t, path, good+"\r\n")
	if got, err := readAppKey(path); err != nil || got != good {
		t.Errorf("%q, %v", got, err)
	}
	for _, bad := range []string{"", "base64:", good[:20], strings.TrimPrefix(good, "base64:"), "base64:" + base64.StdEncoding.EncodeToString([]byte("short"))} {
		write(t, path, bad)
		if _, err := readAppKey(path); err == nil {
			t.Errorf("%q was accepted", bad)
		}
	}
}

func zipOf(t *testing.T, files map[string]string) *zip.Reader {
	t.Helper()
	var buf bytes.Buffer
	w := zip.NewWriter(&buf)
	for name, content := range files {
		f, err := w.Create(name)
		if err != nil {
			t.Fatal(err)
		}
		fmt.Fprint(f, content)
	}
	if err := w.Close(); err != nil {
		t.Fatal(err)
	}
	// Go reports unsafe names here but still returns the reader; install must refuse them itself.
	r, err := zip.NewReader(bytes.NewReader(buf.Bytes()), int64(buf.Len()))
	if err != nil && !errors.Is(err, zip.ErrInsecurePath) {
		t.Fatal(err)
	}
	return r
}

func payloadFiles(content string) map[string]string {
	files := map[string]string{"bin/ext/php_gd.dll": content}
	for _, name := range requiredFiles {
		files[name] = content
	}
	return files
}

func TestInstall(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "1.2.3")
	artisan := filepath.Join(dir, "app", "artisan")

	if extracted(dir, "h1") {
		t.Fatal("nothing is installed yet")
	}
	// Left over from a launch that was cut off.
	write(t, filepath.Join(dir+".partial", "junk"), "x")
	if err := install(zipOf(t, payloadFiles("one")), dir, "h1"); err != nil {
		t.Fatal(err)
	}
	if !extracted(dir, "h1") || read(t, artisan) != "one" || !missing(filepath.Join(dir, "junk")) || !missing(dir+".partial") {
		t.Fatal("the first install is wrong")
	}
	if extracted(dir, "h2") || extracted(dir, "") {
		t.Error("another payload counts as installed")
	}

	// The same version number built again replaces the files completely.
	write(t, filepath.Join(dir, "app", "stale.php"), "x")
	if err := install(zipOf(t, payloadFiles("two")), dir, "h2"); err != nil {
		t.Fatal(err)
	}
	if !extracted(dir, "h2") || read(t, artisan) != "two" || !missing(filepath.Join(dir, "app", "stale.php")) {
		t.Error("the second install is wrong")
	}
}

func TestFailedInstallKeepsTheOldOne(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "1.2.3")
	if err := install(zipOf(t, payloadFiles("one")), dir, "h1"); err != nil {
		t.Fatal(err)
	}
	incomplete := payloadFiles("two")
	delete(incomplete, requiredFiles[0])
	if err := install(zipOf(t, incomplete), dir, "h2"); err == nil {
		t.Fatal("an incomplete payload was accepted")
	}
	if !extracted(dir, "h1") || read(t, filepath.Join(dir, "app", "artisan")) != "one" {
		t.Error("the working copy was damaged")
	}
}

func TestExtractedNeedsEveryFile(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "1.2.3")
	if err := install(zipOf(t, payloadFiles("one")), dir, "h1"); err != nil {
		t.Fatal(err)
	}
	// Antivirus quarantines an executable.
	if err := os.Remove(filepath.Join(dir, filepath.FromSlash("bin/frankenphp.exe"))); err != nil {
		t.Fatal(err)
	}
	if extracted(dir, "h1") {
		t.Error("a copy without frankenphp.exe counts as complete")
	}
}

func TestUnzipRefusesUnsafePaths(t *testing.T) {
	for _, name := range []string{"../evil.txt", "/evil.txt", "C:/evil.txt", `..\evil.txt`, "a/../../evil.txt"} {
		root := t.TempDir()
		dest := filepath.Join(root, "dest")
		if err := unzip(zipOf(t, map[string]string{name: "x"}), dest); err == nil {
			t.Errorf("%q was accepted", name)
		}
		if !missing(filepath.Join(root, "evil.txt")) {
			t.Errorf("%q escaped", name)
		}
	}
}

func TestLogRotation(t *testing.T) {
	path := filepath.Join(t.TempDir(), "launcher.log")
	l, err := openLog(path)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { l.f.Close() }()
	first := bytes.Repeat([]byte("a"), maxLogBytes-10)
	l.Write(first)
	l.Write([]byte("small"))
	if !missing(path + ".1") {
		t.Fatal("rotated too early")
	}
	l.printf("a line that does not fit: %d", 42)
	if got := len(read(t, path+".1")); got != len(first)+5 {
		t.Errorf("old log has %d bytes", got)
	}
	if got := read(t, path); !strings.HasSuffix(got, "a line that does not fit: 42\r\n") || len(got) > 100 {
		t.Errorf("new log is %q", got)
	}
}

func TestTailBuffer(t *testing.T) {
	var b tailBuffer
	fmt.Fprint(&b, "start")
	if b.String() != "start" {
		t.Errorf("%q", b.String())
	}
	for range 20 {
		b.Write(bytes.Repeat([]byte("x"), 1024))
	}
	fmt.Fprint(&b, "the end")
	if got := b.String(); len(got) > maxTailBytes || !strings.HasSuffix(got, "the end") || strings.Contains(got, "start") {
		t.Errorf("%d bytes kept", len(got))
	}
}

type fakeChild struct{ ended chan struct{} }

func (c *fakeChild) done() <-chan struct{} { return c.ended }
func (c *fakeChild) stop(time.Duration)    {}

// fakeService records when each start happens; every child ends at once until keep is reached.
func fakeService(keep int) (s *service, starts func() []time.Time, stopped chan child) {
	var mu sync.Mutex
	var at []time.Time
	stopped = make(chan child, 1)
	s = newService("test", func(string, ...any) {}, func() (child, error) {
		mu.Lock()
		defer mu.Unlock()
		at = append(at, time.Now())
		if len(at) == 1 {
			return nil, errors.New("the first start fails")
		}
		c := &fakeChild{make(chan struct{})}
		if len(at) < keep {
			close(c.ended)
		}
		return c, nil
	}, func(c child) { stopped <- c })
	s.minDelay, s.maxDelay = 20*time.Millisecond, 80*time.Millisecond
	return s, func() []time.Time { mu.Lock(); defer mu.Unlock(); return append([]time.Time(nil), at...) }, stopped
}

func TestServiceRestartsWithBackoffAndStops(t *testing.T) {
	s, starts, stopped := fakeService(5)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	finished := make(chan struct{})
	go func() { s.run(ctx); close(finished) }()

	deadline := time.Now().Add(5 * time.Second)
	for len(starts()) < 5 && time.Now().Before(deadline) {
		time.Sleep(5 * time.Millisecond)
	}
	at := starts()
	if len(at) != 5 {
		t.Fatalf("%d starts", len(at))
	}
	for i, least := range []time.Duration{20, 40, 80, 80} {
		if gap := at[i+1].Sub(at[i]); gap < least*time.Millisecond {
			t.Errorf("restart %d came after %s", i+1, gap)
		}
	}

	cancel()
	select {
	case <-finished:
	case <-time.After(5 * time.Second):
		t.Fatal("run did not return")
	}
	if len(stopped) != 1 {
		t.Error("the running child was not stopped")
	}
}

func TestServiceStopsWhileWaiting(t *testing.T) {
	s, starts, stopped := fakeService(1)
	s.minDelay = time.Hour
	ctx, cancel := context.WithCancel(context.Background())
	finished := make(chan struct{})
	go func() { s.run(ctx); close(finished) }()
	for len(starts()) == 0 {
		time.Sleep(time.Millisecond)
	}
	cancel()
	select {
	case <-finished:
	case <-time.After(5 * time.Second):
		t.Fatal("run did not return")
	}
	if len(stopped) != 0 {
		t.Error("stop was called with no child")
	}
}

func TestServiceKeepsAHealthyDelayShort(t *testing.T) {
	s, starts, _ := fakeService(6)
	s.healthy = 0 // every run counts as healthy
	s.maxDelay = time.Hour
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go s.run(ctx)
	deadline := time.Now().Add(5 * time.Second)
	for len(starts()) < 6 && time.Now().Before(deadline) {
		time.Sleep(5 * time.Millisecond)
	}
	if got := len(starts()); got != 6 {
		t.Errorf("%d starts", got)
	}
}

func TestUntilNextMinute(t *testing.T) {
	base := time.Date(2026, 11, 25, 9, 0, 0, 0, time.UTC)
	for after, want := range map[time.Duration]time.Duration{
		0:                61 * time.Second,
		1 * time.Second:  60 * time.Second,
		59 * time.Second: 2 * time.Second,
	} {
		if got := untilNextMinute(base.Add(after)); got != want {
			t.Errorf("after %s: %s, want %s", after, got, want)
		}
	}
}
