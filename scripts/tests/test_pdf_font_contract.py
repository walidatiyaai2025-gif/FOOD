import importlib.util
import pathlib
import tempfile
import unittest

_spec = importlib.util.spec_from_file_location(
    "pdf_font_contract", pathlib.Path(__file__).resolve().parents[1] / "pdf_font_contract.py"
)
contract = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(contract)


class PdfFontContractTest(unittest.TestCase):
    def _pkg(self, files):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        pkg = pathlib.Path(tmp.name)
        for rel, data in files.items():
            p = pkg / "target" / "fonts" / rel
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_text(data)
        return pkg

    def test_family_layout_from_bulk_convert_is_accepted(self):
        pkg = self._pkg({"core/helvetica.json": "{}", "core/LICENSE": "Adobe",
                         "dejavu/dejavusans.json": "{}", "dejavu/LICENSE": "Vera"})
        contract.require_fonts(pkg)

    def test_regression_4440_flat_path_is_not_required(self):
        pkg = self._pkg({"core/helvetica.json": "{}", "core/LICENSE": "Adobe",
                         "dejavu/dejavusans.json": "{}", "dejavu/LICENSE": "Vera"})
        self.assertFalse((pkg / "target/fonts/helvetica.json").exists())
        self.assertEqual(contract.missing_fonts(pkg), [])

    def test_missing_or_empty_fonts_fail_closed(self):
        pkg = self._pkg({"core/helvetica.json": "", "core/LICENSE": "Adobe"})
        with self.assertRaises(RuntimeError):
            contract.require_fonts(pkg)
        self.assertIn("core/helvetica.json", contract.missing_fonts(pkg))
        self.assertIn("dejavu/dejavusans.json", contract.missing_fonts(pkg))

    def test_missing_license_fails_closed(self):
        pkg = self._pkg({"core/helvetica.json": "{}", "dejavu/dejavusans.json": "{}", "dejavu/LICENSE": "V"})
        self.assertEqual(contract.missing_fonts(pkg), ["core/LICENSE"])


if __name__ == "__main__":
    unittest.main()
