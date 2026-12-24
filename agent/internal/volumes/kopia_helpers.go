package volumes

import (
	"context"
	"fmt"
	"os"
	"path/filepath"

	"github.com/VersoBit/forest/agent/internal/commands"
)

// Check validates a volume reference using the same rules as volume.* commands.
func (s *Service) Check(r Ref) error {
	return s.check(r)
}

// RealPath returns the filesystem path (mapped through hostfs.FS) for an unmapped host path.
func (s *Service) RealPath(hostPath string) string {
	return s.d.FS.P(hostPath)
}

// OpenForSnapshot opens a volume safely, quiesces running containers according to mode (none|pause|stop), and returns
// the opened root, real filesystem path, an idempotent resume callback, and the touched container names.
func (s *Service) OpenForSnapshot(ctx context.Context, r Ref, mode string, st commands.Stream) (*os.Root, string, func(), []string, error) {
	root, hp, err := s.openRoot(ctx, r)
	if err != nil {
		return nil, "", nil, nil, err
	}
	undo, touched, err := s.quiesce(ctx, r, hp, mode, st)
	if err != nil {
		root.Close()
		return nil, "", nil, nil, err
	}
	resumed := false
	resume := func() {
		if !resumed {
			resumed = true
			undo()
		}
	}
	return root, s.d.FS.P(hp), resume, touched, nil
}

// OpenForWrite opens an existing volume root safely for granular file/folder restores without following symlinks.
func (s *Service) OpenForWrite(ctx context.Context, r Ref) (*os.Root, string, error) {
	root, hp, err := s.openRoot(ctx, r)
	if err != nil {
		return nil, "", err
	}
	return root, s.d.FS.P(hp), nil
}

// PrepareEmptyForRestore creates a volume if missing, verifies it is empty (apart from lost+found), checks free space,
// and returns the opened root and real filesystem path.
func (s *Service) PrepareEmptyForRestore(ctx context.Context, r Ref, sizeBytes int64, labels map[string]string, needBytes int64, st commands.Stream) (*os.Root, string, error) {
	if _, err := s.create(ctx, r, sizeBytes, labels, false, st); err != nil {
		return nil, "", err
	}
	root, hp, err := s.openRoot(ctx, r)
	if err != nil {
		return nil, "", err
	}
	ok, err := empty(root)
	if err != nil {
		root.Close()
		return nil, "", err
	}
	if !ok {
		root.Close()
		return nil, "", fmt.Errorf("volume %s is not empty: restores go into a new or empty volume", r.ID)
	}
	realPath := s.d.FS.P(hp)
	if needBytes > 0 {
		if us, err := s.d.StatFS(realPath); err == nil && us.Available < uint64(needBytes) {
			root.Close()
			return nil, "", fmt.Errorf("volume %s has %d bytes free, the snapshot needs %d", r.ID, us.Available, needBytes)
		}
	}
	return root, realPath, nil
}

// CheckDrillRoom verifies the volumes filesystem has room for needBytes and returns the scratch path for drillID.
func (s *Service) CheckDrillRoom(drillID string, needBytes int64) (string, error) {
	if !idRe.MatchString(drillID) {
		return "", payloadErr("invalid drill id %q", drillID)
	}
	if err := s.room(s.d.FS.P(s.d.Root), needBytes, "the drill's scratch directory"); err != nil {
		return "", err
	}
	return s.d.FS.P(filepath.Join(s.d.Root, ".drills", drillID)), nil
}

// Within reports whether got is within tol percent of want (rounded up).
func Within(got, want int64, tol float64) bool {
	return within(got, want, tol)
}
