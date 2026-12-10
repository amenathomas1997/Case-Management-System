#!/bin/bash
# Builds and runs the Mac row-keys probe (Probe.swift) with the app's own
# ios/Mac/MacRowKeys.swift. See the top of Probe.swift for what it checks and why.
#
#   bash tests/mac_rowkeys_probe/run.sh
#
# Two runs: as a launched app (one the system will not activate), and without launching (no
# assistive app can ask the process anything). Nothing comes to the front, nothing takes the
# keyboard, no event is posted to the system. Exit status 0 only when both runs passed.
set -u
here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
build="${PROBE_BUILD_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/mac_rowkeys_probe.XXXXXX")}"
mkdir -p "$build"
binary="$build/mac_rowkeys_probe"

# ONLY on GitHub's test Mac (GITHUB_ACTIONS is "true" and VoiceOver is not running). Never on a
# person's own Mac, whatever else is set: this probe makes windows and sends keys inside its own
# process, and a blind person's screen reader must never be put at risk by a test. "VoiceOver is
# not running" is not trusted on its own (it may be restarting). Nothing is built here either,
# so no program is left on disk that could be started by name.
if [ "${GITHUB_ACTIONS:-}" != "true" ] || pgrep -x VoiceOver >/dev/null 2>&1; then
  echo "SKIPPED This probe runs only on GitHub's test Mac. Nothing was built or run."
  exit 0
fi

if ! command -v swiftc >/dev/null 2>&1; then
  echo "FAIL swiftc was not found (Xcode or its command line tools are needed)"
  exit 2
fi

echo "Building the probe with ios/Mac/MacRowKeys.swift"
if ! swiftc -O -parse-as-library -o "$binary" "$here/Probe.swift" "$root/ios/Mac/MacRowKeys.swift"; then
  echo "FAIL the probe did not compile"
  exit 2
fi

# One run, ended after 90 seconds whatever happens (the probe also ends itself after 45).
run_one() {
  "$@" &
  local pid=$!
  # The guard writes nothing and holds no output open, so a pipe after this script is not kept waiting.
  ( exec >/dev/null 2>&1; sleep 90 & wait $!; kill -9 "$pid" ) &
  local guard=$!
  wait "$pid"
  local status=$?
  pkill -P "$guard" 2>/dev/null
  kill "$guard" 2>/dev/null
  wait "$guard" 2>/dev/null
  return $status
}

# Each run is made once. A run that was disturbed (status 4: an assistive app began asking the
# probe for its elements while the checks ran) is a failure and is never made again: something
# that asks is a reason to stop, not to try once more (round 2, WM2-0).
run_mode() {
  run_one "$@"
}

failed=0
echo
echo "== Run 1: launched as an app"
run_mode "$binary" || failed=1
echo
echo "== Run 2: not launched (no assistive app can ask this process anything)"
run_mode env PROBE_UNSERVED=1 "$binary" || failed=1
echo
if [ "$failed" -ne 0 ]; then
  echo "mac_rowkeys_probe: FAILED"
  exit 1
fi
echo "mac_rowkeys_probe: passed"
