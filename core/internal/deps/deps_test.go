// Package deps holds no code. Its test imports every third-party module the
// core vendors and makes one real call into each, so `go mod tidy` keeps
// them and a build from the vendor tree proves they compile with the
// pinned Go toolchain (1.22) and work, before any feature depends on them.
package deps

import (
	"bytes"
	"io"
	"path/filepath"
	"testing"

	"filippo.io/age"
	bolt "go.etcd.io/bbolt"
)

func TestBboltStoresAndReadsBackAValue(t *testing.T) {
	path := filepath.Join(t.TempDir(), "index.db")
	db, err := bolt.Open(path, 0o600, nil)
	if err != nil {
		t.Fatalf("open: %v", err)
	}
	defer db.Close()

	if err := db.Update(func(tx *bolt.Tx) error {
		b, err := tx.CreateBucketIfNotExists([]byte("messages"))
		if err != nil {
			return err
		}
		return b.Put([]byte("alice@example.test"), []byte("42"))
	}); err != nil {
		t.Fatalf("update: %v", err)
	}

	var got []byte
	if err := db.View(func(tx *bolt.Tx) error {
		got = append([]byte(nil), tx.Bucket([]byte("messages")).Get([]byte("alice@example.test"))...)
		return nil
	}); err != nil {
		t.Fatalf("view: %v", err)
	}
	if string(got) != "42" {
		t.Fatalf("read back %q, want %q", got, "42")
	}
}

func TestAgeEncryptsAndDecryptsWithAnX25519Identity(t *testing.T) {
	id, err := age.GenerateX25519Identity()
	if err != nil {
		t.Fatalf("generate identity: %v", err)
	}
	plain := []byte("the archive key for u000000-sub1")

	var sealed bytes.Buffer
	w, err := age.Encrypt(&sealed, id.Recipient())
	if err != nil {
		t.Fatalf("encrypt: %v", err)
	}
	if _, err := w.Write(plain); err != nil {
		t.Fatalf("write: %v", err)
	}
	if err := w.Close(); err != nil {
		t.Fatalf("close: %v", err)
	}
	if bytes.Contains(sealed.Bytes(), plain) {
		t.Fatal("the sealed output holds the plain text")
	}

	r, err := age.Decrypt(&sealed, id)
	if err != nil {
		t.Fatalf("decrypt: %v", err)
	}
	got, err := io.ReadAll(r)
	if err != nil {
		t.Fatalf("read: %v", err)
	}
	if !bytes.Equal(got, plain) {
		t.Fatalf("decrypted %q, want %q", got, plain)
	}

	other, err := age.GenerateX25519Identity()
	if err != nil {
		t.Fatalf("generate second identity: %v", err)
	}
	var sealed2 bytes.Buffer
	w2, err := age.Encrypt(&sealed2, id.Recipient())
	if err != nil {
		t.Fatalf("encrypt again: %v", err)
	}
	if _, err := w2.Write(plain); err != nil {
		t.Fatalf("write again: %v", err)
	}
	if err := w2.Close(); err != nil {
		t.Fatalf("close again: %v", err)
	}
	if _, err := age.Decrypt(&sealed2, other); err == nil {
		t.Fatal("a different identity decrypted the message")
	}
}
