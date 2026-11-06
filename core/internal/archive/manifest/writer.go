package manifest

import (
	"bufio"
	"bytes"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"hash"
	"io"
	"os"
	"path/filepath"
)

// Sum identifies the bytes of a written file, so the read-back of a snapshot
// can compare them (5.2 step 2).
type Sum struct {
	SHA256 [32]byte
	Size   int64
}

// encode renders one line with its `t` first, newline included.
func encode(l Line) ([]byte, error) {
	l.setT()
	if err := l.check(); err != nil {
		return nil, err
	}
	b, err := json.Marshal(l)
	if err != nil {
		return nil, err
	}
	if bytes.IndexByte(b, '\n') >= 0 || len(b) > MaxLine {
		return nil, invalid("%s line of %d bytes", l.tag(), len(b))
	}
	return append(b, '\n'), nil
}

// fileWriter is the shared part of both writers: a new file, written
// through a buffer and a hash, fsynced with its directory on Close.
type fileWriter struct {
	f    *os.File
	buf  *bufio.Writer
	h    hash.Hash
	size int64
	err  error
	done bool
}

func create(path string) (*fileWriter, error) {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return nil, err
	}
	w := &fileWriter{f: f, h: sha256.New()}
	w.buf = bufio.NewWriterSize(io.MultiWriter(f, w.h), 64<<10)
	return w, nil
}

func (w *fileWriter) write(b []byte) error {
	if w.err != nil {
		return w.err
	}
	if w.done {
		return errors.New("write after close")
	}
	n, err := w.buf.Write(b)
	w.size += int64(n)
	if err != nil {
		w.err = err
	}
	return err
}

func (w *fileWriter) close(trailer []byte) (Sum, error) {
	if w.done {
		return Sum{}, errors.New("closed twice")
	}
	w.done = true
	err := w.err
	if err == nil {
		n, e := w.buf.Write(trailer)
		w.size += int64(n)
		err = e
	}
	if err == nil {
		err = w.buf.Flush()
	}
	if err == nil {
		err = w.f.Sync()
	}
	if cerr := w.f.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		err = syncDir(filepath.Dir(w.f.Name()))
	}
	if err != nil {
		return Sum{}, err
	}
	var s Sum
	copy(s.SHA256[:], w.h.Sum(nil))
	s.Size = w.size
	return s, nil
}

// abort closes and removes an unfinished file.
func (w *fileWriter) abort() {
	if !w.done {
		w.done = true
		_ = w.f.Close()
	}
	_ = os.Remove(w.f.Name())
}

func syncDir(dir string) error {
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	err = d.Sync()
	if cerr := d.Close(); err == nil {
		err = cerr
	}
	return err
}

// Writer writes manifest.jsonl. Lines are validated as they are written, so
// a line the reader would refuse is never written.
type Writer struct {
	fw  *fileWriter
	end End
}

// Create creates path (which must not exist, mode 0600) and writes the
// header.
func Create(path string, h Header) (*Writer, error) {
	b, err := encode(&h)
	if err != nil {
		return nil, err
	}
	fw, err := create(path)
	if err != nil {
		return nil, err
	}
	w := &Writer{fw: fw}
	if err := fw.write(b); err != nil {
		fw.abort()
		return nil, err
	}
	w.end.Lines = 1
	return w, nil
}

// Write appends one line. A header is refused: there is one, written by
// Create.
func (w *Writer) Write(l Line) error {
	if _, ok := l.(*Header); ok {
		return invalid("a second header")
	}
	b, err := encode(l)
	if err != nil {
		return err
	}
	if err := w.fw.write(b); err != nil {
		return err
	}
	w.end.Lines++
	switch l.(type) {
	case *Content:
		w.end.Contents++
	case *Add:
		w.end.Adds++
	default:
		if isEvent(l) {
			w.end.Events++
		}
	}
	return nil
}

// Close writes the trailer, fsyncs the file and its directory, and returns
// the sum of everything written.
func (w *Writer) Close() (Sum, error) {
	end := w.end
	end.T = "end"
	b, err := json.Marshal(&end)
	if err != nil {
		w.fw.abort()
		return Sum{}, err
	}
	s, err := w.fw.close(append(b, '\n'))
	if err != nil {
		w.fw.abort()
		return Sum{}, fmt.Errorf("manifest: %w", err)
	}
	return s, nil
}

// Abort closes and removes an unfinished manifest.
func (w *Writer) Abort() { w.fw.abort() }
