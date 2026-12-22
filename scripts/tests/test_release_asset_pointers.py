import hashlib
import importlib.util
import json
import pathlib
import tempfile
import unittest

_path = pathlib.Path(__file__).resolve().parents[1] / "release-asset-pointers.py"
_spec = importlib.util.spec_from_file_location("release_asset_pointers", _path)
rap = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(rap)


class ReleaseAssetPointerTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = pathlib.Path(self.tmp.name)
        (self.root / "Updates").mkdir()
        self.big = self.root / "Updates" / "FOODEX-Update.zip"
        self.big.write_bytes(b"x" * 2048)
        self.small = self.root / "BUILD_INFO.json"
        self.small.write_text("{}")
        self.digest = hashlib.sha256(self.big.read_bytes()).hexdigest()

    def test_gh001_oversized_artifact_becomes_verified_pointer(self):
        written = rap.externalize(self.root, "o/r", "v1.0.129", {"FOODEX-Update.zip": "sha256:" + self.digest}, limit=1024)
        self.assertEqual(len(written), 1)
        self.assertFalse(self.big.exists())
        self.assertTrue(self.small.exists())
        data = json.loads(written[0].read_text())
        self.assertEqual(data["sha256"], self.digest)
        self.assertEqual(data["bytes"], 2048)
        self.assertTrue(data["download_url"].endswith("/o/r/releases/download/v1.0.129/FOODEX-Update.zip"))

    def test_unpublished_or_mismatched_asset_fails_closed(self):
        with self.assertRaises(SystemExit):
            rap.externalize(self.root, "o/r", "v1.0.129", {}, limit=1024)
        with self.assertRaises(SystemExit):
            rap.externalize(self.root, "o/r", "v1.0.129", {"FOODEX-Update.zip": "sha256:" + "0" * 64}, limit=1024)
        self.assertTrue(self.big.exists())

    def test_files_under_limit_are_untouched(self):
        self.assertEqual(rap.externalize(self.root, "o/r", "v1", {}, limit=10 * 1024), [])
        self.assertTrue(self.big.exists())

    def test_verify_pointer_rejects_stale_package(self):
        pointer = self.big.with_name(self.big.name + rap.POINTER_SUFFIX)
        pointer.write_text(json.dumps({"schema": 1, "storage": rap.STORAGE, "name": self.big.name,
                                       "tag": "v1", "bytes": rap.GIT_SAFE_LIMIT + 1, "sha256": self.digest}))
        with self.assertRaises(SystemExit):
            rap.verify_pointer(pointer, self.big, "v1")
        self.big.unlink()
        self.assertEqual(rap.verify_pointer(pointer, self.big, "v1")["sha256"], self.digest)


if __name__ == "__main__":
    unittest.main()
