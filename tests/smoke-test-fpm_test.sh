#!/usr/bin/env bash
set -euo pipefail
shopt -s inherit_errexit

TEST_TMP_DIR=""
TEST_ORIG_PATH=""
TEST_IMAGE="ghcr.io/example/wordpress:7.2.0-php8.5-amd64"

set_up() {
  source ./.github/scripts/smoke-test-fpm.sh
  TEST_ORIG_PATH="${PATH}"
  TEST_TMP_DIR="$(mktemp -d)"
  mkdir -p "${TEST_TMP_DIR}/bin" "${TEST_TMP_DIR}/repo/config/php" "${TEST_TMP_DIR}/repo/.github/scripts"
  touch \
    "${TEST_TMP_DIR}/repo/config/php/php-fpm.conf" \
    "${TEST_TMP_DIR}/repo/config/php/php.ini" \
    "${TEST_TMP_DIR}/repo/config/php/opcache.ini" \
    "${TEST_TMP_DIR}/repo/config/php/www.conf" \
    "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  SMOKE_REPO_ROOT="${TEST_TMP_DIR}/repo"
  SMOKE_MAX_ATTEMPTS=2
  SMOKE_SLEEP_INTERVAL=0
  SMOKE_CID=""
  SMOKE_TMP_DIR=""
}

tear_down() {
  case "${TEST_TMP_DIR:-}" in
  "")
    ;;
  *)
    rm -rf "${TEST_TMP_DIR}"
    TEST_TMP_DIR=""
    ;;
  esac
}

install_mock_docker() {
  local mode
  mode="${1:-happy}"
  cat >"${TEST_TMP_DIR}/bin/docker" <<EOF
#!/usr/bin/env bash
set -euo pipefail
MODE="${mode}"
if [ -n "\${MOCK_DOCKER_LOG:-}" ]; then
  printf '%s\n' "\$*" >>"\${MOCK_DOCKER_LOG}"
fi
case "\$*" in
*"--entrypoint /bin/sh"*)
  case "\${MODE}" in
  shell_present)
    exit 0
    ;;
  *)
    exit 1
    ;;
  esac
  ;;
*"--entrypoint /usr/local/bin/wp-guard"*)
  case "\${MODE}" in
  wp_guard_fail)
    exit 1
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
*" -t")
  case "\${MODE}" in
  fpm_config_fail)
    exit 1
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
"run -d "*)
  case "\${MODE}" in
  start_fail)
    exit 1
    ;;
  empty_cid)
    exit 0
    ;;
  *)
    printf 'fake-cid-123\n'
    exit 0
    ;;
  esac
  ;;
*"--path /var/www/html/smoke.php"*)
  case "\${MODE}" in
  runtime_fail)
    printf 'smoke failure details\n' >&2
    exit 1
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
*"healthcheck"*)
  case "\${MODE}" in
  health_timeout)
    exit 1
    ;;
  health_retry)
    if [ ! -f "\${MOCK_RETRY_FILE}" ]; then
      touch "\${MOCK_RETRY_FILE}"
      exit 1
    fi
    exit 0
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
"logs "*)
  printf 'mock container logs\n'
  exit 0
  ;;
"rm -f "*)
  exit 0
  ;;
"cp "*)
  case "\${MODE}" in
  ca_cp_fail)
    exit 1
    ;;
  ca_empty)
    : >"\$3"
    exit 0
    ;;
  *)
    printf 'CERT\n' >"\$3"
    exit 0
    ;;
  esac
  ;;
*)
  exit 0
  ;;
esac
EOF
  chmod 0755 "${TEST_TMP_DIR}/bin/docker"
}

test_die_default_message() {
  local exit_code
  local output
  set +e
  output="$( (die) 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Unexpected failure" "${output}"
}

test_die_custom_message() {
  local exit_code
  local output
  set +e
  output="$( (die "custom error") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "custom error" "${output}"
}

test_main_help_short() {
  local output
  output="$(main -h)"
  assert_contains "Usage:" "${output}"
}

test_main_help_long() {
  local output
  output="$(main --help)"
  assert_contains "Usage:" "${output}"
}

test_main_no_args_fails() {
  local exit_code
  local output
  set +e
  output="$( (main) 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing required arguments" "${output}"
}

test_has_command_yes_and_no() {
  local found
  local missing
  found="$(has_command bash)"
  missing="$(has_command nonexistent_smoke_cmd_xyz)"
  assert_equals "yes" "${found}"
  assert_equals "no" "${missing}"
}

test_cleanup_empty_is_idempotent() {
  local output
  output="$(
    (
      SMOKE_CID=""
      SMOKE_TMP_DIR=""
      cleanup
      cleanup
    ) 2>&1
  )"
  assert_equals "" "${output}"
}

test_cleanup_removes_container_and_tmp_dir() {
  install_mock_docker happy
  local log_file
  local temp_dir
  log_file="${TEST_TMP_DIR}/docker.log"
  temp_dir="$(mktemp -d)"
  (
    export MOCK_DOCKER_LOG="${log_file}"
    export PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
    SMOKE_CID="fake-cid-123"
    SMOKE_TMP_DIR="${temp_dir}"
    cleanup
    assert_equals "" "${SMOKE_CID}"
    assert_equals "" "${SMOKE_TMP_DIR}"
  )
  local log_content
  log_content="$(cat "${log_file}")"
  assert_contains "rm -f fake-cid-123" "${log_content}"
  assert_directory_not_exists "${temp_dir}"
}

test_check_dependencies_success() {
  install_mock_docker happy
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" check_dependencies
  )
  assert_successful_code
}

test_check_dependencies_missing_docker() {
  local exit_code
  local output
  set +e
  output="$(
    (
      PATH="${TEST_TMP_DIR}/bin" check_dependencies
    ) 2>&1
  )"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing required commands" "${output}"
}

test_resolve_repo_root_auto_and_preset() {
  local detected
  detected="$(
    SMOKE_REPO_ROOT=""
    resolve_repo_root
    printf '%s' "${SMOKE_REPO_ROOT}"
  )"
  assert_file_exists "${detected}/config/php/php-fpm.conf"

  local preset
  preset="$(
    SMOKE_REPO_ROOT="${TEST_TMP_DIR}/repo"
    resolve_repo_root
    printf '%s' "${SMOKE_REPO_ROOT}"
  )"
  assert_equals "${TEST_TMP_DIR}/repo" "${preset}"
}

test_validate_inputs_failures() {
  local exit_code

  set +e
  (validate_inputs "" "8.5") >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  set +e
  (validate_inputs "${TEST_IMAGE}" "") >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  set +e
  (validate_inputs "${TEST_IMAGE}" "invalid") >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  set +e
  (validate_inputs "${TEST_IMAGE}" "8.5.1") >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  set +e
  (
    SMOKE_MAX_ATTEMPTS=""
    validate_inputs "${TEST_IMAGE}" "8.5"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  set +e
  (
    SMOKE_MAX_ATTEMPTS="abc"
    validate_inputs "${TEST_IMAGE}" "8.5"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  set +e
  (
    SMOKE_MAX_ATTEMPTS=0
    validate_inputs "${TEST_IMAGE}" "8.5"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  rm -f "${TEST_TMP_DIR}/repo/config/php/www.conf"
  set +e
  (validate_inputs "${TEST_IMAGE}" "8.5") >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  touch "${TEST_TMP_DIR}/repo/config/php/www.conf"
  rm -f "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  set +e
  (validate_inputs "${TEST_IMAGE}" "8.5") >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
}

test_prepare_smoke_php_success_and_failures() {
  local work_dir
  work_dir="$(mktemp -d)"
  (
    SMOKE_TMP_DIR="${work_dir}"
    prepare_smoke_php
  )
  assert_file_exists "${work_dir}/smoke.php"
  rm -rf "${work_dir}"

  work_dir="$(mktemp -d)"
  rm -f "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  local exit_code
  set +e
  (
    SMOKE_TMP_DIR="${work_dir}"
    prepare_smoke_php
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"

  work_dir="$(mktemp -d)"
  touch "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  cat >"${TEST_TMP_DIR}/bin/chmod" <<'EOF'
#!/usr/bin/env bash
exit 1
EOF
  chmod 0755 "${TEST_TMP_DIR}/bin/chmod"
  set +e
  (
    SMOKE_TMP_DIR="${work_dir}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" prepare_smoke_php
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"
}

test_verify_no_shell_pass_and_fail() {
  install_mock_docker happy
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_no_shell "${TEST_IMAGE}" >/dev/null
  )
  assert_successful_code

  install_mock_docker shell_present
  local exit_code
  set +e
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_no_shell "${TEST_IMAGE}"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
}

test_verify_wp_guard_pass_and_fail() {
  install_mock_docker happy
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_wp_guard "${TEST_IMAGE}" >/dev/null
  )
  assert_successful_code

  install_mock_docker wp_guard_fail
  local exit_code
  set +e
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_wp_guard "${TEST_IMAGE}"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
}

test_verify_fpm_config_pass_and_fail() {
  install_mock_docker happy
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_fpm_config "${TEST_IMAGE}" >/dev/null
  )
  assert_successful_code

  install_mock_docker fpm_config_fail
  local exit_code
  set +e
  (
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_fpm_config "${TEST_IMAGE}"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
}

test_start_fpm_container_pass_and_failures() {
  install_mock_docker happy
  (
    SMOKE_TMP_DIR="${TEST_TMP_DIR}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" start_fpm_container "${TEST_IMAGE}" "8.5" >/dev/null
    assert_equals "fake-cid-123" "${SMOKE_CID}"
  )
  assert_successful_code

  install_mock_docker start_fail
  local exit_code
  set +e
  (
    SMOKE_TMP_DIR="${TEST_TMP_DIR}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" start_fpm_container "${TEST_IMAGE}" "8.5"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"

  install_mock_docker empty_cid
  set +e
  (
    SMOKE_TMP_DIR="${TEST_TMP_DIR}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" start_fpm_container "${TEST_IMAGE}" "8.5"
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
}

test_verify_ca_bundle_pass_and_failures() {
  install_mock_docker happy
  local work_dir
  work_dir="$(mktemp -d)"
  (
    SMOKE_CID="fake-cid-123"
    SMOKE_TMP_DIR="${work_dir}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_ca_bundle >/dev/null
  )
  assert_successful_code
  assert_file_exists "${work_dir}/ca-certificates.crt"
  rm -rf "${work_dir}"

  install_mock_docker ca_cp_fail
  work_dir="$(mktemp -d)"
  local exit_code
  set +e
  (
    SMOKE_CID="fake-cid-123"
    SMOKE_TMP_DIR="${work_dir}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_ca_bundle
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"

  install_mock_docker ca_empty
  work_dir="$(mktemp -d)"
  set +e
  (
    SMOKE_CID="fake-cid-123"
    SMOKE_TMP_DIR="${work_dir}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" verify_ca_bundle
  ) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"
}

test_wait_for_fpm_ready_immediate_retry_and_timeout() {
  install_mock_docker happy
  (
    SMOKE_CID="fake-cid-123"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" wait_for_fpm_ready
  )
  assert_successful_code

  install_mock_docker health_retry
  (
    SMOKE_CID="fake-cid-123"
    export MOCK_RETRY_FILE="${TEST_TMP_DIR}/retry.flag"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" wait_for_fpm_ready
  )
  assert_successful_code
  assert_file_exists "${TEST_TMP_DIR}/retry.flag"

  install_mock_docker health_timeout
  local exit_code
  local output
  set +e
  output="$(
    (
      SMOKE_CID="fake-cid-123"
      PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" wait_for_fpm_ready
    ) 2>&1
  )"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "failed to become healthy" "${output}"
}

test_run_runtime_smoke_pass_and_fail() {
  install_mock_docker happy
  (
    SMOKE_CID="fake-cid-123"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" run_runtime_smoke >/dev/null
  )
  assert_successful_code

  install_mock_docker runtime_fail
  local exit_code
  local output
  set +e
  output="$(
    (
      SMOKE_CID="fake-cid-123"
      PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" run_runtime_smoke
    ) 2>&1
  )"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Runtime smoke checks failed" "${output}"
}

test_main_happy_path_and_trace() {
  install_mock_docker happy
  local log_file
  local output
  log_file="${TEST_TMP_DIR}/docker.log"
  output="$(
    export MOCK_DOCKER_LOG="${log_file}"
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" main "${TEST_IMAGE}" "8.5"
  )"
  local log_content
  log_content="$(cat "${log_file}")"
  assert_contains "All checks passed" "${output}"
  assert_contains "rm -f fake-cid-123" "${log_content}"

  local trace_output
  trace_output="$(
    PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" TRACE=1 main "${TEST_IMAGE}" "8.5" 2>&1
  )"
  assert_contains "All checks passed" "${trace_output}"
}

test_entrypoint_execution() {
  local output
  output="$(
    export BASH_SOURCE_OVERRIDE="./.github/scripts/smoke-test-fpm.sh"
    source ./.github/scripts/smoke-test-fpm.sh --help
  )"
  assert_contains "Usage:" "${output}"
}
