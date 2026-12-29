// Package countio provides a writer that counts the bytes written through it.
package countio

import "io"

// Writer counts bytes written through it to W.
type Writer struct {
	W io.Writer
	N int64
}

func (w *Writer) Write(p []byte) (int, error) {
	n, err := w.W.Write(p)
	w.N += int64(n)
	return n, err
}
