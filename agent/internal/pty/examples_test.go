package pty

import (
	"os"
	"path/filepath"
	"testing"

	"github.com/VersoBit/forest/agent/internal/commands"
)

func decode[P any](b []byte) error {
	_, err := commands.Decode[P](b)
	return err
}

// TestContractExamplesDecode ensures the schema example payloads decode strictly into executor types.
func TestContractExamplesDecode(t *testing.T) {
	for typ, fn := range map[string]func([]byte) error{
		"terminal.open": decode[OpenPayload], "terminal.input": decode[InputPayload], "terminal.resize": decode[ResizePayload], "terminal.close": decode[ClosePayload],
	} {
		b, err := os.ReadFile(filepath.Join("..", "..", "testdata", "command-examples", typ+".json"))
		if err != nil {
			t.Fatal(err)
		}
		if err := fn(b); err != nil {
			t.Errorf("%s: %v", typ, err)
		}
	}
}
