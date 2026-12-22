#!/usr/bin/env python3
"""Stage and hash the production dependency runtime for the Update ZIP.

No extra signing key: runtime.lock.json is shipped inside FOODEX-Update.zip,
which is authenticated by the existing chain (Sigstore build provenance in
Release Factory + SHA-256 enforced by the installed UpdatePackageValidator).
"""
import hashlib, json, os, pathlib, shutil, subprocess, sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from pdf_font_contract import require_fonts  # noqa: E402

root = pathlib.Path(__file__).resolve().parents[1]
backend = root / "backend"
version = (root / "VERSION").read_text().strip()
name = f"deps-{version}"
target = backend / name
if target.exists():
    shutil.rmtree(target)
env = dict(os.environ, COMPOSER_VENDOR_DIR=str(target))
subprocess.run(["composer", "install", "--working-dir", str(backend), "--no-dev", "--prefer-dist",
                "--optimize-autoloader", "--no-interaction", "--no-progress", "--no-scripts"], check=True, env=env)
# The immutable update runtime is staged with --no-scripts, so Composer's
# post-autoload-dump font generation does not run here. Build fonts in CI before
# hashing and attesting runtime.lock.json. bulk_convert.php writes one directory
# per family (target/fonts/core/helvetica.json, target/fonts/dejavu/...).
font_pkg = target / "tecnickcom" / "tc-lib-pdf-font"
font_builder = font_pkg / "util" / "build_fonts.php"
if not font_builder.is_file():
    raise RuntimeError("TCPDF font generator is missing from the staged runtime")
font_env = dict(os.environ)
font_env.pop("COMPOSER_VENDOR_DIR", None)
subprocess.run(["php", str(font_builder)], check=True, env=font_env, cwd=str(backend))
require_fonts(font_pkg)
# Font conversion installs build-only font sources under util/vendor (and a
# util/composer.lock). Generated fonts are self-contained; exclude build-only
# material from the production runtime, its signed lock and the update ZIP.
build_only_vendor = font_builder.parent / "vendor"
if build_only_vendor.is_dir():
    shutil.rmtree(build_only_vendor)
build_only_lock = font_builder.parent / "composer.lock"
if build_only_lock.is_file():
    build_only_lock.unlink()
require_fonts(font_pkg)
installed = json.loads((target / "composer" / "installed.json").read_text())
packages = installed.get("packages", installed)
exts = sorted({r[4:] for p in packages for r in (p.get("require") or {}) if r.startswith("ext-")}
              | {r[4:] for r in json.loads((backend / "composer.json").read_text()).get("require", {}) if r.startswith("ext-")})
files = {str(p.relative_to(target)).replace(os.sep, "/"): hashlib.sha256(p.read_bytes()).hexdigest()
         for p in sorted(target.rglob("*")) if p.is_file()}
for required in ("autoload.php", "composer/installed.json",
                 "tecnickcom/tc-lib-pdf-font/target/fonts/core/helvetica.json"):
    assert required in files, required
(target / "runtime.lock.json").write_text(json.dumps({
    "schema": 1, "version": version, "directory": name,
    "platform": {"php_min": "8.2.0", "extensions": exts},
    "packages": {p["name"]: p.get("version") for p in packages},
    "files": files}, sort_keys=True, separators=(",", ":")))
print(json.dumps({"directory": name, "files": len(files), "packages": len(packages), "extensions": exts}))
