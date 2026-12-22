<?php

/*
 * Fresh-process health probe. Usage: php foodex-runtime-probe.php <runtime-dir>
 * Boots Laravel against the candidate runtime without touching the live pointer,
 * then exercises PDF (TCPDF/mPDF/DomPDF, whichever is installed) and QR generation.
 * Prints a single JSON line; exit 0 only if every check passes.
 */

$base = dirname(__DIR__);
$dir = $argv[1] ?? '';
$result = ['ok' => false, 'checks' => []];

try {
    if ($dir === '' || ! is_file($dir.'/autoload.php')) {
        throw new RuntimeException('runtime autoload missing');
    }
    putenv('COMPOSER_VENDOR_DIR='.$dir);
    $_ENV['COMPOSER_VENDOR_DIR'] = $_SERVER['COMPOSER_VENDOR_DIR'] = $dir;
    require $dir.'/autoload.php';
    $app = require $base.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $result['checks']['laravel'] = $app->version();

    $pdf = null;
    if (class_exists(Mpdf\Mpdf::class)) {
        $m = new Mpdf\Mpdf(['tempDir' => sys_get_temp_dir(), 'autoScriptToLang' => true, 'autoLangToFont' => true]);
        $m->WriteHTML('<p dir="rtl">فودكس 1.0.129</p>');
        $pdf = $m->Output('', 'S');
    } elseif (class_exists(Barryvdh\DomPDF\Facade\Pdf::class)) {
        $pdf = Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>FOODEX 1.0.129</p>')->output();
    } elseif (class_exists(TCPDF::class) || is_file($base.'/app/ThirdParty/tcpdf/tcpdf.php')) {
        if (! class_exists(TCPDF::class)) {
            require_once $base.'/app/ThirdParty/tcpdf/tcpdf.php';
        }
        $t = new TCPDF();
        $t->AddPage();
        $t->SetFont('dejavusans', '', 12);
        $t->Write(0, 'FOODEX 1.0.129');
        $pdf = $t->Output('', 'S');
    }
    if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
        throw new RuntimeException('PDF generation failed');
    }
    $result['checks']['pdf_bytes'] = strlen($pdf);

    $qr = null;
    if (class_exists(\Com\Tecnick\Barcode\Barcode::class)) {
        // Canonical QR generator shipped by the pinned tc-lib-barcode runtime.
        $qr = (new \Com\Tecnick\Barcode\Barcode())
            ->getBarcodeObj('QRCODE,H', 'FOODEX-1.0.129', -5, -5, 'black', [-4, -4, -4, -4])
            ->getSvgCode();
    } elseif (class_exists(SimpleSoftwareIO\QrCode\Generator::class)) {
        $qr = (string) (new SimpleSoftwareIO\QrCode\Generator())->format('svg')->generate('FOODEX-1.0.129');
    } elseif (class_exists(Endroid\QrCode\Builder\Builder::class)) {
        $qr = Endroid\QrCode\Builder\Builder::create()->data('FOODEX-1.0.129')->build()->getString();
    } elseif (class_exists(BaconQrCode\Writer::class)) {
        $r = new BaconQrCode\Renderer\ImageRenderer(new BaconQrCode\Renderer\RendererStyle\RendererStyle(120), new BaconQrCode\Renderer\Image\SvgImageBackEnd());
        $qr = (new BaconQrCode\Writer($r))->writeString('FOODEX-1.0.129');
    }
    if (! is_string($qr) || strlen($qr) < 64) {
        throw new RuntimeException('QR generation failed');
    }
    $result['checks']['qr_bytes'] = strlen($qr);
    $result['ok'] = true;
} catch (Throwable $e) {
    $result['error'] = get_class($e).': '.$e->getMessage();
}

echo json_encode($result, JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($result['ok'] ? 0 : 1);
