#!/usr/bin/env python3
"""Stage, hash and Ed25519-sign the production dependency runtime for 1.0.129.

Runs on GitHub-hosted runners only. Requires FOODEX_RUNTIME_SIGNING_KEY
(base64 64-byte libsodium secret key) and php with sodium. Output:
backend/deps-<version>/ with runtime.lock.json + runtime.lock.sig.
"""
import base64, hashlib, json, os, pathlib, shutil, subprocess, sys

root = pathlib.Path(__file__).resolve().parents[1]
backend = root / "backend"
version = (root / "VERSION").read_text().strip()
name = f"deps-{version}"
target = backend / name
key = os.environ.get("FOODEX_RUNTIME_SIGNING_KEY", "")
if len(base64.b64decode(key or "", validate=False)) != 64:
    sys.exit("FOODEX_RUNTIME_SIGNING_KEY secret missing or malformed; refusing to build an unsigned runtime")

if target.exists():
    shutil.rmtree(target)
env = dict(os.environ, COMPOSER_VENDOR_DIR=str(target))
subprocess.run(["composer", "install", "--working-dir", str(backend), "--no-dev", "--prefer-dist",
                "--optimize-autoloader", "--no-interaction", "--no-progress", "--no-scripts"], check=True, env=env)
for junk in target.rglob("*"):
    if junk.is_dir() and junk.name in {".git", "tests", "Tests"} and "composer" not in junk.parts:
        shutil.rmtree(junk, ignore_errors=True)

installed = json.loads((target / "composer" / "installed.json").read_text())
packages = installed.get("packages", installed)
exts = sorted({r[4:] for p in packages for r in (p.get("require") or {}) if r.startswith("ext-")}
              | {r[4:] for r in json.loads((backend / "composer.json").read_text()).get("require", {}) if r.startswith("ext-")})
files = {str(p.relative_to(target)).replace(os.sep, "/"): hashlib.sha256(p.read_bytes()).hexdigest()
         for p in sorted(target.rglob("*")) if p.is_file()}
for required in ("autoload.php", "composer/installed.json"):
    assert required in files, required
lock = json.dumps({"schema": 1, "version": version, "directory": name,
                   "platform": {"php_min": "8.2.0", "extensions": exts},
                   "packages": {p["name"]: p.get("version") for p in packages},
                   "files": files}, sort_keys=True, separators=(",", ":"))
(target / "runtime.lock.json").write_text(lock)
sig = subprocess.run(["php", "-r", "echo base64_encode(sodium_crypto_sign_detached(stream_get_contents(STDIN), base64_decode(getenv('FOODEX_RUNTIME_SIGNING_KEY'))));"],
                     input=lock.encode(), capture_output=True, check=True).stdout.decode()
(target / "runtime.lock.sig").write_text(sig)
print(json.dumps({"directory": name, "files": len(files), "packages": len(packages), "extensions": exts}))
