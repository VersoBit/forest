package presign

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"strings"
)

// Upload PUTs file to rawURL with headers, returning the URL without its query string (the signature). Errors never
// carry a presigned URL's query string.
func Upload(ctx context.Context, client *http.Client, file string, size int64, rawURL string, headers map[string]string) (string, error) {
	f, err := os.Open(file)
	if err != nil {
		return "", err
	}
	defer f.Close()
	req, err := http.NewRequestWithContext(ctx, http.MethodPut, rawURL, f)
	if err != nil {
		return "", errors.New("invalid destination url")
	}
	req.ContentLength = size
	req.Header.Set("Content-Type", "application/octet-stream")
	for k, v := range headers {
		req.Header.Set(k, v)
	}
	resp, err := client.Do(req)
	if err != nil {
		return "", Redact(err)
	}
	defer resp.Body.Close()
	if resp.StatusCode/100 != 2 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return "", fmt.Errorf("%s: %s", resp.Status, b)
	}
	return StripQuery(rawURL), nil
}

// StripQuery returns raw without its query string (the signature), or "" when it is not a valid URL.
func StripQuery(raw string) string {
	u, err := url.Parse(raw)
	if err != nil {
		return ""
	}
	u.RawQuery = ""
	return u.String()
}

// Redact strips the query string (signature) from url errors; a malformed URL (one that does not parse) is
// cleared entirely so its query/signature can never leak through the error message.
func Redact(err error) error {
	var ue *url.Error
	if errors.As(err, &ue) {
		raw := ue.URL
		if u, perr := url.Parse(raw); perr == nil {
			u.RawQuery = ""
			ue.URL = u.String()
		} else {
			ue.URL = ""
			if raw != "" && ue.Err != nil && strings.Contains(ue.Err.Error(), raw) {
				ue.Err = errors.New("invalid URL")
			}
		}
	}
	return err
}
