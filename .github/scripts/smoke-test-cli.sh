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

die() {
  local message
  message="${1:-Unexpected failure}"
  printf 'Error: %s\n' "${message}" >&2
  exit 1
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
  printf '[smoke-cli] Verifying wp --info in %s\n' "${image_tag}"
  init_hardened_docker_args 16m
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_REPO_ROOT}/config/php/php.ini:/etc/php/current/cli/conf.d/99-custom.ini:ro")
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_REPO_ROOT}/config/php/opcache.ini:/etc/php/current/cli/conf.d/10-opcache.ini:ro")
  SMOKE_DOCKER_ARGS+=("${image_tag}" --info)
  output="$(docker "${SMOKE_DOCKER_ARGS[@]}")" || die "wp --info failed for ${image_tag}"
  case "${output}" in
  *"PHP binary:"*)
    ;;
  *)
    die "wp --info output missing PHP binary line for ${image_tag}"
    ;;
  esac
}

verify_php_runtime() {
  local image_tag
  local expected_php_version
  local output
  image_tag="${1}"
  expected_php_version="${2}"
  printf '[smoke-cli] Executing PHP CLI runtime checks for %s\n' "${image_tag}"
  init_hardened_docker_args 32m
  SMOKE_DOCKER_ARGS+=(-e "EXPECTED_PHP_VERSION=${expected_php_version}")
  SMOKE_DOCKER_ARGS+=(-e "SMOKE_SKIP_DISABLE_FUNCTIONS=1")
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_REPO_ROOT}/config/php/php.ini:/etc/php/current/cli/conf.d/99-custom.ini:ro")
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_REPO_ROOT}/config/php/opcache.ini:/etc/php/current/cli/conf.d/10-opcache.ini:ro")
  SMOKE_DOCKER_ARGS+=(-v "${SMOKE_TMP_DIR}/smoke.php:/var/www/html/smoke.php:ro")
  SMOKE_DOCKER_ARGS+=(--entrypoint /usr/local/bin/php "${image_tag}" /var/www/html/smoke.php)
  output="$(docker "${SMOKE_DOCKER_ARGS[@]}")" || die "PHP CLI runtime checks failed for ${image_tag}"
  case "${output}" in
  *"SMOKE_OK"*)
    ;;
  *)
    die "PHP CLI runtime checks did not return SMOKE_OK for ${image_tag}"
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

  verify_forbidden_binaries "${image_tag}"
  verify_required_binaries_and_env "${image_tag}"
  verify_wp_cli_info "${image_tag}"
  verify_php_runtime "${image_tag}" "${expected_php_version}"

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
