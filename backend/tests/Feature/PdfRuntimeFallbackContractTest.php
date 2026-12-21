<?php

namespace Tests\Feature;

use App\Services\SmartOrderingQrAssetService;
use Tests\TestCase;

class PdfRuntimeFallbackContractTest extends TestCase
{
    public function test_dashboard_pdf_factory_keeps_bundled_tcpdf_fallback(): void
    {
        $factory = file_get_contents(app_path('Services/PdfDocumentFactory.php'));

        $this->assertStringContainsString('ThirdParty/tcpdf/tcpdf.php', $factory);
        $this->assertStringContainsString('require_once $bundledRuntime;', $factory);
        $this->assertStringContainsString('class_exists(TCPDF::class)', $factory);
    }

    public function test_smart_ordering_pdf_assets_keep_bundled_tcpdf_fallback(): void
    {
        $service = file_get_contents(app_path('Services/SmartOrderingQrAssetService.php'));

        $this->assertStringContainsString('ThirdParty/tcpdf/tcpdf.php', $service);
        $this->assertStringContainsString('require_once $bundledRuntime;', $service);
        $this->assertStringContainsString('class_exists(\\TCPDF::class)', $service);
    }

    public function test_smart_ordering_qr_svg_uses_supported_barcode_runtime(): void
    {
        $service = app(SmartOrderingQrAssetService::class);
        $svg = $service->svg('https://example.com/menu/test-token');

        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('<rect', $svg);
        $this->assertNotSame($svg, $service->svg('https://example.com/menu/another-token'));
    }
}
