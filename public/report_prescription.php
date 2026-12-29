<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Reports\PdfReportBuilder;


try {
    $user = AccessControl::requireLogin();
    if (!in_array($user->getRoleName(), ['Administrator', 'Doctor'], true)) {
        throw new AuthorizationException('Only Doctors and Administrators can export patient prescription records.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$patientNumber = trim((string) ($_GET['patient_number'] ?? ''));
$pdo = Database::getInstance()->getConnection();

$pStmt = $pdo->prepare('SELECT * FROM patients WHERE patient_number = :num LIMIT 1');
$pStmt->execute([':num' => $patientNumber]);
$patient = $pStmt->fetch(PDO::FETCH_ASSOC);

if (!$patient) {
    http_response_code(404);
    die('Patient not found.');
}

// If logged in as a Doctor, restrict access to patients they have seen
if ($user->getRoleName() === 'Doctor') {
    $dStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = :uid LIMIT 1');
    $dStmt->execute([':uid' => $user->getId()]);
    $docId = (int) ($dStmt->fetchColumn() ?: 0);

    $seenStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM consultations WHERE patient_id = :pat_id AND doctor_id = :doc_id'
    );
    $seenStmt->execute([':pat_id' => (int) $patient['id'], ':doc_id' => $docId]);
    if ((int) $seenStmt->fetchColumn() === 0) {
        http_response_code(403);
        die('Access denied: you can only view prescription records for patients you have seen.');
    }
}

AuditLogger::log('PRESCRIPTION_REPORT_GENERATED', $user->getId(), 'patient', (int) $patient['id'], 'Generated prescription PDF');

$rxStmt = $pdo->prepare(
    'SELECT c.created_at, c.diagnosis, d.full_name AS doctor_name,
            m.name AS medicine_name, m.unit, pr.dosage, pr.frequency, pr.duration
     FROM prescriptions pr
     INNER JOIN consultations c ON pr.consultation_id = c.id
     INNER JOIN doctors d ON c.doctor_id = d.id
     INNER JOIN medicines m ON pr.medicine_id = m.id
     WHERE c.patient_id = :pat_id
     ORDER BY c.created_at DESC'
);
$rxStmt->execute([':pat_id' => (int) $patient['id']]);
$records = $rxStmt->fetchAll(PDO::FETCH_ASSOC);

$rowsHtml = '';
foreach ($records as $r) {
    $rowsHtml .= '<tr>'
        . '<td>' . e($r['created_at']) . '</td>'
        . '<td>' . e($r['doctor_name']) . '</td>'
        . '<td>' . e($r['diagnosis']) . '</td>'
        . '<td>' . e($r['medicine_name']) . ' (' . e($r['unit']) . ')</td>'
        . '<td>' . e($r['dosage']) . '</td>'
        . '<td>' . e($r['frequency']) . '</td>'
        . '<td>' . e($r['duration']) . '</td>'
        . '</tr>';
}

if ($rowsHtml === '') {
    $rowsHtml = '<tr><td colspan="7">No prescriptions recorded for this patient.</td></tr>';
}

$html = '<div class="meta-box"><h2>Patient Prescription Record</h2>'
    . '<p><strong>Patient:</strong> ' . e($patient['full_name']) . ' (' . e($patient['patient_number']) . ')</p>'
    . '<p><strong>Date of Birth:</strong> ' . e($patient['dob']) . ' | <strong>Gender:</strong> ' . e($patient['gender']) . '</p>'
    . '</div>'
    . '<table><thead><tr><th>Date</th><th>Doctor</th><th>Diagnosis</th><th>Medicine</th><th>Dosage</th><th>Frequency</th><th>Duration</th></tr></thead>'
    . '<tbody>' . $rowsHtml . '</tbody></table>';

PdfReportBuilder::streamHtml('Patient Prescription Record', $html, "prescriptions_{$patient['patient_number']}.pdf", 'landscape');