package index

import (
	"encoding/binary"
	"errors"
	"fmt"
)

// The value encodings are fixed binary structs, big-endian, versioned by
// meta.schema. Strings and lists carry a u32 length in front.

type enc struct{ b []byte }

func (e *enc) u8(v uint8)   { e.b = append(e.b, v) }
func (e *enc) u16(v uint16) { e.b = binary.BigEndian.AppendUint16(e.b, v) }
func (e *enc) u32(v uint32) { e.b = binary.BigEndian.AppendUint32(e.b, v) }
func (e *enc) u64(v uint64) { e.b = binary.BigEndian.AppendUint64(e.b, v) }
func (e *enc) i64(v int64)  { e.u64(uint64(v)) }
func (e *enc) bool(v bool) {
	if v {
		e.u8(1)
	} else {
		e.u8(0)
	}
}
func (e *enc) raw(v []byte) { e.b = append(e.b, v...) }
func (e *enc) str(s string) {
	e.u32(uint32(len(s)))
	e.b = append(e.b, s...)
}
func (e *enc) strs(l []string) {
	e.u32(uint32(len(l)))
	for _, s := range l {
		e.str(s)
	}
}
func (e *enc) u32s(l []uint32) {
	e.u32(uint32(len(l)))
	for _, v := range l {
		e.u32(v)
	}
}

// errCorrupt reports a value that does not decode: the file was written by
// something else, or damaged.
var errCorrupt = errors.New("archive index: a stored value does not decode")

type dec struct {
	b   []byte
	err error
}

func (d *dec) take(n int) []byte {
	if d.err != nil {
		return nil
	}
	if n < 0 || len(d.b) < n {
		d.err = errCorrupt
		return nil
	}
	v := d.b[:n]
	d.b = d.b[n:]
	return v
}

func (d *dec) u8() uint8 {
	if v := d.take(1); v != nil {
		return v[0]
	}
	return 0
}
func (d *dec) u16() uint16 {
	if v := d.take(2); v != nil {
		return binary.BigEndian.Uint16(v)
	}
	return 0
}
func (d *dec) u32() uint32 {
	if v := d.take(4); v != nil {
		return binary.BigEndian.Uint32(v)
	}
	return 0
}
func (d *dec) u64() uint64 {
	if v := d.take(8); v != nil {
		return binary.BigEndian.Uint64(v)
	}
	return 0
}
func (d *dec) i64() int64 { return int64(d.u64()) }
func (d *dec) bool() bool {
	v := d.u8()
	if v > 1 && d.err == nil {
		d.err = errCorrupt
	}
	return v == 1
}
func (d *dec) fixed(dst []byte) {
	if v := d.take(len(dst)); v != nil {
		copy(dst, v)
	}
}
func (d *dec) str() string {
	n := d.u32()
	if d.err != nil || uint64(n) > uint64(len(d.b)) {
		d.err = errCorrupt
		return ""
	}
	return string(d.take(int(n)))
}
func (d *dec) strs() []string {
	n := d.u32()
	if d.err != nil || uint64(n)*4 > uint64(len(d.b)) {
		d.err = errCorrupt
		return nil
	}
	l := make([]string, 0, n)
	for i := uint32(0); i < n && d.err == nil; i++ {
		l = append(l, d.str())
	}
	return l
}
func (d *dec) u32s() []uint32 {
	n := d.u32()
	if d.err != nil || uint64(n)*4 > uint64(len(d.b)) {
		d.err = errCorrupt
		return nil
	}
	l := make([]uint32, 0, n)
	for i := uint32(0); i < n; i++ {
		l = append(l, d.u32())
	}
	return l
}

// done returns the decode error, or errCorrupt when bytes are left over.
func (d *dec) done(what string) error {
	if d.err == nil && len(d.b) != 0 {
		d.err = errCorrupt
	}
	if d.err != nil {
		return fmt.Errorf("%w (%s)", d.err, what)
	}
	return nil
}

func u32key(v uint32) []byte { return binary.BigEndian.AppendUint32(nil, v) }
