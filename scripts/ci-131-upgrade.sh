#!/usr/bin/env bash
# Exact shipped package acceptance for v1.0.131; execute on isolated CI MySQL service.
set -Eeuo pipefail
test "${GITHUB_ACTIONS:-}" = true
repo_root="$(git rev-parse --show-toplevel)"
test "$(tr -d '[:space:]' < "$repo_root/VERSION")" = 1.0.131
git diff --exit-code v1.0.129 HEAD -- backend/composer.json backend/composer.lock
repo="${GITHUB_REPOSITORY:?}"
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
workspace="$(mktemp -d)"
trap 'rm -rf "$workspace"' EXIT
export FOODEX_CI_PACKAGE="$package"
sha="$(python3 - "$package" "$manifest" <<'PY'
import hashlib,json,pathlib,sys,zipfile
p=pathlib.Path(sys.argv[1]); m=json.loads(pathlib.Path(sys.argv[2]).read_text())
assert m["target_version"]=="1.0.131" and m["minimum_current_version"]=="1.0.130",m
h=hashlib.sha256(p.read_bytes()).hexdigest(); assert m["sha256"]==h
with zipfile.ZipFile(p) as z:
    assert z.testzip() is None
    assert "backend/database/migrations/2026_12_23_100000_add_arkan_convergence_v131_extensions.php" in z.namelist()
    assert not any(part in ("vendor","storage",".env",".git") for n in z.namelist() for part in pathlib.PurePosixPath(n).parts)
print(h)
PY
)"
verify_asset() {
  local version="$1" kind="$2" dir="$workspace/assets-$1"
  mkdir -p "$dir"
  local name="FOODEX-$kind-v$version.zip" sum="FOODEX-$kind-v$version.sha256.txt"
  gh release download "v$version" --repo "$repo" --dir "$dir" --pattern "$name" --pattern "$sum" --clobber
  gh api "repos/$repo/releases/tags/v$version" > "$dir/release.json"
  python3 - "$dir" "$version" "$name" "$sum" <<'PY'
import hashlib,json,pathlib,sys
d=pathlib.Path(sys.argv[1]); version,name,sums=sys.argv[2:]
r=json.loads((d/"release.json").read_text())
assert r["tag_name"]=="v"+version and not r["draft"] and not r["prerelease"]
assert r["author"]["login"]=="github-actions[bot]"
h=hashlib.sha256((d/name).read_bytes()).hexdigest()
assert any(l.split()[0].lower()==h and l.split()[-1].lstrip("*")==name for l in (d/sums).read_text().splitlines() if l.strip())
asset=next(a for a in r["assets"] if a["name"]==name)
assert not asset.get("digest") or asset["digest"]=="sha256:"+h
PY
  gh attestation verify "$dir/$name" --repo "$repo" --signer-workflow "$repo/.github/workflows/release-factory.yml" --deny-self-hosted-runners
}
extract_setup() {
  local version="$1" dest="$2"
  python3 - "$workspace/assets-$version/FOODEX-Setup-v$version.zip" "$dest" "$version" <<'PY'
import pathlib,stat,sys,zipfile
p,d,v=pathlib.Path(sys.argv[1]),pathlib.Path(sys.argv[2]).resolve(),sys.argv[3]
with zipfile.ZipFile(p) as z:
    assert z.testzip() is None
    seen=set()
    for i in z.infolist():
        n=i.filename; pp=pathlib.PurePosixPath(n)
        assert n and "\\" not in n and not n.startswith("/") and ".." not in pp.parts
        assert stat.S_IFMT(i.external_attr>>16)!=stat.S_IFLNK and n not in seen
        assert (d/n).resolve().is_relative_to(d)
        seen.add(n)
    z.extractall(d)
roots={p.parent.parent for p in d.rglob("backend/artisan")}
assert len(roots)==1,roots
root=roots.pop(); assert (root/"VERSION").read_text().strip()==v
assert (root/"backend/vendor/autoload.php").is_file()
print(root)
PY
}
initialize() {
  local version="$1"
  mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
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
ARKAN_REAL_SOURCE_TRIALS_APPROVED=false
ARKAN_RUNTIME_AUTHORITY_APPROVED=false
ARKAN_SCHEDULED_APPLY_APPROVED=false
ARKAN_OPERATIONAL_READS_APPROVED=false
ENV
  php artisan key:generate --force
  php artisan migrate:fresh --force --no-interaction
  php artisan db:seed --class='Database\Seeders\CoreReferenceSeeder' --force --no-interaction
  FOODEX_CI_VERSION="$version" php <<'PHP'
<?php
require is_file('bootstrap/foodex-autoload.php') ? 'bootstrap/foodex-autoload.php' : 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$type = DB::table('store_types')->where('code','B2C')->value('id');
$store = DB::table('stores')->insertGetId(['store_type_id'=>$type,'code'=>'UPGRADE-131','name'=>'CI preserved store','created_at'=>now(),'updated_at'=>now()]);
$customer = DB::table('customers')->insertGetId(['name'=>'CI preserved customer','type'=>'b2c','created_at'=>now(),'updated_at'=>now()]);
DB::table('orders')->insert(['store_id'=>$store,'customer_id'=>$customer,'order_number'=>'KEEP-130-131','channel'=>'b2c','status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
\App\Models\SystemVersion::query()->updateOrCreate(['version'=>getenv('FOODEX_CI_VERSION')],['installed_at'=>now(),'package_hash'=>str_repeat('0',64)]);
file_put_contents(storage_path('app/upgrade-131-marker.txt'),'KEEP_UPLOAD');
PHP
}
run_update() {
  FOODEX_ZIP="$1" FOODEX_SHA="$2" FOODEX_FROM="$3" FOODEX_TO="$4" php <<'PHP'
<?php
require is_file('bootstrap/foodex-autoload.php') ? 'bootstrap/foodex-autoload.php' : 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$path=storage_path('app/private/updates/incoming/ci-'.bin2hex(random_bytes(6)).'.zip');
@mkdir(dirname($path),0750,true);
copy(getenv('FOODEX_ZIP'),$path);
try {
    $m=new \App\Domain\Updater\UpdatePackageManifest(getenv('FOODEX_TO'),getenv('FOODEX_FROM'),getenv('FOODEX_SHA'),'CI exact release upgrade',true);
    $history=app(\App\Domain\Updater\UpdateManager::class)->execute($m,getenv('FOODEX_FROM'),$path,null);
    echo 'UPDATE_STATUS=',$history->status,PHP_EOL;
    exit($history->status==='success'?0:2);
} catch (Throwable $e) {
    echo 'UPDATE_STATUS=failed ',$e->getMessage(),PHP_EOL;
    exit(3);
} finally { @unlink($path); }
PHP
}
vendor_fingerprint() { find vendor -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1; }
assert_data() {
  php <<'PHP'
<?php
require 'bootstrap/foodex-autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
if(!DB::table('orders')->where('order_number','KEEP-130-131')->exists() ||
   !DB::table('customers')->where('name','CI preserved customer')->exists()) throw new RuntimeException('Data not preserved');
if(app(\App\Services\Arkan\ArkanIntegrationSettings::class)->snapshot()['enabled']) throw new RuntimeException('Arkan unexpectedly enabled');
PHP
}
verify_asset 1.0.130 Setup
verify_asset 1.0.129 Setup
verify_asset 1.0.130 Update
for starting_version in 1.0.130 1.0.129; do
  root="$(extract_setup "$starting_version" "$workspace/install-$starting_version")"
  cd "$root/backend"
  initialize "$starting_version"
  if [[ "$starting_version" == "1.0.129" ]]; then
    previous="$workspace/assets-1.0.130/FOODEX-Update-v1.0.130.zip"
    run_update "$previous" "$(sha256sum "$previous"|cut -d' ' -f1)" 1.0.129 1.0.130
  fi
  before_vendor="$(vendor_fingerprint)"
  before_env="$(sha256sum .env|cut -d' ' -f1)"
  before_upload="$(sha256sum storage/app/upgrade-131-marker.txt|cut -d' ' -f1)"
  cp "$package" "$workspace/tampered.zip"; printf x >> "$workspace/tampered.zip"
  if run_update "$workspace/tampered.zip" "$sha" 1.0.130 1.0.131; then
    echo "::error::Tampered package accepted"; exit 1
  fi
  test "$(tr -d '[:space:]' < ../VERSION)" = 1.0.130
  assert_data
  run_update "$package" "$sha" 1.0.130 1.0.131
  test "$(tr -d '[:space:]' < ../VERSION)" = 1.0.131
  php artisan --version
  assert_data
  test "$before_vendor" = "$(vendor_fingerprint)"
  test "$before_env" = "$(sha256sum .env|cut -d' ' -f1)"
  test "$before_upload" = "$(sha256sum storage/app/upgrade-131-marker.txt|cut -d' ' -f1)"
  php -r 'require "bootstrap/foodex-autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); exit(Illuminate\Support\Facades\Schema::hasTable("arkan_customer_item_prices") && App\Models\SystemVersion::query()->where("version","1.0.131")->exists()?0:1);'
  echo "PASS starting=$starting_version actual 130->131 update and preserved records"
done
