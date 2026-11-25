// Command mkpayload zips the staged bin and app folders into payload.zip, always
// to the same bytes for the same files, and prints the SHA-256 of the result.
// The build script passes that hash to the launcher.
//
//	go run ./tools/mkpayload -stage ../build/launcher/stage -o payload/payload.zip
package main

import (
	"archive/zip"
	"compress/flate"
	"crypto/sha256"
	"encoding/hex"
	"flag"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"time"
)

// Any fixed time works; zip cannot store one before 1980.
var stamp = time.Date(2020, 1, 1, 0, 0, 0, 0, time.UTC)

func main() {
	stage := flag.String("stage", "", "folder that holds bin and app")
	out := flag.String("o", "payload/payload.zip", "file to write")
	flag.Parse()

	hash, err := run(*stage, *out)
	if err != nil {
		fmt.Fprintln(os.Stderr, "mkpayload:", err)
		os.Exit(1)
	}
	fmt.Println(hash)
}

func run(stage, out string) (string, error) {
	files, err := list(stage)
	if err != nil {
		return "", err
	}

	f, err := os.Create(out)
	if err != nil {
		return "", err
	}
	defer f.Close()

	sum := sha256.New()
	zw := zip.NewWriter(io.MultiWriter(f, sum))
	zw.RegisterCompressor(zip.Deflate, func(w io.Writer) (io.WriteCloser, error) {
		return flate.NewWriter(w, flate.BestCompression)
	})
	for _, name := range files {
		if err := add(zw, stage, name); err != nil {
			return "", fmt.Errorf("%s: %w", name, err)
		}
	}
	if err := zw.Close(); err != nil {
		return "", err
	}
	return hex.EncodeToString(sum.Sum(nil)), f.Close()
}

// list returns the entries of the stage, sorted, with forward slashes. Empty
// folders end in a slash: the app expects its storage folders to exist.
func list(stage string) ([]string, error) {
	var names []string
	hasChild := map[string]bool{}
	var dirs []string

	for _, top := range []string{"bin", "app"} {
		err := filepath.WalkDir(filepath.Join(stage, top), func(path string, d fs.DirEntry, err error) error {
			if err != nil {
				return err
			}
			rel, err := filepath.Rel(stage, path)
			if err != nil {
				return err
			}
			name := filepath.ToSlash(rel)
			hasChild[filepath.ToSlash(filepath.Dir(rel))] = true
			switch {
			case d.IsDir():
				dirs = append(dirs, name)
			case d.Type().IsRegular():
				names = append(names, name)
			default:
				return fmt.Errorf("%s is a link or a special file", name)
			}
			return nil
		})
		if err != nil {
			return nil, err
		}
	}
	for _, d := range dirs {
		if !hasChild[d] {
			names = append(names, d+"/")
		}
	}
	sort.Strings(names)
	return names, nil
}

func add(zw *zip.Writer, stage, name string) error {
	h := &zip.FileHeader{Name: name, Method: zip.Deflate, Modified: stamp}
	w, err := zw.CreateHeader(h)
	if err != nil || name[len(name)-1] == '/' {
		return err
	}
	f, err := os.Open(filepath.Join(stage, filepath.FromSlash(name)))
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = io.Copy(w, f)
	return err
}
