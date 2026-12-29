<?php

declare(strict_types=1);

namespace App\Reports;

use Dompdf\Dompdf;
use Dompdf\Options;

class PdfReportBuilder
{
    public static function streamHtml(
        string $title,
        string $bodyHtml,
        string $filename,
        string $orientation = 'portrait',
        bool $download = false
    ): void {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $generatedAt = date('Y-m-d H:i');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    body { font-family: "DejaVu Sans", sans-serif; font-size: 12px; color: #1f2937; margin: 20px; }
    .header { border-bottom: 2px solid #0f5c6e; padding-bottom: 10px; margin-bottom: 18px; }
    .header h1 { margin: 0; color: #0f5c6e; font-size: 20px; }
    .header p { margin: 4px 0 0; color: #4b5563; font-size: 11px; }
    h2 { font-size: 15px; color: #0f5c6e; margin: 16px 0 8px; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th, td { border: 1px solid #d1d5db; padding: 7px 8px; text-align: left; }
    th { background-color: #f3f4f6; font-weight: bold; }
    .meta-box { background: #f8fafc; border: 1px solid #e5e7eb; padding: 10px; margin-bottom: 14px; }
    .bar-wrap { background: #e5e7eb; width: 100%; height: 14px; border-radius: 3px; }
    .bar-fill { background: #0f5c6e; height: 14px; border-radius: 3px; }
    .footer { margin-top: 24px; font-size: 10px; color: #6b7280; border-top: 1px solid #e5e7eb; padding-top: 6px; }
</style>
</head>
<body>
    <div class="header">
        <h1>ChikondiCare Community Health Centre</h1>
        <p>{$title} &bull; Generated on {$generatedAt}</p>
    </div>
    {$bodyHtml}
    <div class="footer">Confidential Health Centre Document &mdash; ChikondiCare System</div>
</body>
</html>
HTML;

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();
        $dompdf->stream($filename, ['Attachment' => $download]);
        exit;
    }
}