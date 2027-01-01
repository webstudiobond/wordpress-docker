#!/usr/bin/env bash
set -euo pipefail
shopt -s inherit_errexit

TEST_TMP_DIR=""
TEST_ORIG_PATH=""
TEST_IMAGE="ghcr.io/example/wp-cli:3.0.1-php8.5-amd64"

set_up() {
  source ./.github/scripts/smoke-test-cli.sh
  TEST_ORIG_PATH="${PATH}"
  TEST_TMP_DIR="$(mktemp -d)"
  mkdir -p "${TEST_TMP_DIR}/bin" "${TEST_TMP_DIR}/repo/config/php" "${TEST_TMP_DIR}/repo/.github/scripts"
  touch \
    "${TEST_TMP_DIR}/repo/config/php/php.ini" \
    "${TEST_TMP_DIR}/repo/config/php/opcache.ini" \
    "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  SMOKE_REPO_ROOT="${TEST_TMP_DIR}/repo"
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
*"LESSSECURE"*)
  case "\${MODE}" in
  required_fail)
    exit 1
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
*"test ! -e"*)
  case "\${MODE}" in
  forbidden_present)
    case "\$*" in
    *"/usr/bin/tar"*)
      exit 1
      ;;
    *)
      exit 0
      ;;
    esac
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
*"--info"*)
  case "\${MODE}" in
  wp_info_fail)
    exit 1
    ;;
  wp_info_bad_output)
    printf 'unexpected output\n'
    exit 0
    ;;
  wp_info_missing_config)
    printf 'OS:\tLinux\nPHP binary:\t/usr/bin/php8.5\n'
    exit 0
    ;;
  wp_info_loaded_project)
    printf 'PHP binary:\t/usr/bin/php8.5\nWP-CLI global config:\t/usr/local/share/wordpress/wp-cli.config.yml\nWP-CLI project config:\t/var/www/html/wp-cli.yml\n'
    exit 0
    ;;
  wp_info_warning)
    printf 'PHP binary:\t/usr/bin/php8.5\nWP-CLI global config:\t/usr/local/share/wordpress/wp-cli.config.yml\n'
    printf 'PHP Warning: open_basedir restriction in effect.\n' >&2
    exit 0
    ;;
  *)
    printf 'OS:\tLinux\nPHP binary:\t/usr/bin/php8.5\nWP-CLI global config:\t/usr/local/share/wordpress/wp-cli.config.yml\n'
    exit 0
    ;;
  esac
  ;;
*"base missing disable"*)
  case "\${MODE}" in
  base_profile_fail)
    exit 1
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
*"cron missing disable"*)
  case "\${MODE}" in
  cron_directive_fail)
    exit 1
    ;;
  *)
    exit 0
    ;;
  esac
  ;;
*"--skip-packages --version"*)
  case "\${MODE}" in
  cron_wp_version_fail)
    exit 1
    ;;
  cron_wp_version_bad_output)
    printf 'unexpected banner\n'
    exit 0
    ;;
  cron_wp_version_warning)
    printf 'WP-CLI 3.0.1\n'
    printf 'PHP Warning: open_basedir restriction in effect.\n' >&2
    exit 0
    ;;
  *)
    printf 'WP-CLI 3.0.1\n'
    exit 0
    ;;
  esac
  ;;
*"PHP_INI_SCAN_DIR=:/etc/php/current/cli-cron"*)
  case "\${MODE}" in
  cron_runtime_fail)
    exit 1
    ;;
  cron_runtime_bad_output)
    printf 'Missing extension: imagick\n'
    exit 0
    ;;
  *)
    printf 'SMOKE_OK\n'
    exit 0
    ;;
  esac
  ;;
*"--entrypoint /usr/local/bin/php"*)
  case "\${MODE}" in
  runtime_fail)
    exit 1
    ;;
  runtime_bad_output)
    printf 'Missing extension: imagick\n'
    exit 0
    ;;
  *)
    printf 'SMOKE_OK\n'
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

test_usage_outputs_help() {
  local output
  output="$(usage)"
  assert_contains "Usage:" "${output}"
  assert_contains "<IMAGE_TAG>" "${output}"
  assert_contains "<EXPECTED_PHP_VERSION>" "${output}"
  assert_contains "SMOKE_REPO_ROOT" "${output}"
}

test_main_help_short() {
  local output
  output="$(main -h)"
  assert_contains "Usage:" "${output}"
}

test_help_flag_exits_zero() {
  local exit_code
  local output
  set +e
  output="$(main --help 2>&1)"
  exit_code=$?
  set -e
  assert_equals "0" "${exit_code}"
  assert_contains "Usage:" "${output}"
}

test_missing_arguments_fails() {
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

test_cleanup_empty_and_removes_tmp_dir() {
  local output
  local temp_dir
  SMOKE_TMP_DIR=""
  output="$(
    cleanup 2>&1
    cleanup 2>&1
  )"
  assert_equals "" "${output}"

  temp_dir="$(mktemp -d)"
  SMOKE_TMP_DIR="${temp_dir}"
  output="$(cleanup 2>&1)"
  assert_equals "" "${output}"
  assert_directory_not_exists "${temp_dir}"
}

test_check_dependencies_success_and_missing() {
  local exit_code
  local output
  install_mock_docker happy
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" check_dependencies
  assert_successful_code

  set +e
  output="$( (PATH="${TEST_TMP_DIR}/bin" check_dependencies) 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing required commands" "${output}"
}

test_resolve_repo_root_auto_and_preset() {
  SMOKE_REPO_ROOT=""
  resolve_repo_root
  assert_file_exists "${SMOKE_REPO_ROOT}/config/php/php.ini"

  SMOKE_REPO_ROOT="${TEST_TMP_DIR}/repo"
  resolve_repo_root
  assert_equals "${TEST_TMP_DIR}/repo" "${SMOKE_REPO_ROOT}"
}

test_validate_inputs_rejects_empty_and_invalid_args() {
  local exit_code
  local output

  set +e
  output="$( (validate_inputs "" "8.5") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing required argument: <IMAGE_TAG>" "${output}"

  set +e
  output="$( (validate_inputs "${TEST_IMAGE}" "") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing required argument: <EXPECTED_PHP_VERSION>" "${output}"

  set +e
  output="$( (validate_inputs "${TEST_IMAGE}" "invalid") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Invalid PHP version format" "${output}"

  set +e
  output="$( (validate_inputs "${TEST_IMAGE}" "8.5.1") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Invalid PHP version format" "${output}"
}

test_validate_inputs_rejects_missing_config() {
  local exit_code
  local output
  rm -f "${SMOKE_REPO_ROOT}/config/php/opcache.ini"
  set +e
  output="$( (validate_inputs "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing config file" "${output}"
}

test_validate_inputs_rejects_missing_smoke_php() {
  local exit_code
  local output
  rm -f "${SMOKE_REPO_ROOT}/.github/scripts/smoke-test-fpm.php"
  set +e
  output="$( (validate_inputs "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  assert_contains "Missing smoke PHP script" "${output}"
}

test_main_happy_path_passes() {
  local docker_log
  local log_contents
  local exit_code
  local output
  docker_log="${TEST_TMP_DIR}/docker.log"
  install_mock_docker happy
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  MOCK_DOCKER_LOG="${docker_log}"
  export MOCK_DOCKER_LOG
  set +e
  output="$(main "${TEST_IMAGE}" "8.5" 2>&1)"
  exit_code=$?
  set -e
  unset MOCK_DOCKER_LOG
  PATH="${TEST_ORIG_PATH}"
  log_contents="$(cat "${docker_log}")"
  assert_equals "0" "${exit_code}"
  assert_contains "All checks passed" "${output}"
  assert_contains "PHP_INI_SCAN_DIR=:/etc/php/current/cli-cron" "${log_contents}"
  assert_contains "WP_CLI_SYSTEM_SETTINGS_PATH" "${log_contents}"
  assert_contains "/var/www/html/wp-cli.yml:ro" "${log_contents}"
}

test_verify_forbidden_binaries_fails_when_present() {
  local exit_code
  local output
  install_mock_docker forbidden_present
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_forbidden_binaries "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "Forbidden binary unexpectedly exists" "${output}"
  assert_contains "/usr/bin/tar" "${output}"
}

test_verify_required_binaries_fails_on_nonzero_exit() {
  local exit_code
  local output
  install_mock_docker required_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_required_binaries_and_env "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "Required binaries or environment check failed" "${output}"
}

test_verify_wp_cli_info_fails_on_error() {
  local exit_code
  local output
  install_mock_docker wp_info_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_wp_cli_info "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "wp --info failed" "${output}"
}

test_verify_wp_cli_info_fails_on_missing_php_binary() {
  local exit_code
  local output
  install_mock_docker wp_info_bad_output
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_wp_cli_info "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "missing PHP binary line" "${output}"
}

test_verify_wp_cli_info_fails_on_missing_global_config() {
  local exit_code
  local output
  install_mock_docker wp_info_missing_config
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_wp_cli_info "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "missing immutable WP_CLI_CONFIG_PATH" "${output}"
}

test_verify_wp_cli_info_fails_when_project_config_loaded() {
  local exit_code
  local output
  install_mock_docker wp_info_loaded_project
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_wp_cli_info "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "unexpectedly loaded project wp-cli.yml" "${output}"
}

test_verify_wp_cli_info_fails_on_php_warning() {
  local exit_code
  local output
  install_mock_docker wp_info_warning
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_wp_cli_info "${TEST_IMAGE}") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "unexpected PHP warning" "${output}"
  assert_contains "open_basedir restriction in effect." "${output}"
}

test_verify_php_profiles_failures() {
  local exit_code
  local output
  SMOKE_TMP_DIR="${TEST_TMP_DIR}"

  install_mock_docker base_profile_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "Base CLI PHP profile check failed" "${output}"

  install_mock_docker cron_runtime_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "Cron PHP profile runtime checks failed" "${output}"

  install_mock_docker cron_runtime_bad_output
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "Cron PHP profile runtime checks did not return SMOKE_OK" "${output}"

  install_mock_docker cron_directive_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "Cron PHP profile directive check failed" "${output}"

  install_mock_docker cron_wp_version_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "wp --skip-packages --version failed under cli-cron" "${output}"

  install_mock_docker cron_wp_version_bad_output
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "missing WP-CLI banner" "${output}"

  install_mock_docker cron_wp_version_warning
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_profiles "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "unexpected PHP warning" "${output}"
  assert_contains "open_basedir restriction in effect." "${output}"
}

test_prepare_hostile_wp_cli_yml_success_and_failure() {
  local work_dir
  local exit_code
  work_dir="$(mktemp -d)"
  SMOKE_TMP_DIR="${work_dir}"
  prepare_hostile_wp_cli_yml
  assert_file_exists "${work_dir}/hostile-wp-cli.yml"
  rm -rf "${work_dir}"

  work_dir="$(mktemp -d)"
  SMOKE_TMP_DIR="${work_dir}"
  cat >"${TEST_TMP_DIR}/bin/chmod" <<'EOF'
#!/usr/bin/env bash
exit 1
EOF
  chmod 0755 "${TEST_TMP_DIR}/bin/chmod"
  set +e
  (PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" prepare_hostile_wp_cli_yml) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"
}

test_verify_php_runtime_fails_on_error() {
  local exit_code
  local output
  SMOKE_TMP_DIR="${TEST_TMP_DIR}"
  install_mock_docker runtime_fail
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_runtime "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "PHP CLI runtime checks failed" "${output}"
}

test_verify_php_runtime_fails_without_smoke_ok() {
  local exit_code
  local output
  SMOKE_TMP_DIR="${TEST_TMP_DIR}"
  install_mock_docker runtime_bad_output
  PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}"
  set +e
  output="$( (verify_php_runtime "${TEST_IMAGE}" "8.5") 2>&1)"
  exit_code=$?
  set -e
  PATH="${TEST_ORIG_PATH}"
  assert_equals "1" "${exit_code}"
  assert_contains "did not return SMOKE_OK" "${output}"
}

test_prepare_smoke_php_success_and_failures() {
  local work_dir
  local exit_code
  work_dir="$(mktemp -d)"
  SMOKE_TMP_DIR="${work_dir}"
  prepare_smoke_php
  assert_file_exists "${work_dir}/smoke.php"
  rm -rf "${work_dir}"

  work_dir="$(mktemp -d)"
  SMOKE_TMP_DIR="${work_dir}"
  rm -f "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  set +e
  (prepare_smoke_php) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"

  work_dir="$(mktemp -d)"
  SMOKE_TMP_DIR="${work_dir}"
  touch "${TEST_TMP_DIR}/repo/.github/scripts/smoke-test-fpm.php"
  cat >"${TEST_TMP_DIR}/bin/chmod" <<'EOF'
#!/usr/bin/env bash
exit 1
EOF
  chmod 0755 "${TEST_TMP_DIR}/bin/chmod"
  set +e
  (PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" prepare_smoke_php) >/dev/null 2>&1
  exit_code=$?
  set -e
  assert_equals "1" "${exit_code}"
  rm -rf "${work_dir}"
}

test_main_trace_enabled() {
  local trace_output
  install_mock_docker happy
  trace_output="$(PATH="${TEST_TMP_DIR}/bin:${TEST_ORIG_PATH}" TRACE=1 main "${TEST_IMAGE}" "8.5" 2>&1)"
  assert_contains "All checks passed" "${trace_output}"
}

test_entrypoint_execution() {
  local output
  output="$(
    export BASH_SOURCE_OVERRIDE="./.github/scripts/smoke-test-cli.sh"
    source ./.github/scripts/smoke-test-cli.sh --help
  )"
  assert_contains "Usage:" "${output}"
}
