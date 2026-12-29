#!/usr/bin/env bash
set -euo pipefail

# Release gate for the exact first-run journey documented to the community.
# It intentionally creates every project outside the source checkout.

surface=${1:-all}
pam_bin=${PAM_BIN:-c/build/bin/pam}
script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
owns_gate_root=0
if [[ -n "${PAM_COMMUNITY_GATE_ROOT:-}" ]]; then
  gate_root=${PAM_COMMUNITY_GATE_ROOT}
  mkdir -p "${gate_root}"
else
  gate_root=$(mktemp -d -t pam-community-gate.XXXXXXXX)
  owns_gate_root=1
fi
keep=${PAM_COMMUNITY_GATE_KEEP:-0}
dev_pid=
active_log=

report_error() {
  local status=$?
  trap - ERR
  local line=${1:-unknown}
  local command=${2:-unknown}
  printf 'Community gate: command failed at line %s (exit %s): %s\n' \
    "${line}" "${status}" "${command}" >&2
  if [[ -n "${active_log}" && -f "${active_log}" ]]; then
    printf '%s\n' '--- pam dev log (last 240 lines) ---' >&2
    tail -240 "${active_log}" >&2 || true
  fi
  return "${status}"
}

trap 'report_error "${LINENO}" "${BASH_COMMAND}"' ERR

if [[ ! -x "${pam_bin}" ]]; then
  printf 'Community gate: PAM_BIN is not executable: %s\n' "${pam_bin}" >&2
  exit 66
fi
pam_bin=$(realpath "${pam_bin}")

stop_dev() {
  if [[ -n "${dev_pid}" ]]; then
    kill -- "-${dev_pid}" 2>/dev/null || true
    wait "${dev_pid}" 2>/dev/null || true
    dev_pid=
  fi
}

cleanup() {
  stop_dev
  if command -v adb >/dev/null 2>&1; then
    adb shell am force-stop dev.pam.communitygate.debug >/dev/null 2>&1 || true
    adb shell am force-stop dev.pam.communitygate >/dev/null 2>&1 || true
    adb shell am force-stop dev.pam.communityuigate.debug >/dev/null 2>&1 || true
  fi
  if [[ "${keep}" != 1 && "${owns_gate_root}" == 1 && -d "${gate_root}" ]]; then
    local attempt
    for attempt in 1 2 3 4 5; do
      rm -rf -- "${gate_root}" 2>/dev/null || true
      [[ ! -e "${gate_root}" ]] && break
      sleep 1
    done
    if [[ -e "${gate_root}" ]]; then
      printf 'Community gate: could not remove temporary root after stopping pam dev: %s\n' \
        "${gate_root}" >&2
      return 1
    fi
  fi
}
trap cleanup EXIT INT TERM

run_bounded_server_dev() {
  local directory=$1
  local port=$2
  local entrypoint=$3
  local log=${gate_root}/$(basename "${directory}")-community-dev.log
  active_log=${log}
  (
    cd "${directory}"
    exec setsid env PAM_PORT="${port}" "${pam_bin}" dev "${entrypoint}"
  ) >"${log}" 2>&1 &
  dev_pid=$!

  local deadline=$((SECONDS + ${PAM_COMMUNITY_GATE_TIMEOUT_SECONDS:-900}))
  while (( SECONDS < deadline )); do
    if grep -Eiq 'PAM-E[0-9]+|Fatal error|uncaught|dependency resolution failed' "${log}"; then
      printf 'Community gate: server runtime reported an error in %s\n' "${directory}" >&2
      tail -200 "${log}" >&2
      return 1
    fi
    if curl -fsS --connect-timeout 1 --max-time 2 \
      "http://127.0.0.1:${port}/api/ping" | grep -q 'pong'; then
      stop_dev
      active_log=
      return 0
    fi
    if ! kill -0 "${dev_pid}" 2>/dev/null; then
      wait "${dev_pid}" || true
      dev_pid=
      printf 'Community gate: pam dev exited before readiness in %s\n' "${directory}" >&2
      tail -200 "${log}" >&2
      return 1
    fi
    sleep 1
  done
  printf 'Community gate: pam dev did not become ready in %s\n' "${directory}" >&2
  tail -200 "${log}" >&2
  return 1
}

assert_dependency_install() {
  local directory=$1
  if [[ -f "${directory}/composer.json" ]]; then
    if [[ ! -f "${directory}/composer.lock" ]]; then
      printf 'Community gate: composer.lock is missing in Composer project %s\n' "${directory}" >&2
      return 1
    fi
    if [[ ! -f "${directory}/vendor/autoload.php" ]]; then
      printf 'Community gate: Composer dependencies were not installed in %s\n' "${directory}" >&2
      return 1
    fi
    return 0
  fi

  if [[ -f "${directory}/composer.lock" || -d "${directory}/vendor" ]]; then
    printf 'Community gate: dependency artifacts unexpectedly exist in Composer-free project %s\n' "${directory}" >&2
    return 1
  fi
}

init_server() {
  local template=$1
  local name=$2
  local directory=${gate_root}/${name}
  "${pam_bin}" init "${directory}" --template "${template}" --no-interaction
  assert_dependency_install "${directory}"
  local entrypoint=index.php
  if [[ "${template}" == laravel ]]; then
    entrypoint=pam.php
  fi
  run_bounded_server_dev "${directory}" 31987 "${entrypoint}"
}

init_mobile() {
  local template=$1
  local name=$2
  local application_id=$3
  local directory=${gate_root}/${name}
  command -v adb >/dev/null 2>&1
  adb get-state >/dev/null
  "${pam_bin}" init "${directory}" --template "${template}" --no-interaction \
    --platform android --application-id "${application_id}" --name "Community Gate"
  assert_dependency_install "${directory}"

  local package=${application_id}.debug
  adb shell input keyevent KEYCODE_WAKEUP >/dev/null 2>&1 || true
  adb shell wm dismiss-keyguard >/dev/null 2>&1 || true
  adb shell am force-stop "${package}"
  if adb shell pidof "${package}" 2>/dev/null | grep -Eq '[0-9]'; then
    printf 'Community gate: could not stop the previous %s process\n' "${package}" >&2
    return 1
  fi
  local log=${gate_root}/$(basename "${directory}")-community-dev.log
  active_log=${log}
  (
    cd "${directory}"
    exec setsid "${pam_bin}" dev .
  ) >"${log}" 2>&1 &
  dev_pid=$!
  local expected_content
  if [[ "${template}" == native || "${template}" == mobile ]]; then
    expected_content='Hello from persistent PHP'
  else
    expected_content='Persistent PHP, native UI'
  fi
  await_android_content "${directory}" "${package}" "${expected_content}" android
  stop_dev
  active_log=
  adb shell am force-stop "${package}" >/dev/null 2>&1 || true

  if [[ "${template}" == native || "${template}" == mobile ]]; then
    release_mobile "${directory}" "${application_id}"
  fi
}

# release_mobile <directory> <application id>: what `pam dev` never runs. The
# release-optimized build (release bundle staging, R8, strict on-device
# component compilation), signed with the debug key, installed from dist/ the
# way a tester installs it, opened and tapped once.
release_mobile() {
  local directory=$1
  local package=$2
  local started=${SECONDS}
  (cd "${directory}" && "${pam_bin}" mobile build . --benchmark --abi x86_64)
  local apk
  apk=$(find "${directory}/dist" -maxdepth 1 -type f -name '*-android-benchmark.apk' -print -quit)
  if [[ -z "${apk}" ]]; then
    printf 'Community gate: pam mobile build --benchmark left no APK in %s/dist\n' "${directory}" >&2
    return 1
  fi
  (cd "${directory}/dist" && sha256sum --check --quiet "$(basename "${apk}").sha256")
  printf 'Community gate: release build of %s took %ss\n' "${package}" "$((SECONDS - started))"

  adb uninstall "${package}" >/dev/null 2>&1 || true
  local attempt
  for attempt in 1 2 3; do
    adb install -r "${apk}" && break
    if (( attempt == 3 )); then
      printf 'Community gate: could not install %s\n' "${apk}" >&2
      return 1
    fi
    sleep 5
  done
  adb logcat -b crash -c >/dev/null 2>&1 || true
  adb shell input keyevent KEYCODE_WAKEUP >/dev/null 2>&1 || true
  adb shell wm dismiss-keyguard >/dev/null 2>&1 || true
  adb shell am start -W -n "${package}/dev.pam.nativeapp.PamActivity"
  await_android_content "${directory}" "${package}" 'Hello from persistent PHP' android-release

  local deadline=$((SECONDS + ${PAM_COMMUNITY_GATE_TAP_TIMEOUT_SECONDS:-60}))
  local tapped=0 next_tap=0 ui_dump point
  while (( SECONDS < deadline )); do
    ui_dump=$(android_window_dump)
    if [[ -n "$(printf '%s' "${ui_dump}" | \
      python3 "${script_dir}/find-android-text.py" "${package}" 'Native taps: 1')" ]]; then
      tapped=1
      break
    fi
    point=$(printf '%s' "${ui_dump}" | \
      python3 "${script_dir}/find-android-text.py" "${package}" 'Native taps: 0')
    # One tap, then 10 s for PHP to re-render before trying again: two taps
    # in flight would end at "Native taps: 2".
    if [[ -n "${point}" ]] && (( SECONDS >= next_tap )); then
      local tap_x tap_y
      read -r tap_x tap_y <<<"${point}"
      adb shell input tap "${tap_x}" "${tap_y}"
      next_tap=$((SECONDS + 10))
    fi
    sleep 1
  done
  if [[ "${tapped}" != 1 ]]; then
    printf 'Community gate: the release build of %s never showed "Native taps: 1" after a tap\n' \
      "${package}" >&2
    printf 'Community gate: last UI hierarchy: %.3000s\n' "$(android_window_dump)" >&2
    return 1
  fi
  assert_android_logcat_clean "${directory}" "${package}" android-release
  adb shell am force-stop "${package}" >/dev/null 2>&1 || true
  printf 'Community gate: release build proven for %s (tap handled in PHP; %ss in total)\n' \
    "${package}" "$((SECONDS - started))"
}

android_window_dump() {
  { adb shell uiautomator dump /sdcard/pam-community-window.xml 2>/dev/null && \
    adb shell cat /sdcard/pam-community-window.xml 2>/dev/null; } || true
}

# assert_android_logcat_clean <directory> <package> <label>: the running
# process logged no PAM Native or PHP error. Without `pam dev` (the release
# build), the package must also be absent from the crash buffer.
assert_android_logcat_clean() {
  local directory=$1
  local package=$2
  local label=$3
  # Outside the project: a file in it would be synced and hot-reloaded on
  # every poll, keeping the app busy while the gate waits for it.
  local logcat_file=${gate_root}/$(basename "${directory}")-${label}-logcat.txt
  local pid
  pid=$(adb shell pidof "${package}" 2>/dev/null | tr -d '\r' || true)
  if [[ -n "${pid}" ]]; then
    adb logcat -d --pid="${pid}" -t 400 >"${logcat_file}" 2>&1 || true
  else
    : >"${logcat_file}"
  fi
  if [[ -z "${dev_pid}" ]]; then
    local crash_file=${gate_root}/$(basename "${directory}")-${label}-crash.txt
    adb logcat -b crash -d >"${crash_file}" 2>&1 || true
    if grep -Fq "Process: ${package}," "${crash_file}"; then
      printf 'Community gate: %s crashed\n' "${package}" >&2
      tail -200 "${crash_file}" >&2
      return 1
    fi
  fi
  if grep -Eiq \
    'PluginException|TemplateException|FATAL EXCEPTION|E PamNative:|PAMERR1|Pam Native failed' \
    "${logcat_file}"; then
    printf 'Community gate: native runtime reported an error for %s\n' "${package}" >&2
    tail -400 "${logcat_file}" >&2
    return 1
  fi
}

# await_android_content <directory> <package> <text> <evidence name>: waits
# until the package's own window shows the text, then saves a screenshot to
# <directory>/evidence/<evidence name>.png. While `pam dev` runs (dev_pid), its
# exit fails the wait; without it, a crash of the package does.
await_android_content() {
  local directory=$1
  local package=$2
  local expected_content=$3
  local evidence=$4
  local deadline=$((SECONDS + ${PAM_COMMUNITY_GATE_TIMEOUT_SECONDS:-1200}))
  local last_ui_dump=
  local launcher_anr_dismissals=0
  local missing_since=-1
  while (( SECONDS < deadline )); do
    if adb shell pidof "${package}" 2>/dev/null | grep -Eq '[0-9]'; then
      missing_since=-1
      sleep 3
      local pid
      pid=$(adb shell pidof "${package}" 2>/dev/null | tr -d '\r' || true)
      if [[ -z "${pid}" ]]; then
        printf 'Community gate: %s restarted while collecting evidence; retrying readiness\n' \
          "${package}" >&2
        sleep 2
        continue
      fi
      assert_android_logcat_clean "${directory}" "${package}" "${evidence}"
      local ui_dump
      ui_dump=$(android_window_dump)
      last_ui_dump=${ui_dump}
      local wait_point anr_button=
      # Waiting does not help a launcher that stays hung (a loaded CI
      # emulator showed the dialog 141 times): after five, close it and let
      # Android restart it.
      if (( launcher_anr_dismissals >= 5 )); then
        anr_button=--close
      fi
      wait_point=$(printf '%s' "${ui_dump}" | \
        python3 "${script_dir}/parse-system-anr-wait.py" ${anr_button})
      if [[ -z "${wait_point}" && -n "${anr_button}" ]]; then
        wait_point=$(printf '%s' "${ui_dump}" | python3 "${script_dir}/parse-system-anr-wait.py")
      fi
      if [[ -n "${wait_point}" ]]; then
        local wait_x wait_y
        read -r wait_x wait_y <<<"${wait_point}"
        launcher_anr_dismissals=$((launcher_anr_dismissals + 1))
        printf 'Community gate: %s launcher ANR dialog and retrying %s\n' \
          "$([[ -n "${anr_button}" ]] && echo closing || echo dismissing)" "${package}" >&2
        adb shell input tap "${wait_x}" "${wait_y}"
        sleep 2
        continue
      fi
      if [[ -z "$(printf '%s' "${ui_dump}" | \
        python3 "${script_dir}/find-android-text.py" "${package}" "${expected_content}")" ]]; then
        printf 'Community gate: waiting for rendered content in %s\n' "${package}"
        sleep 2
        continue
      fi
      mkdir -p "${directory}/evidence"
      local screenshot=${directory}/evidence/${evidence}.png
      local screenshot_ok=0
      local screenshot_attempt
      for screenshot_attempt in 1 2 3 4 5; do
        if adb exec-out screencap -p >"${screenshot}" 2>/dev/null &&
          file "${screenshot}" | grep -q 'PNG image data'; then
          screenshot_ok=1
          break
        fi
        printf 'Community gate: screenshot attempt %s/5 failed for %s; retrying\n' \
          "${screenshot_attempt}" "${package}" >&2
        sleep 2
      done
      if [[ "${screenshot_ok}" != 1 ]]; then
        printf 'Community gate: could not capture valid Android evidence for %s\n' \
          "${package}" >&2
        adb devices -l >&2 || true
        return 1
      fi
      printf 'Community gate: Android launch proven for %s (pid %s, screenshot %s)\n' \
        "${package}" "${pid}" "${screenshot}"
      return 0
    fi
    if [[ -n "${dev_pid}" ]]; then
      if ! kill -0 "${dev_pid}" 2>/dev/null; then
        wait "${dev_pid}" || true
        dev_pid=
        printf 'Community gate: pam dev exited before Android launch for %s\n' "${package}" >&2
        tail -240 "${active_log}" >&2
        return 1
      fi
    else
      # No `pam dev` restarts the app: gone for 15 s means it crashed or
      # never started.
      assert_android_logcat_clean "${directory}" "${package}" "${evidence}"
      if (( missing_since < 0 )); then
        missing_since=${SECONDS}
      elif (( SECONDS - missing_since >= 15 )); then
        printf 'Community gate: %s is not running\n' "${package}" >&2
        return 1
      fi
    fi
    sleep 2
  done
  printf 'Community gate: Android launch timed out for %s\n' "${package}" >&2
  if [[ -n "${last_ui_dump}" ]]; then
    printf 'Community gate: last UI hierarchy: %.3000s\n' "${last_ui_dump}" >&2
  fi
  if [[ -n "${active_log}" ]]; then
    tail -240 "${active_log}" >&2
  fi
  return 1
}

# The generated test mounts the first screen like the device does (board
# #800): every native template and starter passes its own `pam test`, and a
# wrong tag, event handler or p-model fails it with the line of the .pam file.
native_template_tests() {
  local core=${gate_root}/native-tests-core
  "${pam_bin}" init "${core}" --template native --no-interaction --platform android
  assert_dependency_install "${core}"
  native_test_passes "${core}" native
  local starter directory
  for starter in blank tabs auth ecommerce chat showcase; do
    directory=${gate_root}/native-tests-${starter}
    "${pam_bin}" init "${directory}" --template native-ui --starter "${starter}" --no-interaction \
      --platform android
    assert_dependency_install "${directory}"
    native_test_passes "${directory}" "native-ui ${starter}"
  done
  directory=${gate_root}/native-tests-auth
  local hello=${directory}/src/Hello.pam
  cp "${hello}" "${gate_root}/native-tests-Hello.pam"
  native_test_fails "${directory}" '<p-btn ' '<p-buton ' 'Unknown Pam Native tag p-buton'
  native_test_fails "${directory}" '@press="submit"' '@press="sumbit"' 'handler sumbit does not exist'
  # shellcheck disable=SC2016 # literal PHP variables in the .pam source
  native_test_fails "${directory}" 'p-model="$email"' 'p-model="$emial"' 'p-model $emial on p-text-field'
  printf 'Community gate: native template tests mount every starter and catch broken screens\n'
}

native_test_passes() {
  local directory=$1
  local label=$2
  local log=${gate_root}/${directory##*/}-test.log
  if ! (cd "${directory}" && "${pam_bin}" test) >"${log}" 2>&1; then
    printf 'Community gate: the generated pam test fails in a new %s project\n' "${label}" >&2
    tail -60 "${log}" >&2
    return 1
  fi
}

# native_test_fails <project> <text> <broken text> <expected error>: breaks
# one occurrence in src/Hello.pam, expects `pam test` to fail naming the
# error and the file line, then restores the file.
native_test_fails() {
  local directory=$1
  local hello=${directory}/src/Hello.pam
  local log=${gate_root}/${directory##*/}-broken-test.log
  python3 - "${hello}" "$2" "$3" <<'PY'
import pathlib
import sys

path, text, broken = pathlib.Path(sys.argv[1]), sys.argv[2], sys.argv[3]
source = path.read_text(encoding="utf-8")
if text not in source:
    sys.exit(f"Community gate: {text!r} is not in {path}")
path.write_text(source.replace(text, broken, 1), encoding="utf-8")
PY
  local status=0
  (cd "${directory}" && "${pam_bin}" test) >"${log}" 2>&1 || status=$?
  cp "${gate_root}/native-tests-Hello.pam" "${hello}"
  if [[ ${status} -eq 0 ]] || ! grep -qF -- "$4" "${log}" || ! grep -Eq 'src/Hello\.pam:[0-9]+' "${log}"; then
    printf 'Community gate: pam test did not report %s at a src/Hello.pam line (exit %s)\n' \
      "$3" "${status}" >&2
    tail -60 "${log}" >&2
    return 1
  fi
}

# The official installer puts only `pam` on PATH, with no system PHP. Run
# the scripts a new project has the way its docs say: the generated
# bin/nimbus and bin/migrate directly (#!/usr/bin/env pam), and Composer's
# vendor/bin proxies (#!/usr/bin/env php) as `pam vendor/bin/<script>`.
pam_only_journey() {
  local bin=${gate_root}/pam-only-bin
  local home=${gate_root}/pam-only-home
  mkdir -p "${bin}" "${home}"
  ln -sfn "${pam_bin}" "${bin}/pam"
  local tool tool_path
  for tool in sh bash env cat ls mkdir rm cp mv ln readlink dirname basename pwd sed grep awk \
    head tail tr cut sort uname id chmod touch find xargs mktemp git unzip tar gzip curl; do
    if tool_path=$(command -v "${tool}"); then
      ln -sfn "${tool_path}" "${bin}/${tool}"
    fi
  done
  if env -i "HOME=${home}" "PATH=${bin}" sh -c 'command -v php' >/dev/null; then
    printf 'Community gate: php is on the PAM-only PATH\n' >&2
    return 1
  fi
  local api=${gate_root}/pam-only-api
  local web=${gate_root}/pam-only-web
  pam_only_step "${gate_root}" pam init "${api}" --template api --no-interaction
  pam_only_step "${api}" ./bin/nimbus list
  pam_only_step "${api}" pam vendor/bin/phpunit --version
  api_generators_journey "${api}"
  pam_only_step "${gate_root}" pam init "${web}" --template web --no-interaction
  pam_only_step "${web}" ./bin/migrate
  pam_only_step "${web}" ./bin/nimbus list
  # The skeleton README's "Start here", with this checkout's skeleton: an
  # exact version that only the path repository provides.
  local skeleton=${gate_root}/pam-only-skeleton
  local repository
  repository=$(printf '{"type":"path","url":"%s","options":{"symlink":false,"versions":{"pushinbr/nimbus-skeleton":"9.9.9"}}}' \
    "$(cd "${script_dir}/../packages/skeleton" && pwd)")
  pam_only_step "${gate_root}" pam composer create-project pushinbr/nimbus-skeleton:9.9.9 "${skeleton}" \
    --no-interaction --repository="${repository}"
  mkdir -p "${skeleton}/storage"
  touch "${skeleton}/storage/database.sqlite"
  pam_only_step "${skeleton}" env DB_CONNECTION=sqlite "DB_DATABASE=${skeleton}/storage/database.sqlite" \
    pam composer migrate
  pam_only_step "${skeleton}" ./bin/nimbus list
  printf 'Community gate: generated scripts, the skeleton and vendor/bin run with PAM alone\n'
}

# api_generators_journey <api app>: make:model, make:migration and make:factory
# work together as generated, and what every make:* generates passes `pam lint`. With Arcano registered (as the factories guide
# does), a seeder that creates factory entities fills a new SQLite file; the
# migration's NOT NULL created_at/updated_at need the entity to set them
# (#1479).
api_generators_journey() {
  local api=$1
  pam_only_step "${api}" pam make:model Product
  pam_only_step "${api}" pam make:migration create_products_table
  pam_only_step "${api}" pam make:factory ProductFactory
  pam_only_step "${api}" pam make:seeder DatabaseSeeder
  # Every generator's output passes the app's own quality contracts (Pint,
  # PHPStan when installed), the four above included.
  local generator
  for generator in 'make:controller ProductController' 'make:job SyncProducts' \
    'make:repository ProductRepository' 'make:request StoreProduct' 'make:resource ProductResource' \
    'make:service PricingService' 'make:test ProductTest' 'make:view products.index' 'make:admin ProductAdmin'; do
    # shellcheck disable=SC2086 # the command and its argument
    pam_only_step "${api}" pam ${generator}
  done
  pam_only_step "${api}" pam lint
  cat >"${api}/database/seeders/DatabaseSeeder.php" <<'PHP'
<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Factories\ProductFactory;
use Nimbus\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        ProductFactory::new()->count(3)->create();
    }
}
PHP
  cat >"${api}/bootstrap/app.php" <<'PHP'
<?php

declare(strict_types=1);

use Nimbus\App;
use Nimbus\Database\ArcanoSchemaCompiler;
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;

$root = dirname(__DIR__);

$app = new App();
$app->provider(new ArcanoServiceProvider(
    DatabaseConfig::fromEnvironment(),
    new ArcanoSchemaCompiler($root . '/app/Models', $root . '/storage/cache/arcano-schema.php', refresh: true),
    migrations: $root . '/database/migrations',
));
$app->routes($root . '/routes.php');

return $app;
PHP
  local database=${api}/storage/database.sqlite
  mkdir -p "${api}/storage"
  pam_only_step "${api}" env DB_CONNECTION=sqlite "DB_DATABASE=${database}" pam exec bin/nimbus migrate:run
  pam_only_step "${api}" env DB_CONNECTION=sqlite "DB_DATABASE=${database}" pam exec bin/nimbus db:seed
  # shellcheck disable=SC2016 # PHP code, expanded by PHP
  pam_only_step "${api}" pam -r '$rows = (new PDO("sqlite:" . $argv[1]))
    ->query("SELECT COUNT(*) FROM products WHERE created_at IS NOT NULL AND updated_at IS NOT NULL")->fetchColumn();
    exit((int) $rows === 3 ? 0 : 1);' "${database}"
  printf 'Community gate: make:model, make:migration and make:factory seed a database as generated\n'
}

# pam_only_step <directory> <command...>: runs it there with the PAM-only
# PATH and an empty HOME, and names the command when it fails.
pam_only_step() {
  local directory=$1
  shift
  if ! (cd "${directory}" && env -i "HOME=${gate_root}/pam-only-home" "PATH=${gate_root}/pam-only-bin" "$@"); then
    printf 'Community gate: "%s" failed with PAM alone in %s\n' "$*" "${directory}" >&2
    return 1
  fi
}

case "${surface}" in
  raw) init_server raw raw-app ;;
  http) init_server http http-app ;;
  laravel) init_server laravel laravel-app ;;
  native|mobile) init_mobile native mobile-app dev.pam.communitygate ;;
  native-ui|mobile-ui) init_mobile native-ui native-ui-app dev.pam.communityuigate ;;
  pam-only) pam_only_journey ;;
  native-tests) native_template_tests ;;
  all)
    pam_only_journey
    native_template_tests
    init_server raw raw-app
    init_server http http-app
    init_server laravel laravel-app
    init_mobile native mobile-app dev.pam.communitygate
    init_mobile native-ui native-ui-app dev.pam.communityuigate
    ;;
  *)
    printf 'Usage: %s [pam-only|native-tests|raw|http|laravel|native|native-ui|all]\n' "$0" >&2
    exit 64
    ;;
esac

printf 'Community first-run gate passed: %s\n' "${surface}"
