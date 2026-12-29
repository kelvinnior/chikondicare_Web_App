<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Reports\PdfReportBuilder;


try {
    $user = AccessControl::requireLogin();
    if (!in_array($user->getRoleName(), ['Administrator', 'Health Care Attendant'], true)) {
        throw new AuthorizationException('Only Health Care Attendants and Administrators can print payment receipts.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$paymentId = (int) ($_GET['payment_id'] ?? 0);
$pdo = Database::getInstance()->getConnection();
$stmt = $pdo->prepare(
    'SELECT pay.*, p.patient_number, p.full_name AS patient_name, d.full_name AS doctor_name, u.full_name AS cashier_name
     FROM payments pay
     INNER JOIN patients p ON pay.patient_id = p.id
     INNER JOIN consultations c ON pay.consultation_id = c.id
     INNER JOIN doctors d ON c.doctor_id = d.id
     INNER JOIN users u ON pay.recorded_by = u.id
     WHERE pay.id = :id LIMIT 1'
);
$stmt->execute([':id' => $paymentId]);
$pay = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$pay) {
    http_response_code(404);
    die('Receipt not found.');
}

$html = '<div class="meta-box"><h2>Official Payment Receipt</h2>'
    . '<p><strong>Receipt Number:</strong> ' . e($pay['receipt_number']) . '</p>'
    . '<p><strong>Date &amp; Time Paid:</strong> ' . e($pay['paid_at']) . '</p>'
    . '<p><strong>Patient:</strong> ' . e($pay['patient_name']) . ' (' . e($pay['patient_number']) . ')</p>'
    . '<p><strong>Consulting Doctor:</strong> ' . e($pay['doctor_name']) . '</p>'
    . '<p><strong>Payment Method:</strong> ' . e($pay['payment_method']) . '</p>'
    . '<p><strong>Amount Paid:</strong> MWK ' . e(number_format((float) $pay['amount'], 2)) . '</p>'
    . '<p><strong>Received By:</strong> ' . e($pay['cashier_name']) . '</p>'
    . '</div>';

PdfReportBuilder::streamHtml('Payment Receipt', $html, "receipt_{$pay['receipt_number']}.pdf");