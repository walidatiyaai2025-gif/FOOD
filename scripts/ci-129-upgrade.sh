#!/usr/bin/env bash
# Accept the exact 1.0.129 Update ZIP on an actual v1.0.128 install through the
# installed v1.0.128 UpdateManager (Dashboard execution path). The baseline is the
# published FOODEX-Setup-v1.0.128.zip with its originally shipped vendor/.
# Proves: Sigstore provenance of ZIP and runtime lock, tamper refusal, complete
# rollback (files, DB, VERSION, activation pointer), successful activation with
# PDF/QR, data preservation and fail-closed runtime selection.
set -Eeuo pipefail

repo_root="$(git rev-parse --show-toplevel)"
version="$(tr -d '[:space:]' < "$repo_root/VERSION")"; test "$version" = "1.0.129"
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
signer="${GITHUB_REPOSITORY:-walidatiyaai2025-gif/FOOD}/.github/workflows/release-factory.yml"
test -s "$package"
sha="$(python3 - "$package" "$manifest" <<'PY'
import hashlib, json, pathlib, sys
a = pathlib.Path(sys.argv[1]); m = json.loads(pathlib.Path(sys.argv[2]).read_text())
assert m["target_version"] == "1.0.129" and m["minimum_current_version"] == "1.0.128", m
h = hashlib.sha256(a.read_bytes()).hexdigest(); assert m["sha256"] == h; print(h)
PY
)"
listing="$(unzip -Z1 "$package")"
for f in backend/deps-1.0.129/autoload.php backend/deps-1.0.129/runtime.lock.json backend/deps-1.0.129/runtime.lock.sigstore.json \
         backend/deps-1.0.129/sigstore-trusted-root.jsonl backend/bootstrap/foodex-autoload.php backend/bootstrap/foodex-runtime-probe.php \
         backend/app/Support/Runtime/SigstoreBundleVerifier.php \
         backend/database/migrations/2026_11_29_100000_verify_bundled_dependency_runtime_before_schema.php backend/database/migrations/2026_12_21_090000_activate_bundled_dependency_runtime.php; do
  grep -Fx "$f" <<<"$listing" >/dev/null || { echo "::error::missing $f in Update ZIP"; exit 1; }
done
if grep -E '^backend/vendor/' <<<"$listing" >/dev/null; then echo "::error::Update ZIP writes protected vendor/"; exit 1; fi

# Runtime lock provenance, verified with GitHub's verifier against the same identity the server enforces.
unzip -q -o "$package" backend/deps-1.0.129/runtime.lock.json backend/deps-1.0.129/runtime.lock.sigstore.json -d "$RUNNER_TEMP/lockcheck"
gh attestation verify "$RUNNER_TEMP/lockcheck/backend/deps-1.0.129/runtime.lock.json" \
  --bundle "$RUNNER_TEMP/lockcheck/backend/deps-1.0.129/runtime.lock.sigstore.json" \
  --repo "${GITHUB_REPOSITORY}" --signer-workflow "$signer" --deny-self-hosted-runners

workspace="$(mktemp -d)"
cleanup() { rm -rf "$workspace"; }
trap cleanup EXIT

# Baseline = the actual published v1.0.128 Setup ZIP with its shipped vendor/.
# Composer is never run against 1.0.128 (advisories stay enabled; an installed
# server never re-resolves dependencies).
repo="${GITHUB_REPOSITORY:?}"; tag128="v1.0.128"
setup_name="FOODEX-Setup-v1.0.128.zip"; sum_name="FOODEX-Setup-v1.0.128.sha256.txt"
rel="$workspace/rel128"; mkdir -p "$rel"
gh api "repos/$repo/releases/tags/$tag128" > "$rel/release.json"
gh release download "$tag128" --repo "$repo" --dir "$rel" --pattern "$setup_name" --pattern "$sum_name"
python3 - "$rel" "$setup_name" "$sum_name" "$tag128" <<'PY'
import hashlib, json, pathlib, re, sys
rel, setup, sums, tag = pathlib.Path(sys.argv[1]), sys.argv[2], sys.argv[3], sys.argv[4]
r = json.loads((rel / "release.json").read_text())
assert r["tag_name"] == tag and not r["draft"] and not r["prerelease"], "v1.0.128 release identity"
assert r["author"]["login"] == "github-actions[bot]", "v1.0.128 not published by the release workflow"
assets = {a["name"]: a for a in r["assets"]}
assert setup in assets and sums in assets, sorted(assets)
actual = hashlib.sha256((rel / setup).read_bytes()).hexdigest()
listed = [l.split() for l in (rel / sums).read_text().splitlines() if l.strip()]
published = {p[-1].lstrip("*"): p[0].lower() for p in listed if re.fullmatch(r"[0-9a-fA-F]{64}", p[0])}
expected = published.get(setup) or (next(iter(published.values())) if len(published) == 1 else None)
assert expected == actual, f"published SHA-256 mismatch: {expected} != {actual}"
digest = assets[setup].get("digest")
if digest:
    assert digest == "sha256:" + actual, f"GitHub asset digest mismatch: {digest}"
print(f"PASS: {setup} sha256={actual} matches published checksum" + (" and GitHub asset digest" if digest else ""))
PY
if gh attestation verify "$rel/$setup_name" --repo "$repo" --deny-self-hosted-runners > "$rel/attest.log" 2>&1; then
  echo "PASS: v1.0.128 Setup ZIP build provenance verified"
elif grep -qiE 'no attestations found|HTTP 404' "$rel/attest.log"; then
  echo "NOTICE: v1.0.128 predates published attestations; baseline trusted via release identity, published checksum and asset digest"
else
  cat "$rel/attest.log"; echo "::error::v1.0.128 Setup ZIP provenance verification failed"; exit 1
fi
root128="$(python3 - "$rel/$setup_name" "$workspace/install128" <<'PY'
import pathlib, stat, sys, zipfile
src, dest = sys.argv[1], pathlib.Path(sys.argv[2]).resolve()
with zipfile.ZipFile(src) as z:
    bad = z.testzip(); assert bad is None, f"corrupt member {bad}"
    seen = set()
    for i in z.infolist():
        n = i.filename
        assert n and "\\" not in n and not n.startswith("/") and ".." not in pathlib.PurePosixPath(n).parts, f"unsafe path {n!r}"
        assert stat.S_IFMT(i.external_attr >> 16) != stat.S_IFLNK, f"symlink {n!r}"
        assert n not in seen, f"duplicate {n!r}"; seen.add(n)
        assert (dest / n).resolve().is_relative_to(dest), f"escape {n!r}"
    z.extractall(dest)
roots = sorted({p.parent.parent for p in dest.rglob("backend/artisan")})
assert len(roots) == 1, f"expected one installed root, found {roots}; top-level: {sorted(x.name for x in dest.iterdir())}"
r = roots[0]
assert (r / "VERSION").read_text().strip() == "1.0.128", "VERSION is not 1.0.128"
assert (r / "backend/vendor/autoload.php").is_file(), "shipped vendor/ missing"
print(r)
PY
)"
backend="$root128/backend"
echo "Installed v1.0.128 root: $root128"
cd "$backend"
mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
vendor_sha() { find vendor -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1; }
legacy_vendor_sha="$(vendor_sha)"
cat > .env <<'ENV'
APP_NAME=FOODEX
APP_ENV=testing
APP_DEBUG=false
APP_KEY=
APP_URL=http://localhost
LOG_CHANNEL=stderr
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=foodex_upgrade_127
DB_USERNAME=root
DB_PASSWORD=foodex_ci_only
CACHE_STORE=array
SESSION_DRIVER=file
QUEUE_CONNECTION=sync
ARKAN_SYNC_ENABLED=false
ARKAN_IMPORT_ENABLED=false
ENV
php artisan key:generate --force
php artisan migrate:fresh --force --no-interaction
php artisan db:seed --class='Database\Seeders\CoreReferenceSeeder' --force --no-interaction
php <<'PHP'
<?php
use Illuminate\Support\Facades\DB;
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$now = date('Y-m-d H:i:s');
$typeId = DB::table('store_types')->where('code', 'B2C')->value('id') ?? throw new RuntimeException('B2C missing');
$storeId = DB::table('stores')->insertGetId(['store_type_id'=>$typeId,'code'=>'upgrade-129-store','name'=>'Upgrade 129 Store','created_at'=>$now,'updated_at'=>$now]);
$customerId = DB::table('customers')->insertGetId(['name'=>'Keep 129 customer','type'=>'b2c','created_at'=>$now,'updated_at'=>$now]);
DB::table('orders')->insert(['store_id'=>$storeId,'customer_id'=>$customerId,'order_number'=>'KEEP-128-129','channel'=>'b2c','status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
\App\Models\SystemVersion::query()->updateOrCreate(['version'=>'1.0.128'],['installed_at'=>now(),'package_hash'=>str_repeat('0',64)]);
file_put_contents(storage_path('app/upgrade-128-129-upload-marker.txt'), 'KEEP_UPLOAD_BYTES');
PHP
before_env="$(sha256sum .env | cut -d' ' -f1)"
before_upload="$(sha256sum storage/app/upgrade-128-129-upload-marker.txt | cut -d' ' -f1)"

run_update() { # $1 zip, $2 operator sha256
  FOODEX_ZIP="$1" FOODEX_SHA="$2" php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$copy = storage_path('app/private/updates/incoming/ci-'.bin2hex(random_bytes(6)).'.zip');
@mkdir(dirname($copy), 0750, true);
copy(getenv('FOODEX_ZIP'), $copy);
$manifest = new \App\Domain\Updater\UpdatePackageManifest('1.0.129', '1.0.128', getenv('FOODEX_SHA'), 'CI 128->129', true);
try {
    $h = app(\App\Domain\Updater\UpdateManager::class)->execute($manifest, '1.0.128', $copy, null);
    echo 'UPDATE_STATUS=', $h->status, PHP_EOL;
} catch (Throwable $e) {
    echo 'UPDATE_STATUS=failed ', $e->getMessage(), PHP_EOL;
    exit(3);
} finally { @unlink($copy); }
PHP
}
assert_intact_128() {
  test "$(tr -d '[:space:]' < "$root128/VERSION")" = "1.0.128"
  test ! -f storage/app/system/dependency-runtime.json
  php artisan --version >/dev/null
  test "$legacy_vendor_sha" = "$(vendor_sha)"
  test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
  test "$before_upload" = "$(sha256sum storage/app/upgrade-128-129-upload-marker.txt | cut -d' ' -f1)"
  php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); exit(Illuminate\Support\Facades\DB::table("orders")->where("order_number","KEEP-128-129")->exists()?0:1);'
}

# 1. Byte-tampered ZIP with the published digest: rejected by the installed validator.
cp "$package" "$workspace/tampered.zip"
printf 'x' >> "$workspace/tampered.zip"
if run_update "$workspace/tampered.zip" "$sha"; then echo "::error::tampered ZIP accepted"; exit 1; fi
assert_intact_128

# 2. Re-packaged ZIP with a consistent (attacker) digest but no valid provenance:
#    hash check passes, Sigstore verification fails, the update rolls back completely.
cp "$package" "$workspace/unsigned.zip"
zip -q -d "$workspace/unsigned.zip" backend/deps-1.0.129/runtime.lock.sigstore.json
if run_update "$workspace/unsigned.zip" "$(sha256sum "$workspace/unsigned.zip" | cut -d' ' -f1)"; then
  echo "::error::ZIP without provenance activated"; exit 1
fi
assert_intact_128
echo "PASS: unsigned runtime refused; files, DB, VERSION and activation pointer rolled back"

# 3. Genuine attested ZIP.
run_update "$package" "$sha" | tee "$workspace/update.log"
grep -q 'UPDATE_STATUS=success' "$workspace/update.log"
test "$(tr -d '[:space:]' < "$root128/VERSION")" = "1.0.129"
cat storage/app/system/dependency-runtime-status.json
grep -q '"active"' storage/app/system/dependency-runtime-status.json
grep -q "$sha" storage/app/system/dependency-runtime.json
grep -q 'release-factory.yml@refs/heads/main' storage/app/system/dependency-runtime.json
probe="$(php bootstrap/foodex-runtime-probe.php "$backend/deps-1.0.129")"; echo "$probe"
grep -q '"ok":true' <<<"$probe"
php -r 'require "bootstrap/foodex-autoload.php"; echo FOODEX_DEPENDENCY_RUNTIME, PHP_EOL;' | grep -q 'deps-1.0.129'
php artisan --version
php <<'PHP'
<?php
use Illuminate\Support\Facades\DB;
require 'bootstrap/foodex-autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach ([['orders','order_number','KEEP-128-129'],['customers','name','Keep 129 customer'],['system_versions','version','1.0.129']] as [$t,$c,$v]) {
    if (! DB::table($t)->where($c,$v)->exists()) throw new RuntimeException("$t/$v missing");
}
PHP
test "$legacy_vendor_sha" = "$(vendor_sha)"
test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
test "$before_upload" = "$(sha256sum storage/app/upgrade-128-129-upload-marker.txt | cut -d' ' -f1)"

# 4. No silent fallback: corrupt or missing pointer on an activated 1.0.129 refuses to boot.
cp storage/app/system/dependency-runtime.json "$workspace/pointer.good"
python3 - storage/app/system/dependency-runtime.json <<'PY'
import json, sys; p=json.load(open(sys.argv[1])); p["lock_sha256"]="0"*64; json.dump(p, open(sys.argv[1],"w"))
PY
if php artisan --version >/dev/null 2>&1; then echo "::error::corrupt pointer silently fell back"; exit 1; fi
rm storage/app/system/dependency-runtime.json
if php artisan --version >/dev/null 2>&1; then echo "::error::missing pointer silently fell back"; exit 1; fi
FOODEX_FORCE_LEGACY_VENDOR=1 php -r 'require "bootstrap/foodex-autoload.php"; echo FOODEX_DEPENDENCY_RUNTIME, PHP_EOL;' | grep -q legacy-vendor
cp "$workspace/pointer.good" storage/app/system/dependency-runtime.json
php artisan --version >/dev/null

# 5. Rolled-back code (VERSION 1.0.128) with a 1.0.129 pointer uses matching legacy vendor/.
printf '1.0.128\n' > "$root128/VERSION"
php -r 'require "bootstrap/foodex-autoload.php"; echo FOODEX_DEPENDENCY_RUNTIME, PHP_EOL;' | grep -q legacy-vendor
printf '1.0.129\n' > "$root128/VERSION"
echo "PASS: published v1.0.128 Setup ZIP (shipped vendor/, no Composer) upgraded by its own UpdateManager to provenance-verified 1.0.129; PDF/QR healthy; data, env, uploads and vendor preserved; tamper and unsigned packages refused with complete rollback; fail-closed selection verified"
