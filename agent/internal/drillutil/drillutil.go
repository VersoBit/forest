package drillutil

import (
	"fmt"
	"io"
	"math"
	"time"
)

// Check is one drill check's outcome.
type Check struct {
	Name   string `json:"name"`
	Passed bool   `json:"passed"`
	Detail string `json:"detail,omitempty"`
}

// Add records a check's outcome and marks the drill failed when it did not pass.
func Add(checks *[]Check, status *string, name string, passed bool, format string, a ...any) {
	*checks = append(*checks, Check{Name: name, Passed: passed, Detail: fmt.Sprintf(format, a...)})
	if !passed {
		*status = "failed"
	}
}

// Done prints every check and the drill's summary line, recording the elapsed milliseconds since start.
func Done(status string, checks []Check, start time.Time, durationMS *int64, out io.Writer) {
	*durationMS = time.Since(start).Milliseconds()
	for _, c := range checks {
		mark := "ok"
		if !c.Passed {
			mark = "FAILED"
		}
		fmt.Fprintf(out, "%s %s: %s\n", mark, c.Name, c.Detail)
	}
	fmt.Fprintf(out, "drill %s in %s\n", status, time.Duration(*durationMS)*time.Millisecond)
}

// Within reports whether got is within tol percent of want (rounded up: a small table may differ by one row).
func Within(got, want int64, tol float64) bool {
	allowed := int64(math.Ceil(float64(want) * tol / 100))
	d := got - want
	if d < 0 {
		d = -d
	}
	return d <= allowed
}
