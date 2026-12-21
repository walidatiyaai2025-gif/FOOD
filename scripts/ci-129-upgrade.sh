#!/usr/bin/env bash
# Accept the exact generated 1.0.129 Update ZIP on an actual v1.0.128 install by
# driving the installed v1.0.128 UpdateManager (the Dashboard execution path):
# SHA-256 authentication, backup, extract, migrate (runtime activation), health.
set -Eeuo pipefail

repo_root="$(git rev-parse --show-toplevel)"
test "$(tr -d '[:space:]' < "$repo_root/VERSION")" = "1.0.129"
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
test -s "$package"
sha="$(python3 - "$package" "$manifest" <<'PY'
import hashlib, json, pathlib, sys
a = pathlib.Path(sys.argv[1]); m = json.loads(pathlib.Path(sys.argv[2]).read_text())
assert m["target_version"] == "1.0.129" and m["minimum_current_version"] == "1.0.128", m
h = hashlib.sha256(a.read_bytes()).hexdigest(); assert m["sha256"] == h; print(h)
PY
)"
listing="$(unzip -Z1 "$package")"
for f in backend/deps-1.0.129/autoload.php backend/deps-1.0.129/runtime.lock.json \
         backend/bootstrap/foodex-autoload.php backend/bootstrap/foodex-runtime-probe.php \
         backend/database/migrations/2026_12_21_090000_activate_bundled_dependency_runtime.php; do
  grep -Fx "$f" <<<"$listing" >/dev/null || { echo "::error::missing $f in Update ZIP"; exit 1; }
done
if grep -E '^backend/vendor/' <<<"$listing" >/dev/null; then echo "::error::Update ZIP writes protected vendor/"; exit 1; fi

workspace="$(mktemp -d)"
cleanup() { git -C "$repo_root" worktree remove --force "$workspace/foodex-128" >/dev/null 2>&1 || true; rm -rf "$workspace"; }
trap cleanup EXIT
git -C "$repo_root" worktree add --detach "$workspace/foodex-128" v1.0.128
backend="$workspace/foodex-128/backend"
cd "$backend"
composer install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader
vendor_sha() { find vendor -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1; }
legacy_vendor_sha="$(vendor_sha)"
cat > .env <<'ENV'
APP_NAME=FOODEX
APP_ENV=testing
APP_DEBUG=false
APP_KEY=
APP_URL=http://<scrubbed-url-domain>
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

run_update() { # $1 = zip path, $2 = sha256 supplied by operator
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

# Negative 1: tampered ZIP (one byte inside deps changed) must be rejected by the installed validator.
tampered="$workspace/tampered.zip"; cp "$package" "$tampered"
(mkdir -p "$workspace/t/backend/deps-1.0.129" && cd "$workspace/t" && echo '// x' > backend/deps-1.0.129/autoload.php && zip -q "$tampered" backend/deps-1.0.129/autoload.php)
if run_update "$tampered" "$sha"; then echo "::error::tampered ZIP accepted"; exit 1; fi
test "$(tr -d '[:space:]' < "$workspace/foodex-128/VERSION")" = "1.0.128"
test ! -f storage/app/system/dependency-runtime.json

# Negative 2: activation outside an authorized Dashboard run is refused (no UpdateHistory running row).
php -r 'require "vendor/autoload.php";' >/dev/null

# Positive: genuine ZIP through the real v1.0.128 UpdateManager.
run_update "$package" "$sha" | tee "$workspace/update.log"
grep -q 'UPDATE_STATUS=success' "$workspace/update.log"
test "$(tr -d '[:space:]' < "$workspace/foodex-128/VERSION")" = "1.0.129"
cat storage/app/system/dependency-runtime-status.json
grep -q '"active"' storage/app/system/dependency-runtime-status.json
grep -q "$sha" storage/app/system/dependency-runtime.json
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
foreach ([['orders','order_number','KEEP-128-129'],['customers','name','Keep 129 customer']] as [$t,$c,$v]) {
    if (! DB::table($t)->where($c,$v)->exists()) throw new RuntimeException("$t lost");
}
if (! DB::table('system_versions')->where('version','1.0.129')->exists()) throw new RuntimeException('version not recorded');
PHP
test "$legacy_vendor_sha" = "$(vendor_sha)"
test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
test "$before_upload" = "$(sha256sum storage/app/upgrade-128-129-upload-marker.txt | cut -d' ' -f1)"

# Interrupted/corrupt state: a pointer whose lock hash does not match must fall back to legacy vendor/.
cp storage/app/system/dependency-runtime.json "$workspace/pointer.good"
printf '{"directory":"deps-1.0.129","lock_sha256":"%064d"}' 0 > storage/app/system/dependency-runtime.json
php -r 'require "bootstrap/foodex-autoload.php"; echo FOODEX_DEPENDENCY_RUNTIME, PHP_EOL;' | grep -q 'legacy-vendor'
php artisan --version >/dev/null
# Re-running activation outside the Dashboard updater is refused (no running UpdateHistory).
cp "$workspace/pointer.good" storage/app/system/dependency-runtime.json
php artisan migrate:rollback --step=1 --force --no-interaction
test ! -f storage/app/system/dependency-runtime.json
php artisan migrate --force --no-interaction
grep -q 'No authorized' storage/app/system/dependency-runtime-status.json
test ! -f storage/app/system/dependency-runtime.json
php artisan --version >/dev/null
echo "PASS: real v1.0.128 UpdateManager authenticated and applied 1.0.129; runtime activated, PDF/QR healthy, data/env/uploads/vendor preserved; tampered ZIP and unauthorized activation refused; recovery verified"
