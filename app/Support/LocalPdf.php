<?php
namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;

final class LocalPdf
{
    public function download(string $template, array $data, string $filename): Response
    {
        $options = new Options([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
            'allowedProtocols' => ['file://' => ['rules' => []]], 'chroot' => base_path('vendor/dompdf/dompdf'),
            'defaultFont' => 'DejaVu Sans',
        ]);
        $document = new Dompdf($options);
        $document->setPaper('A4');
        $document->loadHtml(view($template, $data)->render(), 'UTF-8');
        $document->render();
        return response($document->output(['compress' => !app()->environment('testing')]), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
