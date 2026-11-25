package main

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"strings"
)

const launchCookie = "clinic_launch" // App\Support\Desktop\Desktop::LAUNCH_COOKIE

var phpExtensions = []string{"curl", "fileinfo", "gd", "intl", "mbstring", "openssl", "pdo_sqlite", "sqlite3", "zip"}

// Parent variables the PHP side may see. Everything else is dropped, so a stray APP_ENV, DB_* or PHP_INI_*
// variable on the clinic's PC cannot change how the app runs.
var inheritedEnv = []string{"SystemRoot", "SystemDrive", "windir", "ComSpec", "PATHEXT", "TEMP", "TMP",
	"USERPROFILE", "HOMEDRIVE", "HOMEPATH", "LOCALAPPDATA", "APPDATA", "ProgramData", "ProgramFiles",
	"ProgramFiles(x86)", "ProgramW6432", "NUMBER_OF_PROCESSORS", "PROCESSOR_ARCHITECTURE", "USERNAME",
	"USERDOMAIN", "COMPUTERNAME", "OS", "PUBLIC", "ALLUSERSPROFILE"}

func newToken() (string, error) {
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

// cookieValue matches App\Http\Middleware\RequireLaunchCookie.
func cookieValue(token string) string {
	sum := sha256.Sum256([]byte("clinic-launch|" + token))
	return hex.EncodeToString(sum[:])
}

func childEnv(l layout, lookup func(string) (string, bool), port int, token, key string) []string {
	var env []string
	for _, name := range inheritedEnv {
		if v, ok := lookup(name); ok {
			env = append(env, name+"="+v)
		}
	}
	systemRoot, _ := lookup("SystemRoot")
	set := func(name, value string) { env = append(env, name+"="+value) }
	set("PATH", strings.Join([]string{l.bin, filepath.Join(systemRoot, "System32"), systemRoot}, ";"))
	set("PHPRC", l.phpDir)
	set("XDG_DATA_HOME", filepath.Join(l.data, "caddy"))
	set("XDG_CONFIG_HOME", filepath.Join(l.data, "caddy"))
	set("CLINIC_DESKTOP_MODE", "launcher")
	set("CLINIC_DATA_PATH", l.data)
	set("CLINIC_LAUNCH_TOKEN", token)
	set("APP_ENV", "production")
	set("APP_DEBUG", "false")
	set("APP_URL", fmt.Sprintf("http://127.0.0.1:%d", port))
	if key != "" {
		set("APP_KEY", key)
	}
	set("DB_CONNECTION", "sqlite")
	set("DB_DATABASE", l.database)
	set("LARAVEL_STORAGE_PATH", l.storage())
	for _, name := range []string{"CONFIG", "ROUTES", "EVENTS", "PACKAGES", "SERVICES"} {
		set("APP_"+name+"_CACHE", filepath.Join(l.cache, strings.ToLower(name)+".php"))
	}
	set("SESSION_DRIVER", "database")
	set("CACHE_STORE", "database")
	set("QUEUE_CONNECTION", "database")
	set("LOG_CHANNEL", "stack")
	set("LOG_STACK", "single")
	return env
}

// quoted prepares a Windows path for php.ini and the Caddyfile: forward slashes inside double quotes.
func quoted(path string) (string, error) {
	path = strings.ReplaceAll(path, `\`, "/")
	// "$" starts a variable in php.ini, "{" a placeholder in a Caddyfile.
	if strings.ContainsAny(path, "\"\r\n${") {
		return "", fmt.Errorf("the folder name %q contains a character that is not supported", path)
	}
	return `"` + path + `"`, nil
}

func phpIni(l layout) (string, error) {
	ext, err := quoted(filepath.Join(l.bin, "ext"))
	if err != nil {
		return "", err
	}
	errorLog, err := quoted(filepath.Join(l.logs, "php.log"))
	if err != nil {
		return "", err
	}
	var b strings.Builder
	line := func(format string, args ...any) { fmt.Fprintf(&b, format+"\r\n", args...) }
	line("; Written by the launcher on every start. Changes here are lost.")
	line("extension_dir = %s", ext)
	for _, name := range phpExtensions {
		line("extension = %s", name)
	}
	// opcache is built into PHP from 8.5 on; older builds ship it as a DLL.
	if _, err := os.Stat(filepath.Join(l.bin, "ext", "php_opcache.dll")); err == nil {
		line("zend_extension = opcache")
	}
	line("memory_limit = 256M")
	line("upload_max_filesize = 20M")
	line("post_max_size = 25M")
	line("max_execution_time = 120")
	line("display_errors = 0")
	line("display_startup_errors = 0")
	line("html_errors = 0")
	line("log_errors = 1")
	line("error_log = %s", errorLog)
	line("expose_php = 0")
	line("variables_order = \"EGPCS\"")
	line("opcache.enable = 1")
	line("opcache.memory_consumption = 64")
	line("opcache.interned_strings_buffer = 8")
	line("opcache.max_accelerated_files = 10000")
	line("opcache.validate_timestamps = 1")
	line("opcache.revalidate_freq = 60")
	return b.String(), nil
}

func caddyConfig(l layout, port int) (string, error) {
	public, err := quoted(filepath.Join(l.app, "public"))
	if err != nil {
		return "", err
	}
	return fmt.Sprintf(`{
	admin off
	auto_https off
	persist_config off
	grace_period 5s
	frankenphp {
		num_threads 2
		max_threads 4
	}
	servers {
		protocols h1
	}
}

http://127.0.0.1:%d {
	bind 127.0.0.1
	root * %s
	php_server
}
`, port, public), nil
}

// pickPort keeps the address stable between launches when it can, and is never reachable from the network.
func pickPort() (int, error) {
	for port := 47811; port <= 47820; port++ {
		if ln, err := net.Listen("tcp4", fmt.Sprintf("127.0.0.1:%d", port)); err == nil {
			return port, ln.Close()
		}
	}
	ln, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		return 0, err
	}
	return ln.Addr().(*net.TCPAddr).Port, ln.Close()
}

// readAppKey reads the key App\Support\Desktop\LauncherKey created during the first artisan call.
func readAppKey(path string) (string, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	key := strings.TrimSpace(string(raw))
	encoded, ok := strings.CutPrefix(key, "base64:")
	if !ok {
		return "", errors.New("app.key is damaged")
	}
	if b, err := base64.StdEncoding.DecodeString(encoded); err != nil || len(b) != 32 {
		return "", errors.New("app.key is damaged")
	}
	return key, nil
}
