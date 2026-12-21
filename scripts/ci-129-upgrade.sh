#!/usr/bin/env bash
# Accept the exact generated 1.0.129 Dashboard Update ZIP on an actual v1.0.128
# MySQL installation: signature, data preservation, runtime activation through
# the shipped migration, fresh-process PDF/QR health, tamper refusal and recovery.
set -Eeuo pipefail

repo_root="$(git rev-parse --show-toplevel)"
test "$(tr -d '[:space:]' < "$repo_root/VERSION")" = "1.0.129"
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
test -s "$package"
test -n "${FOODEX_RUNTIME_TRUST_PUBKEY:-}" || { echo "::error::FOODEX_RUNTIME_TRUST_PUBKEY not set"; exit 1; }
python3 - "$package" "$manifest" <<'PY'
import hashlib, json, pathlib, sys
archive = pathlib.Path(sys.argv[1]); m = json.loads(pathlib.Path(sys.argv[2]).read_text())
assert m["target_version"] == "1.0.129", m["target_version"]
assert m["minimum_current_version"] == "1.0.128", m["minimum_current_version"]
assert m["sha256"] == hashlib.sha256(archive.read_bytes()).hexdigest()
PY
listing="$(unzip -Z1 "$package")"
for f in backend/deps-1.0.129/autoload.php backend/deps-1.0.129/runtime.lock.json backend/deps-1.0.129/runtime.lock.sig \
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
legacy_vendor_sha="$(find vendor -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)"
cat > .env <<ENV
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
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
ARKAN_SYNC_ENABLED=false
ARKAN_IMPORT_ENABLED=false
FOODEX_RUNTIME_TRUST_PUBKEY=${FOODEX_RUNTIME_TRUST_PUBKEY}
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
file_put_contents(storage_path('app/upgrade-128-129-upload-marker.txt'), 'KEEP_UPLOAD_BYTES');
PHP
before_env="$(sha256sum .env | cut -d' ' -f1)"
before_upload="$(sha256sum storage/app/upgrade-128-129-upload-marker.txt | cut -d' ' -f1)"

# --- Negative: tampered runtime must be refused and legacy vendor kept ---
tamper="$workspace/tamper"; mkdir -p "$tamper"
cp -a "$workspace/foodex-128" "$tamper/site"
unzip -q -o "$package" -d "$tamper/site"
echo '// tampered' >> "$tamper/site/backend/deps-1.0.129/autoload.php"
(cd "$tamper/site/backend" && php artisan optimize:clear >/dev/null && php artisan migrate --force --no-interaction)
test ! -f "$tamper/site/backend/storage/app/system/dependency-runtime.json"
grep -q '"legacy-vendor"' "$tamper/site/backend/storage/app/system/dependency-runtime-status.json"
(cd "$tamper/site/backend" && php artisan --version >/dev/null)
rm -rf "$tamper"

# --- Positive: genuine Update ZIP over v1.0.128 ---
unzip -q -o "$package" -d "$workspace/foodex-128"
test "$(tr -d '[:space:]' < "$workspace/foodex-128/VERSION")" = "1.0.129"
test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
php artisan optimize:clear
php artisan migrate --force --no-interaction
grep -q '"active"' storage/app/system/dependency-runtime-status.json || { cat storage/app/system/dependency-runtime-status.json; exit 1; }
test -f storage/app/system/dependency-runtime.json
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
if (! DB::table('orders')->where('order_number','KEEP-128-129')->exists()) throw new RuntimeException('order lost');
if (! DB::table('customers')->where('name','Keep 129 customer')->exists()) throw new RuntimeException('customer lost');
if (! DB::table('migrations')->where('migration','2026_12_21_090000_activate_bundled_dependency_runtime')->exists()) throw new RuntimeException('activation migration not recorded');
PHP
test "$legacy_vendor_sha" = "$(find vendor -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)"
test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
test "$before_upload" = "$(sha256sum storage/app/upgrade-128-129-upload-marker.txt | cut -d' ' -f1)"

# --- Interrupted update / recovery: corrupt pointer must fall back to legacy vendor ---
cp storage/app/system/dependency-runtime.json "$workspace/pointer.good"
printf '{"directory":"deps-1.0.129","lock_sha256":"%064d"}' 0 > storage/app/system/dependency-runtime.json
php -r 'require "bootstrap/foodex-autoload.php"; echo FOODEX_DEPENDENCY_RUNTIME, PHP_EOL;' | grep -q 'legacy-vendor'
php artisan --version >/dev/null
cp "$workspace/pointer.good" storage/app/system/dependency-runtime.json
php artisan migrate:rollback --step=1 --force --no-interaction
test ! -f storage/app/system/dependency-runtime.json
php artisan --version >/dev/null
php artisan migrate --force --no-interaction
test -f storage/app/system/dependency-runtime.json
echo "PASS: v1.0.128 -> v1.0.129 signed runtime activated, PDF/QR healthy, data/env/uploads/vendor preserved, tamper refused, recovery verified"
