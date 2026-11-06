package dovecot

import "testing"

// Vectors: RFC 3501 5.1.3, the lab (Träger is ".Tr&AOQ-ger" on 2.3, Q2)
// and the 0.2.1 e2e (R&D is stored as "R&-D").
func TestMUTF7Vectors(t *testing.T) {
	for in, want := range map[string]string{
		"Träger": "Tr&AOQ-ger", "R&D": "R&-D", "Entwürfe": "Entw&APw-rfe", "A&B": "A&-B", "日本語": "&ZeVnLIqe-",
		"plain": "plain", "Projekte.Übersicht": "Projekte.&ANw-bersicht", "&": "&-", "": "", "~peter/mail/台北/日本語": "~peter/mail/&U,BTFw-/&ZeVnLIqe-",
	} {
		if got := EncodeMUTF7(in); got != want {
			t.Errorf("EncodeMUTF7(%q) = %q, want %q", in, got, want)
		}
		if got, ok := DecodeMUTF7(want); !ok || got != in {
			t.Errorf("DecodeMUTF7(%q) = %q, %v, want %q", want, got, ok, in)
		}
	}
	// Not modified UTF-7: unterminated, not base64, bits left over,
	// printable ASCII encoded, two runs side by side, raw non-ASCII.
	for _, bad := range []string{"&", "&AOQ", "Tr&AOQ", "&Zm9v-", "&-x&", "&AOQ-&APw-", "&A*Q-", "Träger", "a\x01b"} {
		if got, ok := DecodeMUTF7(bad); ok {
			t.Errorf("DecodeMUTF7(%q) = %q, accepted", bad, got)
		}
	}
}
