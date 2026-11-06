package dovecot

import (
	"strings"
	"unicode"
	"unicode/utf16"
)

// EncodeMUTF7 encodes s as IMAP modified UTF-7 (RFC 3501 5.1.3), as
// Dovecot names non-ASCII folders on disk: printable ASCII stays, "&"
// becomes "&-", anything else is UTF-16BE in modified base64 between "&"
// and "-".
func EncodeMUTF7(s string) string {
	const b64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+,"
	var out strings.Builder
	var run []rune
	flush := func() {
		if len(run) == 0 {
			return
		}
		var b []byte
		for _, u := range utf16.Encode(run) {
			b = append(b, byte(u>>8), byte(u))
		}
		out.WriteByte('&')
		for i := 0; i < len(b); i += 3 {
			var n uint32
			k := len(b) - i
			if k > 3 {
				k = 3
			}
			for j := 0; j < 3; j++ {
				n <<= 8
				if j < k {
					n |= uint32(b[i+j])
				}
			}
			for j := 0; j < k+1; j++ {
				out.WriteByte(b64[(n>>(18-6*j))&63])
			}
		}
		out.WriteByte('-')
		run = nil
	}
	for _, r := range s {
		switch {
		case r == '&':
			flush()
			out.WriteString("&-")
		case r >= 0x20 && r <= 0x7e:
			flush()
			out.WriteRune(r)
		default:
			run = append(run, r)
		}
	}
	flush()
	return out.String()
}

// DecodeMUTF7 decodes IMAP modified UTF-7 (RFC 3501 5.1.3), the reverse
// of EncodeMUTF7. It reports false for a string that is not valid
// modified UTF-7, including a base64 run that encodes printable ASCII or
// follows another run directly, which Dovecot does not decode either.
func DecodeMUTF7(s string) (string, bool) {
	const b64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+,"
	var out strings.Builder
	runEnd := -1 // the index just after the last base64 run
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c < 0x20 || c > 0x7e {
			return "", false
		}
		if c != '&' {
			out.WriteByte(c)
			continue
		}
		end := strings.IndexByte(s[i+1:], '-')
		if end < 0 {
			return "", false
		}
		run := s[i+1 : i+1+end]
		start := i
		i += end + 1
		if run == "" {
			out.WriteByte('&')
			continue
		}
		if start == runEnd {
			return "", false // two runs side by side are one run
		}
		runEnd = i + 1
		var bits, n uint32
		var b []byte
		for j := 0; j < len(run); j++ {
			v := strings.IndexByte(b64, run[j])
			if v < 0 {
				return "", false
			}
			bits = bits<<6 | uint32(v)
			n += 6
			if n >= 8 {
				n -= 8
				b = append(b, byte(bits>>n))
				bits &= 1<<n - 1
			}
		}
		if bits != 0 || len(b) == 0 || len(b)%2 != 0 {
			return "", false
		}
		u := make([]uint16, len(b)/2)
		for j := range u {
			u[j] = uint16(b[2*j])<<8 | uint16(b[2*j+1])
		}
		for _, r := range utf16.Decode(u) {
			// RFC 3501 5.1.3: a printable ASCII character always stands
			// for itself, and Dovecot refuses a name that encodes one.
			if r == unicode.ReplacementChar || (r >= 0x20 && r <= 0x7e) {
				return "", false
			}
			out.WriteRune(r)
		}
	}
	return out.String(), true
}
