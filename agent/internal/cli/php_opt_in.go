package cli

// phpOptInVersions are opt-in PHP versions forest init writes when detected, kept separate from the baseline
// supportedPHP list (which remains stable for concurrent version work).
var phpOptInVersions = []string{"8.6"}

func phpVersionOffered(v string) bool {
	return contains(supportedPHP, v) || contains(phpOptInVersions, v)
}
