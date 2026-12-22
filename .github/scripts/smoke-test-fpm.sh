#!/usr/bin/env bash
set -euo pipefail
shopt -s inherit_errexit

SMOKE_TMP_DIR=""
SMOKE_CID=""
SMOKE_REPO_ROOT="${SMOKE_REPO_ROOT:-}"
SMOKE_MAX_ATTEMPTS="${SMOKE_MAX_ATTEMPTS:-30}"
SMOKE_SLEEP_INTERVAL="${SMOKE_SLEEP_INTERVAL:-0.5}"

die() {
  local message
  message="${1:-Unexpected failure}"
  printf 'Error: %s\n' "${message}" >&2
  exit 1
}

usage() {
  printf 'Usage: %s [OPTIONS] <IMAGE_TAG> <EXPECTED_PHP_VERSION>\n' "$0"
  printf 'Run FastCGI runtime smoke tests against a scratch WordPress PHP-FPM image.\n'
  printf 'Options:\n'
  printf '  -h, --help    Display usage instructions\n'
  printf 'Environment:\n'
  printf '  TRACE=1               Enable bash execution tracing\n'
  printf '  SMOKE_REPO_ROOT       Override repository root containing config/php/\n'
  printf '  SMOKE_MAX_ATTEMPTS    Override readiness polling attempts (default: 30)\n'
  printf '  SMOKE_SLEEP_INTERVAL  Override delay between readiness checks (default: 0.5)\n'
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
  case "${SMOKE_CID:-}" in
  "")
    ;;
  *)
    docker rm -f "${SMOKE_CID}" >/dev/null 2>&1 || true
    SMOKE_CID=""
    ;;
  esac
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

  case "${SMOKE_MAX_ATTEMPTS}" in
  "" | *[!0-9]*)
    die "Invalid SMOKE_MAX_ATTEMPTS value: ${SMOKE_MAX_ATTEMPTS}"
    ;;
  *)
    test "${SMOKE_MAX_ATTEMPTS}" -ge 1 || die "SMOKE_MAX_ATTEMPTS must be at least 1"
    ;;
  esac

  for config_file in php-fpm.conf php.ini opcache.ini www.conf; do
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

verify_no_shell() {
  local image_tag
  image_tag="${1}"
  printf '[smoke] Verifying no shell exists in %s\n' "${image_tag}"
  if docker run --rm --entrypoint /bin/sh "${image_tag}" -c 'exit 0' >/dev/null 2>&1; then
    die "/bin/sh unexpectedly exists in ${image_tag}"
  fi
}

verify_wp_guard() {
  local image_tag
  image_tag="${1}"
  printf '[smoke] Verifying wp-guard runs inside scratch image\n'
  docker run --rm --entrypoint /usr/local/bin/wp-guard "${image_tag}" help >/dev/null || die "wp-guard failed inside ${image_tag}"
}

verify_fpm_config() {
  local image_tag
  local -a docker_args
  image_tag="${1}"
  printf '[smoke] Verifying php-fpm -t with /etc/php/current bind mounts\n'
  docker_args=(run --rm --read-only --network=none --user 33:33)
  docker_args+=(--tmpfs "/tmp:mode=1777,noexec,nosuid,nodev,size=16m")
  docker_args+=(--tmpfs "/run/php:mode=1777,noexec,nosuid,nodev,size=16m")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/php-fpm.conf:/etc/php/current/fpm/php-fpm.conf:ro")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/php.ini:/etc/php/current/fpm/conf.d/99-custom.ini:ro")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/opcache.ini:/etc/php/current/fpm/conf.d/10-opcache.ini:ro")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/www.conf:/etc/php/current/fpm/pool.d/www.conf:ro")
  docker_args+=("${image_tag}" -t)
  docker "${docker_args[@]}" || die "php-fpm config validation failed for ${image_tag}"
}

start_fpm_container() {
  local image_tag
  local expected_php_version
  local -a docker_args
  image_tag="${1}"
  expected_php_version="${2}"
  printf '[smoke] Starting FPM container for runtime verification\n'
  docker_args=(run -d --read-only --network=none --user 33:33)
  docker_args+=(-e "EXPECTED_PHP_VERSION=${expected_php_version}")
  docker_args+=(--tmpfs "/tmp:mode=1777,noexec,nosuid,nodev,size=32m")
  docker_args+=(--tmpfs "/run/php:mode=1777,noexec,nosuid,nodev,size=16m")
  docker_args+=(--tmpfs "/var/www/tmp:mode=1777,noexec,nosuid,nodev,size=16m")
  docker_args+=(--tmpfs "/var/run/sockets/php:mode=1777,size=4m")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/php-fpm.conf:/etc/php/current/fpm/php-fpm.conf:ro")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/php.ini:/etc/php/current/fpm/conf.d/99-custom.ini:ro")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/opcache.ini:/etc/php/current/fpm/conf.d/10-opcache.ini:ro")
  docker_args+=(-v "${SMOKE_REPO_ROOT}/config/php/www.conf:/etc/php/current/fpm/pool.d/www.conf:ro")
  docker_args+=(-v "${SMOKE_TMP_DIR}/smoke.php:/var/www/html/smoke.php:ro")
  docker_args+=("${image_tag}")
  SMOKE_CID="$(docker "${docker_args[@]}")" || die "Failed to start container for ${image_tag}"
  test -n "${SMOKE_CID}" || die "Docker returned an empty container ID for ${image_tag}"
}

verify_ca_bundle() {
  local ca_bundle
  ca_bundle="${SMOKE_TMP_DIR}/ca-certificates.crt"
  printf '[smoke] Verifying CA certificate bundle exists in container\n'
  docker cp "${SMOKE_CID}:/etc/ssl/certs/ca-certificates.crt" "${ca_bundle}" >/dev/null || die "Failed to copy CA bundle from container"
  test -s "${ca_bundle}" || die "CA bundle is empty"
}

wait_for_fpm_ready() {
  local attempt
  local ready
  ready=0
  for ((attempt = 1; attempt <= SMOKE_MAX_ATTEMPTS; attempt++)); do
    if docker exec "${SMOKE_CID}" /usr/local/bin/wp-guard healthcheck >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep "${SMOKE_SLEEP_INTERVAL}"
  done

  case "${ready}" in
  1)
    return 0
    ;;
  *)
    docker logs "${SMOKE_CID}" >&2 || true
    die "PHP-FPM failed to become healthy"
    ;;
  esac
}

run_runtime_smoke() {
  local -a docker_args
  printf '[smoke] Executing FastCGI PHP runtime checks\n'
  docker_args=(exec "${SMOKE_CID}" /usr/local/bin/wp-guard healthcheck)
  docker_args+=(--path /var/www/html/smoke.php --expect SMOKE_OK --timeout 10s)
  if ! docker "${docker_args[@]}"; then
    docker logs "${SMOKE_CID}" >&2 || true
    die "Runtime smoke checks failed"
  fi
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

  verify_no_shell "${image_tag}"
  verify_wp_guard "${image_tag}"
  verify_fpm_config "${image_tag}"
  start_fpm_container "${image_tag}" "${expected_php_version}"
  verify_ca_bundle
  wait_for_fpm_ready
  run_runtime_smoke

  printf '[smoke] All checks passed for %s (PHP %s)\n' "${image_tag}" "${expected_php_version}"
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
