<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Reports\PdfReportBuilder;


try {
    $user = AccessControl::requireLogin();
    if (!in_array($user->getRoleName(), ['Administrator', 'Receptionist'], true)) {
        throw new AuthorizationException('Only Receptionists and Administrators can print appointment confirmations.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$apptId = (int) ($_GET['appointment_id'] ?? 0);
$pdo = Database::getInstance()->getConnection();
$stmt = $pdo->prepare(
    'SELECT a.*, p.patient_number, p.full_name AS patient_name, p.phone AS patient_phone,
            d.doctor_number, d.full_name AS doctor_name, d.consulting_room
     FROM appointments a
     INNER JOIN patients p ON a.patient_id = p.id
     INNER JOIN doctors d ON a.doctor_id = d.id
     WHERE a.id = :id LIMIT 1'
);
$stmt->execute([':id' => $apptId]);
$appt = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$appt) {
    http_response_code(404);
    die('Appointment not found.');
}

$html = '<div class="meta-box"><h2>Appointment Confirmation Slip</h2>'
    . '<p><strong>Booking Reference:</strong> #' . e($appt['id']) . '</p>'
    . '<p><strong>Patient:</strong> ' . e($appt['patient_name']) . ' (' . e($appt['patient_number']) . ')</p>'
    . '<p><strong>Doctor:</strong> ' . e($appt['doctor_name']) . ' (' . e($appt['doctor_number']) . ')</p>'
    . '<p><strong>Consulting Room:</strong> ' . e($appt['consulting_room']) . '</p>'
    . '<p><strong>Date &amp; Time:</strong> ' . e($appt['appointment_date']) . ' at ' . e(substr($appt['time_slot'], 0, 5)) . '</p>'
    . '<p><strong>Status:</strong> ' . e(strtoupper($appt['status'])) . '</p>'
    . '</div><p>Please arrive 15 minutes early and present your Patient Number at the check-in desk.</p>';

PdfReportBuilder::streamHtml('Appointment Confirmation', $html, "confirmation_{$apptId}.pdf");