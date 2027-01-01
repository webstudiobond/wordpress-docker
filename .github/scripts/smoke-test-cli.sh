#!/usr/bin/env bash
set -euo pipefail
shopt -s inherit_errexit

SMOKE_TMP_DIR=""
SMOKE_REPO_ROOT="${SMOKE_REPO_ROOT:-}"
SMOKE_DOCKER_ARGS=()

init_hardened_docker_args() {
  local tmp_size
  tmp_size="${1:-16m}"
  SMOKE_DOCKER_ARGS=(run --rm --read-only --network=none --cap-drop=ALL)
  SMOKE_DOCKER_ARGS+=(--security-opt=no-new-privileges --user 33:33)
  SMOKE_DOCKER_ARGS+=(--tmpfs "/tmp:mode=1777,noexec,nosuid,nodev,size=${tmp_size}")
  SMOKE_DOCKER_ARGS+=(--tmpfs "/var/www/tmp:mode=1777,noexec,nosuid,nodev,size=16m")
}

append_php_config_mounts() {
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_REPO_ROOT}/config/php/php.ini:/etc/php/current/cli/conf.d/99-custom.ini:ro")
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_REPO_ROOT}/config/php/opcache.ini:/etc/php/current/cli/conf.d/10-opcache.ini:ro")
}

append_cron_profile_env() {
  SMOKE_DOCKER_ARGS+=(-e "PHP_INI_SCAN_DIR=:/etc/php/current/cli-cron")
  SMOKE_DOCKER_ARGS+=(-e "HOME=/tmp")
  SMOKE_DOCKER_ARGS+=(-e "WP_CLI_CACHE_DIR=/tmp/wp-cli-cache")
  SMOKE_DOCKER_ARGS+=(-e "WP_CLI_PACKAGES_DIR=/var/www/.wp-cli/packages")
}

die() {
  local message
  message="${1:-Unexpected failure}"
  printf 'Error: %s\n' "${message}" >&2
  exit 1
}

fail_with_output() {
  local message
  local output
  message="${1:-Unexpected failure}"
  output="${2:-}"
  case "${output}" in
  "")
    ;;
  *)
    printf '%s\n' "${output}" >&2
    ;;
  esac
  die "${message}"
}

usage() {
  printf 'Usage: %s [OPTIONS] <IMAGE_TAG> <EXPECTED_PHP_VERSION>\n' "$0"
  printf 'Run runtime smoke tests against a scratch WP-CLI image.\n'
  printf 'Options:\n'
  printf '  -h, --help    Display usage instructions\n'
  printf 'Environment:\n'
  printf '  TRACE=1          Enable bash execution tracing\n'
  printf '  SMOKE_REPO_ROOT  Override repository root containing config/php/\n'
}

has_command() {
  local cmd
  cmd="${1:-}"
  if command -v "${cmd}" >/dev/null 2>&1; then
    printf 'yes'
    return 0
  fi
  printf 'no'
}

cleanup() {
  trap - EXIT INT TERM ERR
  case "${SMOKE_TMP_DIR:-}" in
  "")
    ;;
  *)
    rm -rf "${SMOKE_TMP_DIR}"
    SMOKE_TMP_DIR=""
    ;;
  esac
}

check_dependencies() {
  local cmd
  local missing
  missing=""
  for cmd in docker mktemp chmod cp; do
    case "$(has_command "${cmd}")" in
    no)
      missing="${missing}${missing:+ }${cmd}"
      ;;
    *)
      ;;
    esac
  done
  test -z "${missing}" || die "Missing required commands: ${missing}"
}

resolve_repo_root() {
  local script_dir
  case "${SMOKE_REPO_ROOT}" in
  "")
    script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)" || die "Failed to determine script directory"
    SMOKE_REPO_ROOT="$(cd "${script_dir}/../.." && pwd)" || die "Failed to determine repository root"
    ;;
  *)
    ;;
  esac
}

validate_inputs() {
  local image_tag
  local expected_php_version
  local config_file
  local smoke_php_src
  image_tag="${1:-}"
  expected_php_version="${2:-}"

  test -n "${image_tag}" || die "Missing required argument: <IMAGE_TAG>"
  test -n "${expected_php_version}" || die "Missing required argument: <EXPECTED_PHP_VERSION>"
  case "${expected_php_version}" in
  [0-9]*.[0-9]*)
    [[ ${expected_php_version} =~ ^[0-9]+\.[0-9]+$ ]] || die "Invalid PHP version format: ${expected_php_version}"
    ;;
  *)
    die "Invalid PHP version format: ${expected_php_version}"
    ;;
  esac

  for config_file in php.ini opcache.ini; do
    test -f "${SMOKE_REPO_ROOT}/config/php/${config_file}" || die "Missing config file: ${SMOKE_REPO_ROOT}/config/php/${config_file}"
  done

  smoke_php_src="${SMOKE_REPO_ROOT}/.github/scripts/smoke-test-fpm.php"
  test -f "${smoke_php_src}" || die "Missing smoke PHP script: ${smoke_php_src}"
}

prepare_smoke_php() {
  local source_file
  local target_file
  source_file="${SMOKE_REPO_ROOT}/.github/scripts/smoke-test-fpm.php"
  target_file="${SMOKE_TMP_DIR}/smoke.php"
  cp "${source_file}" "${target_file}" || die "Failed to copy smoke PHP script"
  chmod 0444 "${target_file}" || die "Failed to set permissions on ${target_file}"
}

prepare_hostile_wp_cli_yml() {
  local target_file
  target_file="${SMOKE_TMP_DIR}/hostile-wp-cli.yml"
  printf 'disabled_commands:\n  - info\n' >"${target_file}" || die "Failed to create hostile wp-cli.yml"
  chmod 0444 "${target_file}" || die "Failed to set permissions on ${target_file}"
}

verify_forbidden_binaries() {
  local image_tag
  local forbidden
  image_tag="${1}"
  printf '[smoke-cli] Verifying forbidden binaries are absent in %s\n' "${image_tag}"
  for forbidden in \
    /bin/bash \
    /usr/bin/bash \
    /usr/bin/perl \
    /usr/bin/tar \
    /usr/bin/gzip \
    /usr/lib/git-core/git-remote-ext \
    /usr/bin/mariadb-admin; do
    if ! docker run --rm --network=none --entrypoint /bin/sh "${image_tag}" -c 'test ! -e "$1"' _ "${forbidden}"; then
      die "Forbidden binary unexpectedly exists in ${image_tag}: ${forbidden}"
    fi
  done
}

verify_required_binaries_and_env() {
  local image_tag
  local probe_script
  image_tag="${1}"
  printf '[smoke-cli] Verifying required binaries, terminfo, CA bundle, and env in %s\n' "${image_tag}"
  IFS= read -r -d '' probe_script <<'EOF' || true
set -eu
test "${LESSSECURE:-}" = "1"
test "${WP_CLI_CONFIG_PATH:-}" = "/usr/local/share/wordpress/wp-cli.config.yml"
test "${WP_CLI_SYSTEM_SETTINGS_PATH:-}" = "/usr/local/share/wordpress/wp-cli.config.yml"
test -r /usr/local/share/wordpress/wp-cli.config.yml
test "$(pwd)" = "/usr/local/share/wordpress"
for mu in wp-notify.php wp-transliterator.php wp-translation-updates-disabler.php wp-acf-editor-control.php; do
  test -r "/usr/local/share/wordpress/mu-plugins/${mu}"
done
for mu in wp-admin-control.php wp-snippets.php wp-telemetry-blocker.php wp-reading-time.php wp-youtube.php wp-post-duplicator.php wp-core-cleanup.php wp-performance.php; do
  test ! -e "/usr/local/share/wordpress/mu-plugins/${mu}"
done
test -n "${SSL_CERT_FILE:-}"
test -s "${SSL_CERT_FILE}"
test -n "${GIT_SSL_CAINFO:-}"
test -s "${GIT_SSL_CAINFO}"
test -e /usr/share/terminfo/x/xterm
test -x /usr/bin/git-upload-pack
test -x /usr/lib/git-core/git-upload-pack
test -x /usr/lib/git-core/git-remote-http
test -x /usr/lib/git-core/git-remote-https
/usr/bin/env /bin/sh -c "exit 0"
/usr/bin/env which mariadb-dump >/dev/null
/usr/bin/env which mysqldump >/dev/null
/usr/bin/env which mariadb-check >/dev/null
/usr/bin/env which mysqlcheck >/dev/null
! /usr/bin/env which nonexistent_smoke_bin >/dev/null
git init --bare /tmp/smoke-origin.git >/dev/null 2>&1
git clone --no-local /tmp/smoke-origin.git /tmp/smoke-clone >/dev/null 2>&1
less --version >/dev/null
mariadb --version >/dev/null
mysql --version >/dev/null
mariadb-dump --version >/dev/null
mysqldump --version >/dev/null
mariadb-check --version >/dev/null
mysqlcheck --version >/dev/null
git --version >/dev/null
wp-guard help >/dev/null
EOF
  init_hardened_docker_args 16m
  SMOKE_DOCKER_ARGS+=(--entrypoint /bin/sh "${image_tag}" -c "${probe_script}")
  docker "${SMOKE_DOCKER_ARGS[@]}" ||
    die "Required binaries or environment check failed for ${image_tag}"
}

verify_wp_cli_info() {
  local image_tag
  local output
  image_tag="${1}"
  output=""
  printf '[smoke-cli] Verifying wp --info in %s\n' "${image_tag}"
  init_hardened_docker_args 16m
  append_php_config_mounts
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_TMP_DIR}/hostile-wp-cli.yml:/var/www/html/wp-cli.yml:ro")
  SMOKE_DOCKER_ARGS+=("${image_tag}" --info)
  output="$(docker "${SMOKE_DOCKER_ARGS[@]}" 2>&1)" || fail_with_output "wp --info failed for ${image_tag}" "${output}"
  case "${output}" in
  *"PHP binary:"*)
    ;;
  *)
    fail_with_output "wp --info output missing PHP binary line for ${image_tag}" "${output}"
    ;;
  esac
  case "${output}" in
  *"/usr/local/share/wordpress/wp-cli.config.yml"*)
    ;;
  *)
    fail_with_output "wp --info output missing immutable WP_CLI_CONFIG_PATH for ${image_tag}" "${output}"
    ;;
  esac
  case "${output}" in
  *"/var/www/html/wp-cli.yml"*)
    fail_with_output "wp --info unexpectedly loaded project wp-cli.yml in ${image_tag}" "${output}"
    ;;
  *)
    ;;
  esac
  case "${output}" in
  *"Warning:"* | *"open_basedir"*)
    fail_with_output "wp --info emitted unexpected PHP warning in ${image_tag}" "${output}"
    ;;
  *)
    ;;
  esac
}

verify_php_runtime() {
  local image_tag
  local expected_php_version
  local output
  image_tag="${1}"
  expected_php_version="${2}"
  output=""
  printf '[smoke-cli] Executing PHP CLI runtime checks for %s\n' "${image_tag}"
  init_hardened_docker_args 32m
  SMOKE_DOCKER_ARGS+=(-e "EXPECTED_PHP_VERSION=${expected_php_version}")
  append_php_config_mounts
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_TMP_DIR}/smoke.php:/var/www/html/smoke.php:ro")
  SMOKE_DOCKER_ARGS+=(--entrypoint /usr/local/bin/php "${image_tag}" /var/www/html/smoke.php)
  output="$(docker "${SMOKE_DOCKER_ARGS[@]}" 2>&1)" || fail_with_output "PHP CLI runtime checks failed for ${image_tag}" "${output}"
  case "${output}" in
  *"SMOKE_OK"*)
    ;;
  *)
    fail_with_output "PHP CLI runtime checks did not return SMOKE_OK for ${image_tag}" "${output}"
    ;;
  esac
}

verify_php_profiles() {
  local image_tag
  local expected_php_version
  local base_probe
  local cron_probe
  local output
  image_tag="${1}"
  expected_php_version="${2}"
  output=""
  printf '[smoke-cli] Verifying base CLI and cron PHP profiles for %s\n' "${image_tag}"

  IFS= read -r -d '' base_probe <<'EOF' || true
$df = array_map('trim', explode(',', (string) ini_get('disable_functions')));
$ob = array_map('trim', explode(':', (string) ini_get('open_basedir')));
foreach (['exec', 'system', 'popen', 'pcntl_exec', 'symlink', 'mail'] as $fn) {
    if (!in_array($fn, $df, true)) { fwrite(STDERR, "base missing disable: $fn\n"); exit(1); }
}
foreach (['proc_open', 'passthru', 'shell_exec', 'putenv'] as $fn) {
    if (in_array($fn, $df, true)) { fwrite(STDERR, "base unexpectedly disables: $fn\n"); exit(1); }
}
foreach (['/var/www/.wp-cli', '/usr/bin', '/dev/null'] as $p) {
    if (!in_array($p, $ob, true)) { fwrite(STDERR, "base missing open_basedir: $p\n"); exit(1); }
}
if (in_array('/etc/wordpress/snippets', $ob, true)) { fwrite(STDERR, "base exposes snippets\n"); exit(1); }
EOF

  init_hardened_docker_args 16m
  append_php_config_mounts
  SMOKE_DOCKER_ARGS+=(--entrypoint /usr/local/bin/php "${image_tag}" -r "${base_probe}")
  docker "${SMOKE_DOCKER_ARGS[@]}" || die "Base CLI PHP profile check failed for ${image_tag}"

  init_hardened_docker_args 32m
  SMOKE_DOCKER_ARGS+=(-e "EXPECTED_PHP_VERSION=${expected_php_version}")
  append_cron_profile_env
  append_php_config_mounts
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_TMP_DIR}/smoke.php:/var/www/html/smoke.php:ro")
  SMOKE_DOCKER_ARGS+=(--entrypoint /usr/local/bin/php "${image_tag}" /var/www/html/smoke.php)
  output="$(docker "${SMOKE_DOCKER_ARGS[@]}" 2>&1)" || fail_with_output "Cron PHP profile runtime checks failed for ${image_tag}" "${output}"
  case "${output}" in
  *"SMOKE_OK"*)
    ;;
  *)
    fail_with_output "Cron PHP profile runtime checks did not return SMOKE_OK for ${image_tag}" "${output}"
    ;;
  esac

  IFS= read -r -d '' cron_probe <<'EOF' || true
$df = array_map('trim', explode(',', (string) ini_get('disable_functions')));
$ob = array_map('trim', explode(':', (string) ini_get('open_basedir')));
foreach (['proc_open', 'proc_close', 'proc_get_status', 'proc_terminate', 'proc_nice', 'exec', 'system', 'passthru', 'shell_exec', 'popen', 'mail'] as $fn) {
    if (!in_array($fn, $df, true)) { fwrite(STDERR, "cron missing disable: $fn\n"); exit(1); }
}
foreach (['putenv', 'posix_geteuid', 'posix_isatty'] as $fn) {
    if (in_array($fn, $df, true)) { fwrite(STDERR, "cron unexpectedly disables: $fn\n"); exit(1); }
}
foreach (['/var/www/html', '/var/run/sockets/notify/notify.sock'] as $p) {
    if (!in_array($p, $ob, true)) { fwrite(STDERR, "cron missing open_basedir: $p\n"); exit(1); }
}
foreach (['/var/www/.wp-cli', '/usr/bin'] as $p) {
    if (in_array($p, $ob, true)) { fwrite(STDERR, "cron exposes forbidden open_basedir: $p\n"); exit(1); }
}
EOF

  init_hardened_docker_args 16m
  append_cron_profile_env
  append_php_config_mounts
  SMOKE_DOCKER_ARGS+=(--entrypoint /usr/local/bin/php "${image_tag}" -r "${cron_probe}")
  docker "${SMOKE_DOCKER_ARGS[@]}" || die "Cron PHP profile directive check failed for ${image_tag}"

  output=""
  init_hardened_docker_args 16m
  append_cron_profile_env
  append_php_config_mounts
  SMOKE_DOCKER_ARGS+=("${image_tag}" --skip-packages --version)
  output="$(docker "${SMOKE_DOCKER_ARGS[@]}" 2>&1)" || fail_with_output "wp --skip-packages --version failed under cli-cron for ${image_tag}" "${output}"
  case "${output}" in
  *"WP-CLI"*)
    ;;
  *)
    fail_with_output "Cron wp --version output missing WP-CLI banner for ${image_tag}" "${output}"
    ;;
  esac
  case "${output}" in
  *"Warning:"* | *"open_basedir"*)
    fail_with_output "Cron wp --version emitted unexpected PHP warning in ${image_tag}" "${output}"
    ;;
  *)
    ;;
  esac
}

main() {
  case "${TRACE:-0}" in
  1)
    set -x
    ;;
  *)
    ;;
  esac

  local first_arg
  first_arg="${1:-}"
  case "${first_arg}" in
  -h | --help)
    usage
    cleanup
    return 0
    ;;
  "")
    usage >&2
    die "Missing required arguments: <IMAGE_TAG> <EXPECTED_PHP_VERSION>"
    ;;
  *)
    ;;
  esac

  local image_tag
  local expected_php_version
  image_tag="${1}"
  expected_php_version="${2:-}"

  resolve_repo_root
  check_dependencies
  validate_inputs "${image_tag}" "${expected_php_version}"

  SMOKE_TMP_DIR="$(mktemp -d)" || die "Failed to create temporary directory"
  prepare_smoke_php
  prepare_hostile_wp_cli_yml

  verify_forbidden_binaries "${image_tag}"
  verify_required_binaries_and_env "${image_tag}"
  verify_wp_cli_info "${image_tag}"
  verify_php_runtime "${image_tag}" "${expected_php_version}"
  verify_php_profiles "${image_tag}" "${expected_php_version}"

  printf '[smoke-cli] All checks passed for %s (PHP %s)\n' "${image_tag}" "${expected_php_version}"
  cleanup
  return 0
}

case "${BASH_SOURCE[0]}" in
"${0}" | "${BASH_SOURCE_OVERRIDE:-}")
  trap cleanup EXIT INT TERM ERR
  main "$@"
  ;;
*)
  ;;
esac
