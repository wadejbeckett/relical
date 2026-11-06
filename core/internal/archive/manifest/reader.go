package manifest

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"io"
)

// lineReader yields one line at a time, at most MaxLine bytes. A last line
// without its newline is reported as ErrTruncated: every writer ends each
// line with one.
type lineReader struct {
	r    *bufio.Reader
	buf  []byte
	n    int
	last []byte
}

func newLineReader(r io.Reader) *lineReader {
	return &lineReader{r: bufio.NewReaderSize(r, 64<<10)}
}

// next returns the next line without its newline, or io.EOF at a clean end.
// The slice is valid until the next call.
func (lr *lineReader) next() ([]byte, error) {
	lr.buf = lr.buf[:0]
	for {
		chunk, err := lr.r.ReadSlice('\n')
		lr.buf = append(lr.buf, chunk...)
		if len(lr.buf) > MaxLine+1 {
			return nil, invalid("line %d is longer than %d bytes", lr.n+1, MaxLine)
		}
		if err == nil {
			lr.n++
			return lr.buf[:len(lr.buf)-1], nil
		}
		if errors.Is(err, bufio.ErrBufferFull) {
			continue
		}
		if errors.Is(err, io.EOF) {
			if len(lr.buf) == 0 {
				return nil, io.EOF
			}
			return nil, ErrTruncated
		}
		return nil, err
	}
}

// peekTag reads the `t` of a line.
func peekTag(b []byte) (string, error) {
	var t struct {
		T string `json:"t"`
	}
	if err := json.Unmarshal(b, &t); err != nil {
		return "", invalid("not a JSON object: %v", err)
	}
	return t.T, nil
}

// decodeStrict decodes one JSON object into v, refusing unknown fields and
// trailing data.
func decodeStrict(b []byte, v any) error {
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return invalid("%v", err)
	}
	if dec.More() {
		return invalid("data after the object")
	}
	return nil
}

func decodeLine(b []byte) (Line, *End, error) {
	t, err := peekTag(b)
	if err != nil {
		return nil, nil, err
	}
	if t == "end" {
		var e End
		if err := decodeStrict(b, &e); err != nil {
			return nil, nil, err
		}
		return nil, &e, nil
	}
	l := newLine(t)
	if l == nil {
		return nil, nil, invalid("unknown line type %q", t)
	}
	if err := decodeStrict(b, l); err != nil {
		return nil, nil, err
	}
	if err := l.check(); err != nil {
		return nil, nil, err
	}
	return l, nil, nil
}

// Read streams a manifest. fn sees the header first and then every other
// line, in order, as it is read; the header and the trailer are returned.
// Only when Read returns nil has the trailer been checked: a caller
// applying lines as they come must undo them (for example by rolling back
// its transaction) when Read fails. A manifest cut short returns
// ErrTruncated.
func Read(r io.Reader, fn func(Line) error) (*Header, *End, error) {
	lr := newLineReader(r)
	b, err := lr.next()
	if errors.Is(err, io.EOF) {
		return nil, nil, ErrTruncated
	}
	if err != nil {
		return nil, nil, err
	}
	first, _, err := decodeLine(b)
	if err != nil {
		return nil, nil, err
	}
	h, ok := first.(*Header)
	if !ok {
		return nil, nil, invalid("the first line is not a header")
	}
	if fn != nil {
		if err := fn(h); err != nil {
			return h, nil, err
		}
	}
	var got End
	got.Lines = 1
	for {
		b, err := lr.next()
		if errors.Is(err, io.EOF) {
			return h, nil, ErrTruncated
		}
		if err != nil {
			return h, nil, err
		}
		l, end, err := decodeLine(b)
		if err != nil {
			return h, nil, err
		}
		if end != nil {
			if *end != (End{T: "end", Lines: got.Lines, Contents: got.Contents, Adds: got.Adds, Events: got.Events}) {
				return h, nil, ErrTruncated
			}
			if _, err := lr.next(); !errors.Is(err, io.EOF) {
				return h, nil, ErrTruncated
			}
			return h, end, nil
		}
		if _, dup := l.(*Header); dup {
			return h, nil, invalid("a second header at line %d", lr.n)
		}
		got.Lines++
		switch l.(type) {
		case *Content:
			got.Contents++
		case *Add:
			got.Adds++
		default:
			if isEvent(l) {
				got.Events++
			}
		}
		if fn != nil {
			if err := fn(l); err != nil {
				return h, nil, err
			}
		}
	}
}

// ReadHeader reads only the first line.
func ReadHeader(r io.Reader) (*Header, error) {
	b, err := newLineReader(r).next()
	if errors.Is(err, io.EOF) {
		return nil, ErrTruncated
	}
	if err != nil {
		return nil, err
	}
	l, _, err := decodeLine(b)
	if err != nil {
		return nil, err
	}
	h, ok := l.(*Header)
	if !ok {
		return nil, invalid("the first line is not a header")
	}
	return h, nil
}
