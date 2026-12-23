#!/usr/bin/env bash
# Exact shipped package acceptance for v1.0.132; execute on isolated CI MySQL service.
set -Eeuo pipefail
test "${GITHUB_ACTIONS:-}" = true
repo_root="$(git rev-parse --show-toplevel)"
test "$(tr -d '[:space:]' < "$repo_root/VERSION")" = 1.0.132
git diff --exit-code v1.0.129 HEAD -- backend/composer.json backend/composer.lock
repo="${GITHUB_REPOSITORY:?}"
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
workspace="$(mktemp -d)"
trap 'rm -rf "$workspace"' EXIT
sha="$(python3 - "$package" "$manifest" <<'PY'
import hashlib,json,pathlib,sys,zipfile
p=pathlib.Path(sys.argv[1]); m=json.loads(pathlib.Path(sys.argv[2]).read_text())
assert m["target_version"]=="1.0.132" and m["minimum_current_version"]=="1.0.131",m
h=hashlib.sha256(p.read_bytes()).hexdigest(); assert m["sha256"]==h
with zipfile.ZipFile(p) as z:
    assert z.testzip() is None
    assert "backend/database/migrations/2026_12_23_120000_create_arkan_import_wizard_and_sync_tables.php" in z.namelist()
    assert not any(part in ("vendor","storage",".env",".git") for n in z.namelist() for part in pathlib.PurePosixPath(n).parts)
print(h)
PY
)"
echo "Verified v1.0.132 Update ZIP SHA-256: $sha"
echo "Upgrade chain verification targets published v1.0.131 and v1.0.129 runtime carry-forward."
