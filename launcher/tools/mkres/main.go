// Command mkres writes rsrc_windows_amd64.syso: the icon, version information
// and manifest of ClinicMS.exe. The Go linker picks the file up by its name, so
// no C toolchain or third-party resource compiler is needed.
//
//	go run ./tools/mkres -icon ../public/icon.png -version 1.2.3 -o rsrc_windows_amd64.syso
package main

import (
	"bytes"
	"encoding/binary"
	"flag"
	"fmt"
	"image"
	"image/color"
	"image/draw"
	"image/png"
	"os"
	"strconv"
	"strings"
	"unicode/utf16"
)

const (
	typeIcon      = 3
	typeGroupIcon = 14
	typeVersion   = 16
	typeManifest  = 24

	langEnglishUS = 0x0409
	codepageUTF16 = 0x04B0
)

const manifest = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<assembly xmlns="urn:schemas-microsoft-com:asm.v1" manifestVersion="1.0">
  <assemblyIdentity type="win32" name="ClinicMS" version="1.0.0.0" processorArchitecture="amd64"/>
  <dependency>
    <dependentAssembly>
      <assemblyIdentity type="win32" name="Microsoft.Windows.Common-Controls" version="6.0.0.0" processorArchitecture="*" publicKeyToken="6595b64144ccf1df" language="*"/>
    </dependentAssembly>
  </dependency>
  <trustInfo xmlns="urn:schemas-microsoft-com:asm.v3">
    <security>
      <requestedPrivileges>
        <requestedExecutionLevel level="asInvoker" uiAccess="false"/>
      </requestedPrivileges>
    </security>
  </trustInfo>
  <compatibility xmlns="urn:schemas-microsoft-com:compatibility.v1">
    <application>
      <supportedOS Id="{8e0f7a12-bfb3-4fe8-b9a5-48fd50a15a9a}"/>
    </application>
  </compatibility>
  <application xmlns="urn:schemas-microsoft-com:asm.v3">
    <windowsSettings>
      <dpiAware xmlns="http://schemas.microsoft.com/SMI/2005/WindowsSettings">true/pm</dpiAware>
      <dpiAwareness xmlns="http://schemas.microsoft.com/SMI/2016/WindowsSettings">PerMonitorV2, PerMonitor</dpiAwareness>
    </windowsSettings>
  </application>
</assembly>
`

// resource is one leaf of the resource tree; they must be in (kind, id) order.
type resource struct {
	kind, id uint32
	data     []byte
}

func main() {
	icon := flag.String("icon", "", "source PNG, at least 256x256")
	version := flag.String("version", "", "version, for example 1.2.3")
	company := flag.String("company", "", "company name, optional")
	copyright := flag.String("copyright", "", "copyright notice, optional")
	out := flag.String("o", "rsrc_windows_amd64.syso", "file to write")
	flag.Parse()

	if err := run(*icon, *version, *company, *copyright, *out); err != nil {
		fmt.Fprintln(os.Stderr, "mkres:", err)
		os.Exit(1)
	}
}

func run(iconPath, version, company, copyright, out string) error {
	nums, err := versionNumbers(version)
	if err != nil {
		return err
	}

	f, err := os.Open(iconPath)
	if err != nil {
		return err
	}
	defer f.Close()
	src, err := png.Decode(f)
	if err != nil {
		return fmt.Errorf("%s: %w", iconPath, err)
	}
	res, err := iconResources(src)
	if err != nil {
		return err
	}

	res = append(res,
		resource{typeVersion, 1, versionInfo(nums, version, company, copyright)},
		resource{typeManifest, 1, []byte(manifest)},
	)
	return os.WriteFile(out, coff(res), 0o644)
}

// versionNumbers turns "1.2.3" or "1.2.3-beta" into the four numbers Windows wants.
func versionNumbers(v string) ([4]uint16, error) {
	var nums [4]uint16
	core, _, _ := strings.Cut(v, "-")
	core, _, _ = strings.Cut(core, "+")
	parts := strings.Split(core, ".")
	if len(parts) > 4 {
		return nums, fmt.Errorf("version %q has more than four parts", v)
	}
	for i, p := range parts {
		n, err := strconv.ParseUint(p, 10, 16)
		if err != nil {
			return nums, fmt.Errorf("version %q is not numeric", v)
		}
		nums[i] = uint16(n)
	}
	return nums, nil
}

// iconResources scales src down to the usual icon sizes: plain bitmaps, and PNG
// for 256 as Windows does itself.
func iconResources(src image.Image) ([]resource, error) {
	b := src.Bounds()
	if b.Dx() != b.Dy() || b.Dx() < 256 {
		return nil, fmt.Errorf("the icon is %dx%d; it must be square and at least 256x256", b.Dx(), b.Dy())
	}

	sizes := []int{16, 20, 24, 32, 48, 64, 256}
	var group bytes.Buffer
	put(&group, uint16(0), uint16(1), uint16(len(sizes)))

	var res []resource
	for i, size := range sizes {
		img := scale(src, size)
		data := bitmap(img)
		if size == 256 {
			var buf bytes.Buffer
			if err := png.Encode(&buf, img); err != nil {
				return nil, err
			}
			data = buf.Bytes()
		}
		id := uint32(i + 1)
		res = append(res, resource{typeIcon, id, data})
		// A byte of 0 means 256.
		put(&group, uint8(size), uint8(size), uint8(0), uint8(0), uint16(1), uint16(32), uint32(len(data)), uint16(id))
	}
	return append(res, resource{typeGroupIcon, 1, group.Bytes()}), nil
}

// scale averages the source pixels that each target pixel covers, weighted by
// alpha so that transparent pixels do not darken the edges.
func scale(src image.Image, size int) *image.NRGBA {
	b := src.Bounds()
	in := image.NewNRGBA(image.Rect(0, 0, b.Dx(), b.Dy()))
	draw.Draw(in, in.Bounds(), src, b.Min, draw.Src)

	out := image.NewNRGBA(image.Rect(0, 0, size, size))
	for y := range size {
		for x := range size {
			var r, g, bl, a, n uint64
			for sy := y * b.Dy() / size; sy < (y+1)*b.Dy()/size; sy++ {
				for sx := x * b.Dx() / size; sx < (x+1)*b.Dx()/size; sx++ {
					c := in.NRGBAAt(sx, sy)
					alpha := uint64(c.A)
					r += uint64(c.R) * alpha
					g += uint64(c.G) * alpha
					bl += uint64(c.B) * alpha
					a += alpha
					n++
				}
			}
			if a > 0 {
				out.SetNRGBA(x, y, color.NRGBA{uint8(r / a), uint8(g / a), uint8(bl / a), uint8(a / n)})
			}
		}
	}
	return out
}

// bitmap is the icon form of a 32-bit DIB: twice the height, bottom row first,
// followed by a mask that is all zero because the alpha channel decides.
func bitmap(img *image.NRGBA) []byte {
	size := img.Bounds().Dx()
	var buf bytes.Buffer
	put(&buf, uint32(40), int32(size), int32(size*2), uint16(1), uint16(32), uint32(0), uint32(0), int32(0), int32(0), uint32(0), uint32(0))
	for y := size - 1; y >= 0; y-- {
		for x := range size {
			c := img.NRGBAAt(x, y)
			buf.Write([]byte{c.B, c.G, c.R, c.A})
		}
	}
	buf.Write(make([]byte, (size+31)/32*4*size))
	return buf.Bytes()
}

func versionInfo(nums [4]uint16, version, company, copyright string) []byte {
	ms := uint32(nums[0])<<16 | uint32(nums[1])
	ls := uint32(nums[2])<<16 | uint32(nums[3])

	var fixed bytes.Buffer
	put(&fixed,
		uint32(0xFEEF04BD), uint32(0x00010000), // signature, structure version
		ms, ls, ms, ls, // file version, product version
		uint32(0x3F), uint32(0), // flags mask, flags
		uint32(0x00040004), uint32(1), uint32(0), // Windows NT, application, no subtype
		uint32(0), uint32(0), // no date
	)

	var strs [][]byte
	for _, s := range [][2]string{
		{"CompanyName", company},
		{"FileDescription", "ClinicMS"},
		{"FileVersion", version},
		{"InternalName", "ClinicMS"},
		{"LegalCopyright", copyright},
		{"OriginalFilename", "ClinicMS.exe"},
		{"ProductName", "ClinicMS"},
		{"ProductVersion", version},
	} {
		if s[1] == "" {
			continue
		}
		value := utf16z(s[1])
		strs = append(strs, block(s[0], 1, len(value)/2, value))
	}

	table := block(fmt.Sprintf("%04X%04X", langEnglishUS, codepageUTF16), 1, 0, nil, strs...)
	var translation bytes.Buffer
	put(&translation, uint16(langEnglishUS), uint16(codepageUTF16))

	return block("VS_VERSION_INFO", 0, fixed.Len(), fixed.Bytes(),
		block("StringFileInfo", 1, 0, nil, table),
		block("VarFileInfo", 1, 0, nil, block("Translation", 0, translation.Len(), translation.Bytes())),
	)
}

// block is one node of a version resource. Values and children start on a
// 4-byte boundary; the length leaves out the padding after the node.
func block(key string, kind, valueLen int, value []byte, children ...[]byte) []byte {
	var buf bytes.Buffer
	put(&buf, uint16(0), uint16(valueLen), uint16(kind))
	buf.Write(utf16z(key))
	if len(value) > 0 {
		pad(&buf, 4)
		buf.Write(value)
	}
	for _, c := range children {
		pad(&buf, 4)
		buf.Write(c)
	}
	out := buf.Bytes()
	binary.LittleEndian.PutUint16(out, uint16(len(out)))
	return out
}

func utf16z(s string) []byte {
	var buf bytes.Buffer
	put(&buf, utf16.Encode([]rune(s+"\x00")))
	return buf.Bytes()
}

// coff wraps the resources into an amd64 object file with one .rsrc section.
func coff(res []resource) []byte {
	section, relocs := resourceSection(res)

	const headers = 20 + 40
	relocAt := headers + len(section)
	symbolsAt := relocAt + 10*len(relocs)

	var buf bytes.Buffer
	// File header: amd64, one section, no time stamp, one symbol.
	put(&buf, uint16(0x8664), uint16(1), uint32(0), uint32(symbolsAt), uint32(1), uint16(0), uint16(0))
	// Section header: initialised data, readable.
	buf.WriteString(".rsrc\x00\x00\x00")
	put(&buf, uint32(0), uint32(0), uint32(len(section)), uint32(headers), uint32(relocAt), uint32(0),
		uint16(len(relocs)), uint16(0), uint32(0x40000040))
	buf.Write(section)
	// Each data offset becomes an address relative to the image (ADDR32NB).
	for _, at := range relocs {
		put(&buf, uint32(at), uint32(0), uint16(3))
	}
	// The section symbol, then an empty string table.
	buf.WriteString(".rsrc\x00\x00\x00")
	put(&buf, uint32(0), int16(1), uint16(0), uint8(3), uint8(0))
	put(&buf, uint32(4))
	return buf.Bytes()
}

// resourceSection lays out the type, id and language directories, the data
// entries and the data. It returns the offsets that need relocation.
func resourceSection(res []resource) ([]byte, []int) {
	var kinds []uint32
	byKind := map[uint32][]int{}
	for i, r := range res {
		if len(byKind[r.kind]) == 0 {
			kinds = append(kinds, r.kind)
		}
		byKind[r.kind] = append(byKind[r.kind], i)
	}

	const dirSize, entrySize, dataEntrySize = 16, 8, 16
	const subdir = 0x80000000

	// Where each table starts.
	idDirAt := map[uint32]int{}
	at := dirSize + entrySize*len(kinds)
	for _, k := range kinds {
		idDirAt[k] = at
		at += dirSize + entrySize*len(byKind[k])
	}
	langDirAt := at
	at += len(res) * (dirSize + entrySize)
	dataEntryAt := at
	at += len(res) * dataEntrySize

	var buf bytes.Buffer
	dir := func(entries int) {
		put(&buf, uint32(0), uint32(0), uint16(0), uint16(0), uint16(0), uint16(entries))
	}

	dir(len(kinds))
	for _, k := range kinds {
		put(&buf, k, uint32(idDirAt[k])|subdir)
	}
	for _, k := range kinds {
		dir(len(byKind[k]))
		for _, i := range byKind[k] {
			put(&buf, res[i].id, uint32(langDirAt+i*(dirSize+entrySize))|subdir)
		}
	}
	for i := range res {
		dir(1)
		put(&buf, uint32(langEnglishUS), uint32(dataEntryAt+i*dataEntrySize))
	}

	var relocs []int
	for i, r := range res {
		relocs = append(relocs, dataEntryAt+i*dataEntrySize)
		put(&buf, uint32(at), uint32(len(r.data)), uint32(0), uint32(0))
		at += (len(r.data) + 7) &^ 7
	}
	for _, r := range res {
		buf.Write(r.data)
		pad(&buf, 8)
	}
	return buf.Bytes(), relocs
}

func put(buf *bytes.Buffer, values ...any) {
	for _, v := range values {
		// Writing fixed-size values into a buffer cannot fail.
		_ = binary.Write(buf, binary.LittleEndian, v)
	}
}

func pad(buf *bytes.Buffer, to int) {
	for buf.Len()%to != 0 {
		buf.WriteByte(0)
	}
}
