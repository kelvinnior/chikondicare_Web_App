<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Models\Doctor;
use App\Reports\ExcelReportBuilder;


try {
    $user = AccessControl::requireLogin();
    if (!in_array($user->getRoleName(), ['Administrator', 'Doctor'], true)) {
        throw new AuthorizationException('Access denied.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$doctorId = (int) ($_GET['doctor_id'] ?? 0);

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
    'SELECT patient_number, full_name, dob, gender, phone, address
     FROM patients
     WHERE primary_doctor_id = :doc_id
     ORDER BY full_name ASC'
);
$stmt->execute([':doc_id' => $doctorId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$excelRows = array_map(fn(array $r): array => [
    $r['patient_number'],
    $r['full_name'],
    $r['dob'],
    $r['gender'],
    $r['phone'],
    $r['address'],
], $rows);

ExcelReportBuilder::downloadSheet(
    'Registered Patients',
    "Registered Patients for {$doctor->getFullName()}",
    ['Patient Number', 'Full Name', 'Date of Birth', 'Gender', 'Phone', 'Address'],
    $excelRows,
    "patients_{$doctor->getDoctorNumber()}.xlsx"
);