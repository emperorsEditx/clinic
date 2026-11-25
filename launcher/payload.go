package main

import (
	"archive/zip"
	"embed"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// The folder always holds PLACEHOLDER so the package compiles without a payload; the build script adds
// payload.zip, which is never committed.
//
//go:embed all:payload
var payloadFS embed.FS

const completeMarker = ".complete"

// Without these the version folder counts as incomplete (for example a half-deleted one).
var requiredFiles = []string{"bin/php.exe", "bin/frankenphp.exe", "app/artisan", "app/public/index.php",
	"app/vendor/autoload.php"}

func payloadReader() (*zip.Reader, error) {
	f, err := payloadFS.Open("payload/payload.zip")
	if err != nil {
		return nil, errors.New("this build has no application inside it (payload.zip is missing)")
	}
	info, err := f.Stat()
	if err != nil {
		return nil, err
	}
	at, ok := f.(io.ReaderAt)
	if !ok {
		return nil, errors.New("embedded payload cannot be read")
	}
	return zip.NewReader(at, info.Size())
}

func extracted(dir, hash string) bool {
	marker, err := os.ReadFile(filepath.Join(dir, completeMarker))
	if err != nil || hash == "" || strings.TrimSpace(string(marker)) != hash {
		return false
	}
	for _, name := range requiredFiles {
		if info, err := os.Stat(filepath.Join(dir, filepath.FromSlash(name))); err != nil || !info.Mode().IsRegular() {
			return false
		}
	}
	return true
}

// install extracts into <version>.partial and renames it into place last, so a power cut can never leave
// a folder that looks finished. An existing folder of the same version is put back if the rename fails.
func install(zr *zip.Reader, dir, hash string) error {
	partial, old := dir+".partial", dir+".old"
	if err := os.RemoveAll(partial); err != nil {
		return err
	}
	if err := unzip(zr, partial); err != nil {
		return err
	}
	if err := os.WriteFile(filepath.Join(partial, completeMarker), []byte(hash), 0o644); err != nil {
		return err
	}
	if !extracted(partial, hash) {
		return errors.New("the extracted application is incomplete")
	}
	moved := false
	if _, err := os.Stat(dir); err == nil {
		if err := os.RemoveAll(old); err != nil {
			return err
		}
		if err := renameRetry(dir, old); err != nil {
			return err
		}
		moved = true
	}
	if err := renameRetry(partial, dir); err != nil {
		if moved {
			err = errors.Join(err, renameRetry(old, dir))
		}
		return err
	}
	return nil
}

func unzip(zr *zip.Reader, dest string) error {
	for _, f := range zr.File {
		name := filepath.FromSlash(strings.TrimSuffix(f.Name, "/"))
		if !filepath.IsLocal(name) {
			return fmt.Errorf("unsafe path in payload: %q", f.Name)
		}
		target := filepath.Join(dest, name)
		if f.FileInfo().IsDir() {
			if err := os.MkdirAll(target, 0o755); err != nil {
				return err
			}
			continue
		}
		if !f.Mode().IsRegular() {
			return fmt.Errorf("unexpected entry in payload: %q", f.Name)
		}
		if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
			return err
		}
		if err := unzipFile(f, target); err != nil {
			return fmt.Errorf("%s: %w", f.Name, err)
		}
	}
	return nil
}

// File times are left at "now": Blade compares them with compiled views, so an update recompiles them.
func unzipFile(f *zip.File, target string) (err error) {
	in, err := f.Open()
	if err != nil {
		return err
	}
	defer in.Close()
	out, err := os.OpenFile(target, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o644)
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, out.Close()) }()
	_, err = io.Copy(out, in) // checks the CRC at the end
	return err
}

// renameRetry waits out virus scanners, which hold freshly written files open for a moment.
func renameRetry(from, to string) (err error) {
	for i := 0; i < 40; i++ {
		if err = os.Rename(from, to); err == nil {
			return nil
		}
		time.Sleep(250 * time.Millisecond)
	}
	return err
}
