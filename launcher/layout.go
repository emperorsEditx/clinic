// Package main is the portable desktop launcher (ClinicMS.exe). See docs/LAUNCHER.md.
package main

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

// Both are stamped by scripts/build-launcher.ps1 with -ldflags "-X main.version=… -X main.payloadHash=…".
var (
	version     = "dev"
	payloadHash = ""
)

const appTitle = "Clinic Management System"

var versionPattern = regexp.MustCompile(`^[0-9A-Za-z]+([.\-][0-9A-Za-z]+)*$`)

// layout holds every folder the launcher uses. Program files (root\app) are replaceable; root\data is not.
type layout struct {
	root, appRoot, versionDir string
	app, bin                  string
	data, logs, phpDir, cache string
	database                  string
}

// validVersion guards the version string because it becomes a folder name.
func validVersion(v string) bool {
	lower := strings.ToLower(v)
	return len(v) <= 32 && versionPattern.MatchString(v) &&
		!strings.HasSuffix(lower, ".old") && !strings.HasSuffix(lower, ".partial")
}

func newLayout(localAppData, ver, hash string) (layout, error) {
	if !filepath.IsAbs(localAppData) {
		return layout{}, errors.New("LOCALAPPDATA is not set to a full path")
	}
	if !validVersion(ver) {
		return layout{}, fmt.Errorf("invalid launcher version %q", ver)
	}
	if len(hash) > 12 {
		hash = hash[:12]
	}
	if hash == "" {
		hash = "dev"
	}
	root := filepath.Join(localAppData, "ClinicMS")
	l := layout{root: root, appRoot: filepath.Join(root, "app"), data: filepath.Join(root, "data")}
	l.versionDir = filepath.Join(l.appRoot, ver)
	l.app = filepath.Join(l.versionDir, "app")
	l.bin = filepath.Join(l.versionDir, "bin")
	l.logs = filepath.Join(l.data, "logs")
	l.phpDir = filepath.Join(l.data, "php")
	l.cache = filepath.Join(l.data, "cache", hash)
	l.database = filepath.Join(l.data, "database", "database.sqlite")
	return l, nil
}

func (l layout) php() string        { return filepath.Join(l.bin, "php.exe") }
func (l layout) frankenphp() string { return filepath.Join(l.bin, "frankenphp.exe") }
func (l layout) caddyfile() string  { return filepath.Join(l.phpDir, "Caddyfile") }
func (l layout) storage() string    { return filepath.Join(l.data, "storage") }
func (l layout) shutdown() string   { return filepath.Join(l.data, "shutdown.request") }
func (l layout) appKey() string     { return filepath.Join(l.data, "app.key") }
func (l layout) edge() string       { return filepath.Join(l.data, "edge") }

// prepareData creates the data folders and an empty database. Existing files are never changed.
func (l layout) prepareData() error {
	dirs := []string{l.appRoot, l.logs, l.phpDir, l.cache, l.edge(), filepath.Dir(l.database),
		filepath.Join(l.data, "caddy")}
	for _, sub := range []string{"app/private", "app/public", "framework/cache/data", "framework/cache/locks",
		"framework/sessions", "framework/testing", "framework/views", "logs"} {
		dirs = append(dirs, filepath.Join(l.storage(), filepath.FromSlash(sub)))
	}
	for _, dir := range dirs {
		if err := os.MkdirAll(dir, 0o755); err != nil {
			return err
		}
	}
	f, err := os.OpenFile(l.database, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o644)
	if errors.Is(err, os.ErrExist) {
		return nil
	}
	if err != nil {
		return err
	}
	return f.Close()
}

// cleanOld removes program folders of other versions and other Laravel cache folders. It runs only after
// the current version has started successfully, and never touches anything else under data.
func (l layout) cleanOld(report func(string, error)) {
	for parent, keep := range map[string]string{
		l.appRoot:             filepath.Base(l.versionDir),
		filepath.Dir(l.cache): filepath.Base(l.cache),
	} {
		entries, err := os.ReadDir(parent)
		if err != nil {
			report(parent, err)
			continue
		}
		for _, e := range entries {
			if e.IsDir() && !strings.EqualFold(e.Name(), keep) {
				path := filepath.Join(parent, e.Name())
				report(path, os.RemoveAll(path))
			}
		}
	}
}
