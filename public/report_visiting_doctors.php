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
        throw new AuthorizationException('Only Administrators and Receptionists can view the visiting doctor schedule.');
    }
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$rows = $pdo->query(
    'SELECT d.doctor_number, d.full_name, d.phone, d.consulting_room, v.next_visit_date, v.visit_duration_minutes
     FROM doctors d
     INNER JOIN visiting_doctor_schedules v ON d.id = v.doctor_id
     WHERE d.doctor_type = \'visiting\' AND d.is_active = 1
     ORDER BY v.next_visit_date ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$tbody = '';
foreach ($rows as $r) {
    $tbody .= '<tr>'
        . '<td>' . e($r['doctor_number']) . '</td>'
        . '<td>' . e($r['full_name']) . '</td>'
        . '<td>' . e($r['phone']) . '</td>'
        . '<td>' . e($r['consulting_room']) . '</td>'
        . '<td>' . e($r['next_visit_date'] ?? 'Not Scheduled') . '</td>'
        . '<td>' . e($r['visit_duration_minutes'] ?? 0) . ' mins</td>'
        . '</tr>';
}

if ($tbody === '') {
    $tbody = '<tr><td colspan="6">No active visiting doctors scheduled.</td></tr>';
}

$html = '<h2>Visiting Doctor Schedule</h2>'
    . '<table><thead><tr><th>Doctor #</th><th>Doctor Name</th><th>Phone</th><th>Room</th><th>Next Visit Date</th><th>Duration</th></tr></thead>'
    . '<tbody>' . $tbody . '</tbody></table>';

PdfReportBuilder::streamHtml('Visiting Doctor Schedule', $html, 'visiting_doctor_schedule.pdf');