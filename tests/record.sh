#!/usr/bin/env bash
# Records the run through akeeba/buildfiles when it is there; otherwise just runs the tests.
# The same in every repository: the original is testing/shim.sh in buildfiles.
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
R="$ROOT/../buildfiles/testing/record.sh"
# A linked worktree: buildfiles is next to the repository it belongs to.
[ -f "$R" ] || R="$(git -C "$ROOT" rev-parse --path-format=absolute --git-common-dir 2>/dev/null)/../../buildfiles/testing/record.sh"
[ -f "$R" ] && exec bash "$R" "$@"
echo "No buildfiles: this test run is not recorded." >&2
shift 2
exec "$@"
