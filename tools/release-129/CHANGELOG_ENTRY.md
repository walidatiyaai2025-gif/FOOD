## 1.0.129 - Bundled Composer runtime and Arkan Database Discovery

- Dashboard Update ZIPs now deliver a CI-built, audited, hash-locked Composer runtime (`backend/deps-1.0.129/`) that the installed 1.0.128 updater can transport without weakening `vendor/` protection.
- Runtime activation verifies every file hash against a signed pin, PHP platform and extensions, and a fresh-process Laravel/PDF/QR probe before an atomic pointer switch; any failure falls back to the previous runtime and the updater restores files and database.
- TCPDF 7 and tc-lib-barcode with generated PDF fonts for invoices, Arabic PDFs and QR codes.
- Includes Arkan Integration settings and schema-only Database Discovery; Arkan imports, synchronization and authority switches remain disabled by default.
- Release Factory proves the real published 1.0.128 to 1.0.129 Dashboard upgrade, data preservation and failed-activation recovery, and verifies signed provenance before publication.
