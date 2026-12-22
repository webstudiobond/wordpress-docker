// Package healthcheck provides a zero-dependency FastCGI liveness probe for PHP-FPM Unix domain sockets.
package healthcheck

import (
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"net"
	"strings"
	"time"
)

const (
	// DefaultSocketPath is the Unix domain socket listened on by PHP-FPM.
	DefaultSocketPath = "/var/run/sockets/php/php-fpm.sock"
	// DefaultScriptPath is the PHP-FPM ping endpoint path.
	DefaultScriptPath = "/ping"
	// DefaultExpectedBody is the expected plain-text response body from PHP-FPM ping.
	DefaultExpectedBody = "pong"
	// DefaultTimeout is the default deadline applied to a healthcheck probe.
	DefaultTimeout = 3 * time.Second

	fcgiVersion1      = 1
	fcgiBeginRequest  = 1
	fcgiEndRequest    = 3
	fcgiParams        = 4
	fcgiStdin         = 5
	fcgiStdout        = 6
	fcgiStderr        = 7
	fcgiResponder     = 1
	fcgiHeaderLen     = 8
	fcgiRequestID     = 1
	fcgiMaxContentLen = 0xffff
	maxOutputBytes    = 64 * 1024
)

// Config defines the target socket, script path, expected response body, and timeout for Check.
type Config struct {
	SocketPath   string
	ScriptPath   string
	ExpectedBody string
	Timeout      time.Duration
}

type responseData struct {
	stdout         []byte
	stderr         []byte
	protocolStatus byte
}

type unixDialer interface {
	DialContext(ctx context.Context, network, address string) (net.Conn, error)
}

func defaultCreateDialer() unixDialer {
	return &net.Dialer{}
}

var createDialer = defaultCreateDialer

func defaultDialUnix(ctx context.Context, socketPath string) (net.Conn, error) {
	conn, err := createDialer().DialContext(ctx, "unix", socketPath)
	if err != nil {
		return nil, fmt.Errorf("dialing php-fpm socket %q: %w", socketPath, err)
	}
	return conn, nil
}

var dialUnix = defaultDialUnix

func normalizeConfig(cfg Config) Config {
	if cfg.SocketPath == "" {
		cfg.SocketPath = DefaultSocketPath
	}
	if cfg.ScriptPath == "" {
		cfg.ScriptPath = DefaultScriptPath
	}
	if cfg.ExpectedBody == "" {
		cfg.ExpectedBody = DefaultExpectedBody
	}
	if cfg.Timeout <= 0 {
		cfg.Timeout = DefaultTimeout
	}
	return cfg
}

func appendRecord(dst []byte, recordType byte, content []byte) []byte {
	length := len(content)
	var header [fcgiHeaderLen]byte
	header[0] = fcgiVersion1
	header[1] = recordType
	binary.BigEndian.PutUint16(header[2:4], fcgiRequestID)
	header[4] = byte((length >> 8) & 0xff)
	header[5] = byte(length & 0xff)

	dst = append(dst, header[:]...)
	return append(dst, content...)
}

func appendParamLen(dst []byte, length int) []byte {
	if length < 128 {
		return append(dst, byte(length&0x7f))
	}
	return append(
		dst,
		byte((length>>24)&0x7f)|0x80,
		byte((length>>16)&0xff),
		byte((length>>8)&0xff),
		byte(length&0xff),
	)
}

func encodeParam(dst []byte, name, value string) []byte {
	dst = appendParamLen(dst, len(name))
	dst = appendParamLen(dst, len(value))
	dst = append(dst, name...)
	return append(dst, value...)
}

func buildRequestPayload(scriptPath string) ([]byte, error) {
	var beginBody [8]byte
	binary.BigEndian.PutUint16(beginBody[0:2], fcgiResponder)

	var params []byte
	for _, kv := range [][2]string{
		{"REQUEST_METHOD", "GET"},
		{"SCRIPT_NAME", scriptPath},
		{"SCRIPT_FILENAME", scriptPath},
	} {
		params = encodeParam(params, kv[0], kv[1])
	}

	if len(params) > fcgiMaxContentLen {
		return nil, fmt.Errorf("fastcgi params payload exceeds %d bytes: %d", fcgiMaxContentLen, len(params))
	}

	payload := appendRecord(nil, fcgiBeginRequest, beginBody[:])
	payload = appendRecord(payload, fcgiParams, params)
	payload = appendRecord(payload, fcgiParams, nil)
	return appendRecord(payload, fcgiStdin, nil), nil
}

func appendBounded(dst, chunk []byte, total *int) ([]byte, error) {
	*total += len(chunk)
	if *total > maxOutputBytes {
		return nil, fmt.Errorf("fastcgi response exceeded %d bytes", maxOutputBytes)
	}
	return append(dst, chunk...), nil
}

func handleRecord(resp *responseData, recordType byte, content []byte, total *int) (bool, error) {
	var err error
	switch recordType {
	case fcgiStdout:
		resp.stdout, err = appendBounded(resp.stdout, content, total)
		return false, err
	case fcgiStderr:
		resp.stderr, err = appendBounded(resp.stderr, content, total)
		return false, err
	case fcgiEndRequest:
		if len(content) < 8 {
			return false, fmt.Errorf("truncated fastcgi end request: %d bytes", len(content))
		}
		resp.protocolStatus = content[4]
		return true, nil
	default:
		return false, nil
	}
}

func readResponse(r io.Reader) (responseData, error) {
	var resp responseData
	var header [fcgiHeaderLen]byte
	var totalBytes int

	for {
		if _, err := io.ReadFull(r, header[:]); err != nil {
			return resp, fmt.Errorf("reading fastcgi record header: %w", err)
		}

		contentLen := int(binary.BigEndian.Uint16(header[4:6]))
		paddingLen := int64(header[6])
		content := make([]byte, contentLen)
		if contentLen > 0 {
			if _, err := io.ReadFull(r, content); err != nil {
				return resp, fmt.Errorf("reading fastcgi record payload: %w", err)
			}
		}
		if paddingLen > 0 {
			if _, err := io.CopyN(io.Discard, r, paddingLen); err != nil {
				return resp, fmt.Errorf("discarding fastcgi record padding: %w", err)
			}
		}

		done, err := handleRecord(&resp, header[1], content, &totalBytes)
		if err != nil {
			return resp, err
		}
		if done {
			return resp, nil
		}
	}
}

func splitHeadersBody(stdout []byte) (headers, body string) {
	raw := string(stdout)
	if h, b, ok := strings.Cut(raw, "\r\n\r\n"); ok {
		return h, b
	}
	if h, b, ok := strings.Cut(raw, "\n\n"); ok {
		return h, b
	}
	return "", raw
}

func extractStatusHeader(headers string) string {
	for line := range strings.SplitSeq(headers, "\n") {
		trimmed := strings.TrimSpace(line)
		if len(trimmed) >= 7 && strings.EqualFold(trimmed[:7], "status:") {
			return strings.TrimSpace(trimmed[7:])
		}
	}
	return ""
}

func validateResponse(resp responseData, expectedBody string) error {
	if resp.protocolStatus != 0 {
		return fmt.Errorf("fastcgi protocol error status: %d", resp.protocolStatus)
	}

	headers, body := splitHeadersBody(resp.stdout)
	trimmedBody := strings.TrimSpace(body)
	trimmedStderr := strings.TrimSpace(string(bytes.TrimSpace(resp.stderr)))

	if status := extractStatusHeader(headers); status != "" && !strings.HasPrefix(status, "200") {
		if trimmedStderr != "" {
			return fmt.Errorf("unexpected fastcgi status %q (body: %q, stderr: %q)", status, trimmedBody, trimmedStderr)
		}
		return fmt.Errorf("unexpected fastcgi status %q (body: %q)", status, trimmedBody)
	}

	if trimmedBody != strings.TrimSpace(expectedBody) {
		if trimmedStderr != "" {
			return fmt.Errorf("unexpected fastcgi body %q, want %q (stderr: %q)", trimmedBody, strings.TrimSpace(expectedBody), trimmedStderr)
		}
		return fmt.Errorf("unexpected fastcgi body %q, want %q", trimmedBody, strings.TrimSpace(expectedBody))
	}

	return nil
}

// Check queries PHP-FPM over a FastCGI Unix socket and verifies the expected response body.
func Check(ctx context.Context, cfg Config) (err error) {
	if ctx == nil {
		return errors.New("healthcheck context must not be nil")
	}

	cfg = normalizeConfig(cfg)
	checkCtx, cancel := context.WithTimeout(ctx, cfg.Timeout)
	defer cancel()

	payload, err := buildRequestPayload(cfg.ScriptPath)
	if err != nil {
		return err
	}

	conn, err := dialUnix(checkCtx, cfg.SocketPath)
	if err != nil {
		return err
	}
	defer func() {
		if closeErr := conn.Close(); closeErr != nil && err == nil {
			err = fmt.Errorf("closing php-fpm socket %q: %w", cfg.SocketPath, closeErr)
		}
	}()

	if deadline, ok := checkCtx.Deadline(); ok {
		if setErr := conn.SetDeadline(deadline); setErr != nil {
			return fmt.Errorf("setting socket deadline: %w", setErr)
		}
	}

	if _, writeErr := conn.Write(payload); writeErr != nil {
		return fmt.Errorf("writing fastcgi request: %w", writeErr)
	}

	resp, err := readResponse(conn)
	if err != nil {
		return err
	}

	return validateResponse(resp, cfg.ExpectedBody)
}
