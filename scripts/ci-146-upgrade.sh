#!/usr/bin/env bash
# Exact shipped package acceptance for cumulative v1.0.146 (141/145 -> 146); execute on isolated CI MySQL service.
set -Eeuo pipefail
test "${GITHUB_ACTIONS:-}" = true
repo_root="$(git rev-parse --show-toplevel)"
test "$(tr -d '[:space:]' < "$repo_root/VERSION")" = 1.0.146
git diff --exit-code v1.0.129 HEAD -- backend/composer.json backend/composer.lock
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
sha="$(python3 - "$package" "$manifest" <<'PY'
import hashlib,json,pathlib,sys,zipfile
p=pathlib.Path(sys.argv[1]); m=json.loads(pathlib.Path(sys.argv[2]).read_text())
assert m["target_version"]=="1.0.146" and m["minimum_current_version"]=="1.0.141",m
assert m.get("contains_migrations") is True, m
migrations = m.get("migrations") or []
assert any("2026_12_25_100000_add_arkan_parity_and_ledger_indexes.php" in item for item in migrations), migrations
h=hashlib.sha256(p.read_bytes()).hexdigest(); assert m["sha256"]==h
with zipfile.ZipFile(p) as z:
    assert z.testzip() is None
    assert z.read("VERSION").decode("utf-8").strip() == "1.0.146"
    assert "backend/app/Services/Arkan/ArkanSafeReadQueryExecutor.php" in z.namelist()
    assert "backend/app/Services/Arkan/ArkanDirectSqlSource.php" in z.namelist()
    assert "backend/app/Services/Arkan/ArkanConnectionFailureClassifier.php" in z.namelist()
    assert "backend/app/Services/Arkan/ArkanArabicRepairService.php" in z.namelist()
    assert "backend/app/Services/Arkan/ArkanSystemDiagnosticService.php" in z.namelist()
    assert "backend/app/Services/SchedulerRuntime.php" in z.namelist()
    assert "backend/database/migrations/2026_12_25_100000_add_arkan_parity_and_ledger_indexes.php" in z.namelist()
    assert not any(part in ("vendor","storage",".env",".git") for n in z.namelist() for part in pathlib.PurePosixPath(n).parts)
print(h)
PY
)"
echo "Verified cumulative v1.0.146 (141/145 -> 146) Update ZIP SHA-256: $sha"
