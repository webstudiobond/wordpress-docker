// Package main provides the wp-guard command-line utility for WordPress core synchronization and security.
package main

import (
	"bufio"
	"context"
	"flag"
	"fmt"
	"io"
	"os"
	"os/signal"
	"strconv"
	"strings"
	"syscall"

	"github.com/webstudiobond/wp-guard/internal/healthcheck"
	"github.com/webstudiobond/wp-guard/internal/manifest"
	"github.com/webstudiobond/wp-guard/internal/superadmin"
	"github.com/webstudiobond/wp-guard/internal/syncer"
)

func printMsg(w io.Writer, format string, a ...any) {
	if _, err := fmt.Fprintf(w, format, a...); err != nil {
		return
	}
}

func printLine(w io.Writer, a ...any) {
	if _, err := fmt.Fprintln(w, a...); err != nil {
		return
	}
}

const (
	defaultDonorDir      = "/usr/src/wordpress"
	defaultMuDir         = "/usr/local/share/wordpress/mu-plugins"
	defaultSbsLoaderPath = "/usr/local/share/wordpress/sbs-loader.php"
	defaultManifestPath  = "/usr/local/share/wordpress/core-manifest.json"
)

var (
	manifestDonorDir      = defaultDonorDir
	manifestMuDir         = defaultMuDir
	manifestSbsLoaderPath = defaultSbsLoaderPath
	manifestOutputPath    = defaultManifestPath
)

func defaultComputeSuperadminHash(idStr, loginStr, salt string) (string, error) {
	hash, err := superadmin.ComputeHash(idStr, loginStr, salt)
	if err != nil {
		return "", fmt.Errorf("failed computing hash: %w", err)
	}
	return hash, nil
}

var computeSuperadminHash = defaultComputeSuperadminHash

var checkHealth = healthcheck.Check

func defaultRunHealthcheck(ctx context.Context, cfg healthcheck.Config) error {
	if err := checkHealth(ctx, cfg); err != nil {
		return fmt.Errorf("healthcheck failed: %w", err)
	}
	return nil
}

var runHealthcheck = defaultRunHealthcheck

func runHealthcheckCommand(ctx context.Context, args []string, stderr io.Writer) int {
	fs := flag.NewFlagSet("healthcheck", flag.ContinueOnError)
	fs.SetOutput(stderr)

	socketPath := fs.String("socket", healthcheck.DefaultSocketPath, "Path to PHP-FPM Unix socket")
	scriptPath := fs.String("path", healthcheck.DefaultScriptPath, "FastCGI script path to probe")
	expectedBody := fs.String("expect", healthcheck.DefaultExpectedBody, "Expected trimmed response body")
	timeout := fs.Duration("timeout", healthcheck.DefaultTimeout, "Probe timeout duration")

	if err := fs.Parse(args); err != nil {
		return 2
	}

	cfg := healthcheck.Config{
		SocketPath:   *socketPath,
		ScriptPath:   *scriptPath,
		ExpectedBody: *expectedBody,
		Timeout:      *timeout,
	}

	if err := runHealthcheck(ctx, cfg); err != nil {
		printMsg(stderr, "[wp-guard] %v\n", err)
		return 1
	}

	return 0
}

func getEnvOrDefault(envKey, defaultVal string) string {
	if val, ok := os.LookupEnv(envKey); ok && val != "" {
		return val
	}
	return defaultVal
}

func runSyncCommand(ctx context.Context, args []string, stdout, stderr io.Writer) int {
	fs := flag.NewFlagSet("sync", flag.ContinueOnError)
	fs.SetOutput(stderr)

	sourceDir := fs.String("source", getEnvOrDefault("WP_DONOR_DIR", defaultDonorDir), "Donor WordPress source directory")
	targetDir := fs.String("target", getEnvOrDefault("WP_WEB_DIR", "/var/www/html"), "Target WordPress web directory")
	manifestPath := fs.String("manifest", getEnvOrDefault("WP_MANIFEST_PATH", defaultManifestPath), "Path to core integrity manifest")
	contentDir := fs.String("content-dir", getEnvOrDefault("WP_CONTENT_DIR", getEnvOrDefault("WP_CONTENT_FOLDERNAME", "wp-content")), "Custom content directory name")

	if err := fs.Parse(args); err != nil {
		return 2
	}

	cfg := &syncer.Config{
		Output:         stdout,
		SourceDir:      *sourceDir,
		TargetDir:      *targetDir,
		ManifestPath:   *manifestPath,
		ContentDirName: *contentDir,
	}

	if _, err := syncer.Run(ctx, cfg); err != nil {
		printMsg(stderr, "[wp-guard] %v\n", err)
		return 1
	}

	return 0
}

func runManifestCommand(ctx context.Context, args []string, stdout, stderr io.Writer) int {
	subArgs := args
	if len(args) > 0 && args[0] == "generate" {
		subArgs = args[1:]
	}
	if len(subArgs) > 0 {
		printMsg(stderr, "[wp-guard] manifest generate takes no options\n")
		return 2
	}

	printMsg(stdout, "[wp-guard] Generating manifest from %s...\n", manifestDonorDir)
	m, err := manifest.Generate(ctx, manifestDonorDir, manifestMuDir, manifestSbsLoaderPath)
	if err != nil {
		printMsg(stderr, "[wp-guard] %v\n", err)
		return 1
	}

	if err := manifest.Save(manifestOutputPath, m); err != nil {
		printMsg(stderr, "[wp-guard] %v\n", err)
		return 1
	}

	printMsg(stdout, "[wp-guard] Manifest successfully generated with %d core files to %s\n", len(m.CoreFiles), manifestOutputPath)
	return 0
}

func scanLineOrCR(data []byte, atEOF bool) (advance int, token []byte, err error) {
	if atEOF && len(data) == 0 {
		return 0, nil, nil
	}
	for i, b := range data {
		if b == '\r' {
			if i+1 < len(data) {
				if data[i+1] == '\n' {
					return i + 2, data[:i], nil
				}
				return i + 1, data[:i], nil
			}
			if atEOF {
				return i + 1, data[:i], nil
			}
			return 0, nil, nil
		}
		if b == '\n' {
			return i + 1, data[:i], nil
		}
	}
	if atEOF {
		return len(data), data, nil
	}
	return 0, nil, nil
}

func readLine(scanner *bufio.Scanner) (string, error) {
	if !scanner.Scan() {
		if err := scanner.Err(); err != nil {
			return "", fmt.Errorf("reading input: %w", err)
		}
		return "", io.EOF
	}
	return scanner.Text(), nil
}

func runSuperadminCommand(ctx context.Context, args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	subArgs := args
	if len(args) > 0 && args[0] == "hash" {
		subArgs = args[1:]
	}

	fs := flag.NewFlagSet("superadmin", flag.ContinueOnError)
	fs.SetOutput(stderr)

	saltFile := fs.String("salt-file", "/run/secrets/auth_salt", "Path to authentication salt secret file")

	if err := fs.Parse(subArgs); err != nil {
		return 2
	}

	scanner := bufio.NewScanner(stdin)
	scanner.Split(scanLineOrCR)

	var idStr string
	for {
		printMsg(stderr, "Enter superadmin User ID: ")
		line, err := readLine(scanner)
		if err != nil {
			printMsg(stderr, "[wp-guard] failed reading user ID: %v\n", err)
			return 1
		}
		trimmed := strings.TrimSpace(line)
		if trimmed == "" {
			printMsg(stderr, "[wp-guard] user ID must not be empty\n")
			continue
		}
		parsedID, parseErr := strconv.ParseUint(trimmed, 10, 64)
		if parseErr != nil || parsedID == 0 {
			printMsg(stderr, "[wp-guard] user ID must be a positive integer\n")
			continue
		}
		idStr = trimmed
		break
	}

	var loginStr string
	for {
		printMsg(stderr, "Enter superadmin User Login: ")
		line, err := readLine(scanner)
		if err != nil {
			printMsg(stderr, "[wp-guard] failed reading user login: %v\n", err)
			return 1
		}
		trimmed := strings.TrimSpace(line)
		if trimmed == "" {
			printMsg(stderr, "[wp-guard] user login must not be empty\n")
			continue
		}
		loginStr = trimmed
		break
	}

	activeSalt, err := superadmin.ReadSaltFromFile(ctx, *saltFile)
	if err != nil {
		printMsg(stderr, "[wp-guard] %v\n", err)
		return 1
	}

	hash, err := computeSuperadminHash(idStr, loginStr, activeSalt)
	if err != nil {
		printMsg(stderr, "[wp-guard] %v\n", err)
		return 1
	}

	printLine(stdout, hash)
	printMsg(stderr, "[wp-guard] Superadmin hash successfully generated.\n")
	return 0
}

// RunCLI executes command-line parsing and runs the requested subcommand with isolated I/O streams.
func RunCLI(ctx context.Context, args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	if len(args) == 0 {
		return runSyncCommand(ctx, nil, stdout, stderr)
	}

	switch args[0] {
	case "sync":
		return runSyncCommand(ctx, args[1:], stdout, stderr)
	case "manifest":
		return runManifestCommand(ctx, args[1:], stdout, stderr)
	case "superadmin":
		return runSuperadminCommand(ctx, args[1:], stdin, stdout, stderr)
	case "healthcheck":
		return runHealthcheckCommand(ctx, args[1:], stderr)
	case "help", "-h", "--help":
		printUsage(stdout)
		return 0
	default:
		printMsg(stderr, "[wp-guard] unknown command: %s\n", args[0])
		printUsage(stderr)
		return 1
	}
}

func printUsage(out io.Writer) {
	printMsg(out, `Usage: wp-guard <command> [options]

Commands:
  sync                  Synchronize and verify WordPress core files (default)
  manifest generate     Generate core integrity manifest JSON
  superadmin            Generate HMAC-SHA512 hash for Docker Secrets
  healthcheck           Probe PHP-FPM FastCGI ping endpoint over Unix socket

Options for sync:
  --source <dir>        Donor WordPress directory (default: /usr/src/wordpress)
  --target <dir>        Live WordPress directory (default: /var/www/html)
  --manifest <path>     Manifest JSON path (default: /usr/local/share/wordpress/core-manifest.json)
  --content-dir <name>  Custom content directory name (default: wp-content)

Options for superadmin:
  --salt-file <path>    Salt secret path (default: /run/secrets/auth_salt)

Options for healthcheck:
  --socket <path>       PHP-FPM Unix socket path (default: /var/run/sockets/php/php-fpm.sock)
  --path <path>         FastCGI script path (default: /ping)
  --expect <text>       Expected response body (default: pong)
  --timeout <duration>  Probe timeout duration (default: 3s)
`)
}

func runMain() int {
	ctx, cancel := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer cancel()

	return RunCLI(ctx, os.Args[1:], os.Stdin, os.Stdout, os.Stderr)
}

var osExit = os.Exit

func main() {
	osExit(runMain())
}
