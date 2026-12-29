<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Models\Doctor;
use App\Reports\ExcelReportBuilder;
use App\Reports\PdfReportBuilder;


try {
    $user = AccessControl::requireLogin();
    if (!in_array($user->getRoleName(), ['Administrator', 'Receptionist', 'Doctor'], true)) {
        throw new AuthorizationException('Access denied.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$date = trim((string) ($_GET['date'] ?? date('Y-m-d')));
$doctorId = (int) ($_GET['doctor_id'] ?? 0);
$format = (string) ($_GET['format'] ?? 'pdf');

// Doctors can only export their own daily list
if ($user->getRoleName() === 'Doctor') {
    $dStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = :uid LIMIT 1');
    $dStmt->execute([':uid' => $user->getId()]);
    $doctorId = (int) ($dStmt->fetchColumn() ?: 0);
}

$doctor = Doctor::findById($doctorId);
if (!$doctor) {
    http_response_code(404);
    die('Doctor not found.');
}

$stmt = $pdo->prepare(
    'SELECT a.time_slot, p.patient_number, p.full_name AS patient_name, p.phone, a.status
     FROM appointments a
     INNER JOIN patients p ON a.patient_id = p.id
     WHERE a.doctor_id = :doc_id AND a.appointment_date = :appt_date
     ORDER BY a.time_slot ASC'
);
$stmt->execute([':doc_id' => $doctorId, ':appt_date' => $date]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($format === 'excel') {
    $excelRows = array_map(fn(array $r): array => [
        substr($r['time_slot'], 0, 5),
        $r['patient_number'],
        $r['patient_name'],
        $r['phone'],
        strtoupper($r['status']),
    ], $rows);

    ExcelReportBuilder::downloadSheet(
        'Daily Appointments',
        "Appointments for {$doctor->getFullName()} ({$date})",
        ['Time Slot', 'Patient Number', 'Patient Name', 'Phone', 'Status'],
        $excelRows,
        "appointments_{$doctor->getDoctorNumber()}_{$date}.xlsx"
    );
}

$tbody = '';
foreach ($rows as $r) {
    $tbody .= '<tr>'
        . '<td>' . e(substr($r['time_slot'], 0, 5)) . '</td>'
        . '<td>' . e($r['patient_number']) . '</td>'
        . '<td>' . e($r['patient_name']) . '</td>'
        . '<td>' . e($r['phone']) . '</td>'
        . '<td>' . e(strtoupper($r['status'])) . '</td>'
        . '</tr>';
}
if ($tbody === '') {
    $tbody = '<tr><td colspan="5">No appointments scheduled for this date.</td></tr>';
}

$html = '<div class="meta-box"><h2>Daily Appointment List</h2>'
    . '<p><strong>Doctor:</strong> ' . e($doctor->getFullName()) . ' (' . e($doctor->getDoctorNumber()) . ') &bull; <strong>Room:</strong> ' . e($doctor->getConsultingRoom()) . '</p>'
    . '<p><strong>Date:</strong> ' . e($date) . '</p></div>'
    . '<table><thead><tr><th>Time</th><th>Patient #</th><th>Patient Name</th><th>Phone</th><th>Status</th></tr></thead>'
    . '<tbody>' . $tbody . '</tbody></table>';

PdfReportBuilder::streamHtml('Daily Appointment List', $html, "appointments_{$doctor->getDoctorNumber()}_{$date}.pdf");