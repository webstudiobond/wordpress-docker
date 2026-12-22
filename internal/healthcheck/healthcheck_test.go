package healthcheck

import (
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"io"
	"net"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

type failingConn struct {
	net.Conn
	writeErr    error
	closeErr    error
	deadlineErr error
}

func (c *failingConn) Write(p []byte) (int, error) {
	if c.writeErr != nil {
		return 0, c.writeErr
	}
	return c.Conn.Write(p)
}

func (c *failingConn) Close() error {
	var innerErr error
	if c.Conn != nil {
		innerErr = c.Conn.Close()
	}
	if c.closeErr != nil {
		return c.closeErr
	}
	return innerErr
}

func (c *failingConn) SetDeadline(t time.Time) error {
	if c.deadlineErr != nil {
		return c.deadlineErr
	}
	return c.Conn.SetDeadline(t)
}

func writeMockRecord(w io.Writer, recordType byte, content []byte, paddingLen byte) error {
	length := len(content)
	if length > fcgiMaxContentLen {
		return errors.New("mock record content exceeds max length")
	}

	var header [fcgiHeaderLen]byte
	header[0] = fcgiVersion1
	header[1] = recordType
	binary.BigEndian.PutUint16(header[2:4], fcgiRequestID)
	header[4] = byte((length >> 8) & 0xff)
	header[5] = byte(length & 0xff)
	header[6] = paddingLen

	if _, err := w.Write(header[:]); err != nil {
		return err
	}
	if length > 0 {
		if _, err := w.Write(content); err != nil {
			return err
		}
	}
	if paddingLen > 0 {
		pad := make([]byte, paddingLen)
		if _, err := w.Write(pad); err != nil {
			return err
		}
	}
	return nil
}

func writeMockBytes(w io.Writer, data []byte) error {
	_, err := w.Write(data)
	return err
}

func consumeMockRequest(r io.Reader) error {
	var header [fcgiHeaderLen]byte
	for {
		if _, err := io.ReadFull(r, header[:]); err != nil {
			return err
		}
		contentLen := int(binary.BigEndian.Uint16(header[4:6]))
		paddingLen := int64(header[6])
		if contentLen > 0 {
			if _, err := io.CopyN(io.Discard, r, int64(contentLen)); err != nil {
				return err
			}
		}
		if paddingLen > 0 {
			if _, err := io.CopyN(io.Discard, r, paddingLen); err != nil {
				return err
			}
		}
		if header[1] == fcgiStdin && contentLen == 0 {
			return nil
		}
	}
}

func runMockFCGIPipe(t *testing.T, handler func(conn net.Conn)) {
	t.Helper()
	oldDial := dialUnix
	dialUnix = func(_ context.Context, _ string) (net.Conn, error) {
		clientConn, serverConn := net.Pipe()
		go func() {
			defer func() {
				if closeErr := serverConn.Close(); closeErr != nil {
					return
				}
			}()
			handler(serverConn)
		}()
		return clientConn, nil
	}
	t.Cleanup(func() {
		dialUnix = oldDial
	})
}

func endRequestBody(protocolStatus byte) []byte {
	body := make([]byte, 8)
	body[4] = protocolStatus
	return body
}

type mockRec struct {
	data    []byte
	recType byte
	pad     byte
}

func writeMockSeq(conn net.Conn, records ...mockRec) {
	for _, rec := range records {
		if err := writeMockRecord(conn, rec.recType, rec.data, rec.pad); err != nil {
			return
		}
	}
}

func writeRawSeq(conn net.Conn, chunks ...[]byte) {
	for _, chunk := range chunks {
		if err := writeMockBytes(conn, chunk); err != nil {
			return
		}
	}
}

func TestCheck_Responses(t *testing.T) {
	longPath := "/" + strings.Repeat("a", 140)
	oversized := bytes.Repeat([]byte("x"), maxOutputBytes+1)

	tests := []struct {
		writeResp   func(conn net.Conn)
		name        string
		scriptPath  string
		expectBody  string
		wantErrText string
		timeout     time.Duration
	}{
		{
			name: "valid crlf response",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("Content-Type: text/plain\r\n\r\npong\n")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
		},
		{
			name: "valid lf only response",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("Content-Type: text/plain\n\npong")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
		},
		{
			name: "valid raw body without headers",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("pong")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
		},
		{
			name:       "chunked stdout with padding and unknown record type",
			scriptPath: longPath,
			expectBody: "SMOKE_OK",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: 9, data: []byte("ignored")},
					mockRec{recType: fcgiStdout, data: []byte("Status: 200 OK\r\n\r\nSMO"), pad: 3},
					mockRec{recType: fcgiStdout, data: []byte("KE_OK\n"), pad: 2},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
		},
		{
			name: "body mismatch without stderr",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("Content-Type: text/plain\r\n\r\nbad")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
			wantErrText: "unexpected fastcgi body",
		},
		{
			name: "body mismatch with stderr",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("Content-Type: text/plain\r\n\r\nfail")},
					mockRec{recType: fcgiStderr, data: []byte("fatal error")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
			wantErrText: "fatal error",
		},
		{
			name: "non-200 status without stderr",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("Status: 500 Internal Server Error\r\n\r\nerr")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
			wantErrText: "unexpected fastcgi status",
		},
		{
			name: "non-200 status with stderr",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: []byte("Status: 503 Unavailable\r\n\r\nerr")},
					mockRec{recType: fcgiStderr, data: []byte("pool busy")},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
			wantErrText: "pool busy",
		},
		{
			name: "nonzero protocol status",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn, mockRec{recType: fcgiEndRequest, data: endRequestBody(3)})
			},
			wantErrText: "protocol error status: 3",
		},
		{
			name: "truncated end request",
			writeResp: func(conn net.Conn) {
				writeMockSeq(conn, mockRec{recType: fcgiEndRequest, data: []byte{0, 0}})
			},
			wantErrText: "truncated fastcgi end request",
		},
		{
			name: "truncated header",
			writeResp: func(conn net.Conn) {
				writeRawSeq(conn, []byte{1, 2, 3})
			},
			wantErrText: "reading fastcgi record header",
		},
		{
			name: "truncated payload",
			writeResp: func(conn net.Conn) {
				var header [fcgiHeaderLen]byte
				header[0] = fcgiVersion1
				header[1] = fcgiStdout
				binary.BigEndian.PutUint16(header[4:6], 10)
				writeRawSeq(conn, header[:], []byte("short"))
			},
			wantErrText: "reading fastcgi record payload",
		},
		{
			name: "truncated padding",
			writeResp: func(conn net.Conn) {
				var header [fcgiHeaderLen]byte
				header[0] = fcgiVersion1
				header[1] = fcgiStdout
				binary.BigEndian.PutUint16(header[4:6], 2)
				header[6] = 5
				writeRawSeq(conn, header[:], []byte("ok"))
			},
			wantErrText: "discarding fastcgi record padding",
		},
		{
			name: "oversized response rejected",
			writeResp: func(conn net.Conn) {
				half := len(oversized) / 2
				writeMockSeq(conn,
					mockRec{recType: fcgiStdout, data: oversized[:half]},
					mockRec{recType: fcgiStdout, data: oversized[half:]},
					mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
				)
			},
			wantErrText: "exceeded",
		},
		{
			name:    "timeout exceeded",
			timeout: 80 * time.Millisecond,
			writeResp: func(_ net.Conn) {
				time.Sleep(250 * time.Millisecond)
			},
			wantErrText: "reading fastcgi record header",
		},
	}

	for _, tc := range tests {
		t.Run(tc.name, func(t *testing.T) {
			runMockFCGIPipe(t, func(conn net.Conn) {
				if err := consumeMockRequest(conn); err != nil {
					return
				}
				tc.writeResp(conn)
			})

			err := Check(context.Background(), Config{
				SocketPath:   "mock.sock",
				ScriptPath:   tc.scriptPath,
				ExpectedBody: tc.expectBody,
				Timeout:      tc.timeout,
			})
			if tc.wantErrText == "" {
				if err != nil {
					t.Fatalf("expected nil error, got %v", err)
				}
				return
			}
			if err == nil || !strings.Contains(err.Error(), tc.wantErrText) {
				t.Fatalf("expected error containing %q, got %v", tc.wantErrText, err)
			}
		})
	}
}

func TestCheck_NilContextAndMissingSocket(t *testing.T) {
	var nilCtx context.Context
	if err := Check(nilCtx, Config{}); err == nil {
		t.Fatal("expected error for nil context")
	}

	err := Check(context.Background(), Config{
		SocketPath: filepath.Join(t.TempDir(), "missing.sock"),
		Timeout:    time.Second,
	})
	if err == nil || !strings.Contains(err.Error(), "dialing php-fpm socket") {
		t.Fatalf("expected dial error, got %v", err)
	}
}

func TestCheck_ConnectionErrors(t *testing.T) {
	validResp := func(t *testing.T) net.Conn {
		t.Helper()
		clientConn, serverConn := net.Pipe()
		go func() {
			defer func() {
				if closeErr := serverConn.Close(); closeErr != nil {
					return
				}
			}()
			if err := consumeMockRequest(serverConn); err != nil {
				return
			}
			writeMockSeq(serverConn,
				mockRec{recType: fcgiStdout, data: []byte("Content-Type: text/plain\r\n\r\npong")},
				mockRec{recType: fcgiEndRequest, data: endRequestBody(0)},
			)
		}()
		return clientConn
	}

	tests := []struct {
		wrap        func(net.Conn) net.Conn
		name        string
		wantErrText string
	}{
		{
			name: "set deadline error",
			wrap: func(c net.Conn) net.Conn {
				return &failingConn{Conn: c, deadlineErr: errors.New("deadline failed")}
			},
			wantErrText: "setting socket deadline",
		},
		{
			name: "write error",
			wrap: func(c net.Conn) net.Conn {
				return &failingConn{Conn: c, writeErr: errors.New("write failed")}
			},
			wantErrText: "writing fastcgi request",
		},
		{
			name: "close error propagated on success",
			wrap: func(c net.Conn) net.Conn {
				return &failingConn{Conn: c, closeErr: errors.New("close failed")}
			},
			wantErrText: "closing php-fpm socket",
		},
	}

	for _, tc := range tests {
		t.Run(tc.name, func(t *testing.T) {
			oldDial := dialUnix
			dialUnix = func(_ context.Context, _ string) (net.Conn, error) {
				return tc.wrap(validResp(t)), nil
			}
			t.Cleanup(func() {
				dialUnix = oldDial
			})

			err := Check(context.Background(), Config{SocketPath: "mock.sock"})
			if err == nil || !strings.Contains(err.Error(), tc.wantErrText) {
				t.Fatalf("expected error containing %q, got %v", tc.wantErrText, err)
			}
		})
	}
}

type stubDialer struct {
	conn net.Conn
	err  error
}

func (d stubDialer) DialContext(_ context.Context, _, _ string) (net.Conn, error) {
	return d.conn, d.err
}

func TestNormalizeConfig_Defaults(t *testing.T) {
	got := normalizeConfig(Config{})
	if got.SocketPath != DefaultSocketPath {
		t.Fatalf("SocketPath = %q, want %q", got.SocketPath, DefaultSocketPath)
	}
	if got.ScriptPath != DefaultScriptPath {
		t.Fatalf("ScriptPath = %q, want %q", got.ScriptPath, DefaultScriptPath)
	}
	if got.ExpectedBody != DefaultExpectedBody {
		t.Fatalf("ExpectedBody = %q, want %q", got.ExpectedBody, DefaultExpectedBody)
	}
	if got.Timeout != DefaultTimeout {
		t.Fatalf("Timeout = %v, want %v", got.Timeout, DefaultTimeout)
	}
}

func TestDefaultDialUnix_Success(t *testing.T) {
	clientConn, serverConn := net.Pipe()
	t.Cleanup(func() {
		if err := serverConn.Close(); err != nil {
			t.Logf("server close error: %v", err)
		}
	})

	oldFactory := createDialer
	createDialer = func() unixDialer {
		return stubDialer{conn: clientConn}
	}
	t.Cleanup(func() {
		createDialer = oldFactory
	})

	conn, err := defaultDialUnix(context.Background(), "mock.sock")
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if closeErr := conn.Close(); closeErr != nil {
		t.Fatalf("unexpected close error: %v", closeErr)
	}
}

func TestCheck_OversizedScriptPath(t *testing.T) {
	err := Check(context.Background(), Config{
		ScriptPath: strings.Repeat("x", fcgiMaxContentLen),
	})
	if err == nil || !strings.Contains(err.Error(), "params payload exceeds") {
		t.Fatalf("expected oversized params error, got %v", err)
	}
}

func TestEncodingHelpers_Bounds(t *testing.T) {
	encodedShort := encodeParam(nil, "k", "v")
	if len(encodedShort) != 4 {
		t.Fatalf("expected 4 bytes for short param, got %d", len(encodedShort))
	}
	longKey := strings.Repeat("k", 200)
	encodedLong := encodeParam(nil, longKey, "val")
	if len(encodedLong) != 4+1+len(longKey)+3 {
		t.Fatalf("unexpected encoded length for long param: %d", len(encodedLong))
	}
	if _, err := buildRequestPayload(strings.Repeat("x", fcgiMaxContentLen)); err == nil {
		t.Fatal("expected error for oversized request payload")
	}
}
