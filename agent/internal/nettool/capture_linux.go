package nettool

import (
	"os"
	"syscall"

	"golang.org/x/sys/unix"
)

// pollablePTY re-wraps a creack/pty master onto a non-blocking fd registered with Go's runtime poller:
// creack/pty calls f.Fd() during StartWithAttrs, putting f into blocking mode where f.Close() cannot
// interrupt a blocked Read on Linux when a grandchild still holds the PTY slave open.
func pollablePTY(f *os.File) *os.File {
	dupFD, err := unix.FcntlInt(f.Fd(), unix.F_DUPFD_CLOEXEC, 0)
	if err != nil {
		return f
	}
	if err := unix.SetNonblock(dupFD, true); err != nil {
		_ = unix.Close(dupFD)
		return f
	}
	name := f.Name()
	_ = f.Close()
	return os.NewFile(uintptr(dupFD), name)
}

// captureSysProcAttr: tcpdump gets its own process group and dies with the agent.
func captureSysProcAttr() *syscall.SysProcAttr {
	return &syscall.SysProcAttr{Setpgid: true, Pdeathsig: syscall.SIGKILL}
}

// waitExitedNoReap blocks until pid exited without reaping it: the zombie keeps the pid (and its process group id)
// from being reused until cmd.Wait reaps it.
func waitExitedNoReap(pid int) {
	var info unix.Siginfo
	for {
		if err := unix.Waitid(unix.P_PID, pid, &info, unix.WEXITED|unix.WNOWAIT, nil); err != unix.EINTR {
			return
		}
	}
}
