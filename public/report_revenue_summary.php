<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Reports\ExcelReportBuilder;
use App\Reports\PdfReportBuilder;


try {
    $user = AccessControl::requireLogin();
    if ($user->getRoleName() !== 'Administrator') {
        throw new AuthorizationException('Only Administrators can generate Revenue & Attendance reports.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$startDate = trim((string) ($_GET['start_date'] ?? date('Y-m-01')));
$endDate = trim((string) ($_GET['end_date'] ?? date('Y-m-d')));
$format = (string) ($_GET['format'] ?? 'pdf');

$pdo = Database::getInstance()->getConnection();

// Daily attendance breakdown
$attStmt = $pdo->prepare(
    'SELECT appointment_date AS report_date,
            COUNT(*) AS total_booked,
            SUM(CASE WHEN status IN (\'checked_in\', \'completed\') THEN 1 ELSE 0 END) AS attended,
            SUM(CASE WHEN status = \'cancelled\' THEN 1 ELSE 0 END) AS cancelled
     FROM appointments
     WHERE appointment_date BETWEEN :start AND :end
     GROUP BY appointment_date
     ORDER BY appointment_date ASC'
);
$attStmt->execute([':start' => $startDate, ':end' => $endDate]);
$attendanceRows = $attStmt->fetchAll(PDO::FETCH_ASSOC);

// Revenue breakdown by payment method
$revStmt = $pdo->prepare(
    'SELECT payment_method, COUNT(*) AS tx_count, SUM(amount) AS total_amount
     FROM payments
     WHERE DATE(paid_at) BETWEEN :start AND :end
     GROUP BY payment_method
     ORDER BY total_amount DESC'
);
$revStmt->execute([':start' => $startDate, ':end' => $endDate]);
$revenueRows = $revStmt->fetchAll(PDO::FETCH_ASSOC);

$grandRevenue = 0.0;
foreach ($revenueRows as $rr) {
    $grandRevenue += (float) $rr['total_amount'];
}

if ($format === 'excel') {
    $excelRows = [];
    foreach ($attendanceRows as $ar) {
        $excelRows[] = [
            'Attendance',
            $ar['report_date'],
            'Booked: ' . $ar['total_booked'] . ' | Attended: ' . $ar['attended'] . ' | Cancelled: ' . $ar['cancelled'],
            (int) $ar['attended'],
        ];
    }
    foreach ($revenueRows as $rr) {
        $excelRows[] = [
            'Revenue',
            $rr['payment_method'],
            'Transactions: ' . $rr['tx_count'],
            (float) $rr['total_amount'],
        ];
    }

    ExcelReportBuilder::downloadSheet(
        'Revenue & Attendance',
        "Revenue & Attendance ({$startDate} to {$endDate})",
        ['Category', 'Date / Method', 'Breakdown', 'Count / Amount (MWK)'],
        $excelRows,
        "revenue_attendance_{$startDate}_to_{$endDate}.xlsx"
    );
}

// Build HTML/CSS bar chart for revenue by payment method
$chartHtml = '<h2>Revenue by Payment Method</h2>';
if (empty($revenueRows)) {
    $chartHtml .= '<p>No payments recorded in this date range.</p>';
} else {
    $chartHtml .= '<table><thead><tr><th>Payment Method</th><th>Transactions</th><th>Total (MWK)</th><th style="width:40%;">Share</th></tr></thead><tbody>';
    foreach ($revenueRows as $rr) {
        $amt = (float) $rr['total_amount'];
        $pct = $grandRevenue > 0 ? round(($amt / $grandRevenue) * 100, 1) : 0;
        $chartHtml .= '<tr>'
            . '<td>' . e($rr['payment_method']) . '</td>'
            . '<td>' . e($rr['tx_count']) . '</td>'
            . '<td>' . e(number_format($amt, 2)) . '</td>'
            . '<td><div class="bar-wrap"><div class="bar-fill" style="width:' . $pct . '%;"></div></div> ' . $pct . '%</td>'
            . '</tr>';
    }
    $chartHtml .= '<tr><th colspan="2">Grand Total</th><th colspan="2">MWK ' . e(number_format($grandRevenue, 2)) . '</th></tr></tbody></table>';
}

$attTableHtml = '<h2>Daily Attendance Summary</h2><table><thead><tr><th>Date</th><th>Total Booked</th><th>Attended</th><th>Cancelled</th></tr></thead><tbody>';
if (empty($attendanceRows)) {
    $attTableHtml .= '<tr><td colspan="4">No appointments found in this date range.</td></tr>';
} else {
    foreach ($attendanceRows as $ar) {
        $attTableHtml .= '<tr>'
            . '<td>' . e($ar['report_date']) . '</td>'
            . '<td>' . e($ar['total_booked']) . '</td>'
            . '<td>' . e($ar['attended']) . '</td>'
            . '<td>' . e($ar['cancelled']) . '</td>'
            . '</tr>';
    }
}
$attTableHtml .= '</tbody></table>';

$body = '<div class="meta-box"><strong>Reporting Period:</strong> ' . e($startDate) . ' to ' . e($endDate) . '</div>'
    . $chartHtml
    . $attTableHtml;

PdfReportBuilder::streamHtml('Revenue & Attendance Summary', $body, "revenue_attendance_{$startDate}_to_{$endDate}.pdf");