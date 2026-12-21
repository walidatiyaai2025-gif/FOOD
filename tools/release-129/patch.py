#!/usr/bin/env python3
"""Anchor-checked in-place edits for FOODEX 1.0.129 (non-workflow files)."""
import re
import sys
from pathlib import Path


def edit(path, old, new, count=1):
    p = Path(path)
    s = p.read_text(encoding="utf-8")
    found = s.count(old)
    if found != count:
        sys.exit(f"ANCHOR MISMATCH in {path}: expected {count}, found {found}:\n{old[:200]}")
    p.write_text(s.replace(old, new), encoding="utf-8")
    print(f"patched {path}")


for app in ("customer", "driver", "van"):
    edit(f"apps/{app}_app/pubspec.yaml", "\nversion: 1.0.128+128\n", "\nversion: 1.0.129+129\n")
edit("apps/driver_app/lib/app.dart", "static const _appVersion = '1.0.128';", "static const _appVersion = '1.0.129';")

cl = Path("CHANGELOG.md")
text = cl.read_text(encoding="utf-8")
if "## 1.0.129 -" not in text:
    m = re.search(r"^## ", text, re.M)
    if not m:
        sys.exit("CHANGELOG has no release heading")
    entry = Path(sys.argv[1]).read_text(encoding="utf-8")
    cl.write_text(text[: m.start()] + entry + "\n" + text[m.start():], encoding="utf-8")
    print("patched CHANGELOG.md")

U = "backend/app/Domain/Updater/LaravelUpdateRuntime.php"
edit(U, "use App\\Services\\SchedulerRuntime;\n", "use App\\Services\\SchedulerRuntime;\nuse App\\Support\\Runtime\\DependencyRuntime;\n")
edit(U,
"""        if ($version === '') {
            throw new RuntimeException('Updated release version could not be read.');
        }
    }
""",
"""        if ($version === '') {
            throw new RuntimeException('Updated release version could not be read.');
        }

        $this->assertDependencyRuntimeHealthy();
    }

    private function assertDependencyRuntimeHealthy(): void
    {
        $runtime = DependencyRuntime::forApplication();
        $pin = $runtime->pin();

        if ($pin === null) {
            return;
        }

        $runtime->activatePinned();
        $pointer = $runtime->activePointer();
        if (($pointer['lock_sha256'] ?? null) !== ($pin['lock_sha256'] ?? null)) {
            throw new RuntimeException('Bundled dependency runtime is not active after the update.');
        }
    }
""")

B = "scripts/build-update-bundle.py"
edit(B, 'GENERATED_RUNTIME_DIRS = (\n    "backend/app/ThirdParty/tcpdf",\n)\n',
'''GENERATED_RUNTIME_DIRS = (
    "backend/app/ThirdParty/tcpdf",
)


def dependency_runtime_dirs(repo_root: Path) -> list[str]:
    """CI-staged Composer runtimes (backend/deps-<version>/), never vendor/."""
    backend = repo_root / "backend"
    return sorted(
        path.relative_to(repo_root).as_posix()
        for path in backend.glob("deps-*")
        if path.is_dir() and not path.is_symlink()
    )


def dependency_runtime_metadata(repo_root: Path, target: str, minimum: str, required: bool) -> dict | None:
    dirs = dependency_runtime_dirs(repo_root)
    pin = repo_root / "backend/bootstrap/foodex-runtime-pin.php"
    if not dirs:
        if required:
            raise RuntimeError("A bundled dependency runtime is required but backend/deps-* was not staged.")
        return None
    expected = f"backend/deps-{target}"
    if dirs != [expected]:
        raise RuntimeError(f"Exactly {expected} must be staged; found {dirs}.")
    lock_path = repo_root / expected / "runtime.lock.json"
    lock = json.loads(lock_path.read_text(encoding="utf-8"))
    lock_hash = sha256(lock_path)
    if not pin.is_file() or lock_hash not in pin.read_text(encoding="utf-8"):
        raise RuntimeError("Generated runtime pin does not authorize the staged runtime lock.")
    return {
        "runtime_id": lock["runtime_id"],
        "directory": expected,
        "lock_sha256": lock_hash,
        "composer_lock_sha256": lock.get("composer_lock_sha256"),
        "file_count": len(lock["files"]),
        "platform": lock["platform"],
        "packages": lock["packages"],
        "replaces_vendor": False,
        "activation": "migration 2026_12_21_090000_activate_bundled_dependency_runtime",
        "fallback": "legacy backend/vendor (automatic)",
        "supported_upgrade_sequence": [f"{minimum} -> {target} (single Dashboard Update ZIP)"],
    }
''')
edit(B, "    for generated_dir in GENERATED_RUNTIME_DIRS:\n",
        "    for generated_dir in (*GENERATED_RUNTIME_DIRS, *dependency_runtime_dirs(repo_root)):\n", count=2)
edit(B, '    parser.add_argument("--release-notes", required=True)\n',
        '    parser.add_argument("--release-notes", required=True)\n'
        '    parser.add_argument("--require-dependency-runtime", action="store_true")\n')
edit(B, "    build_zip(repo_root, entries, package)\n",
        "    dependency_runtime = dependency_runtime_metadata(\n"
        "        repo_root, args.target_version, args.minimum_current_version, args.require_dependency_runtime\n"
        "    )\n    build_zip(repo_root, entries, package)\n")
edit(B, '        "requires_full_redeploy": False,\n',
        '        "requires_full_redeploy": False,\n        "dependency_runtime": dependency_runtime,\n')
edit(B, '        names = archive.namelist()\n',
        '        names = archive.namelist()\n'
        '        if len(names) != len(set(names)):\n'
        '            raise RuntimeError("Update ZIP contains duplicate entries.")\n')

gi = Path(".gitignore")
g = gi.read_text(encoding="utf-8")
if "backend/bootstrap/foodex-runtime-pin.php" not in g:
    gi.write_text(g.rstrip("\n") + "\nbackend/bootstrap/foodex-runtime-pin.php\nbackend/deps-*/\n", encoding="utf-8")
    print("patched .gitignore")
print("ALL PATCHES APPLIED")
