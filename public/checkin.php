<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Session;
use App\Exceptions\AuthorizationException;
use App\Models\Appointment;


try {
    $user = AccessControl::requirePermission('checkin_patient');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$today = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: checkin.php');
        exit;
    }

    $apptId = (int) ($_POST['appointment_id'] ?? 0);
    $appt = Appointment::findById($apptId);

    if (!$appt || $appt->appointmentDate !== $today) {
        Session::flash('error', 'Appointment not found for today.');
    } elseif ($appt->status === 'cancelled') {
        Session::flash('error', 'Cannot check in a cancelled appointment.');
    } elseif ($appt->status !== 'booked') {
        Session::flash('warning', 'This appointment is already checked in or completed.');
    } else {
        $appt->checkIn();
        AuditLogger::log('PATIENT_CHECKED_IN', $user->getId(), 'appointment', $appt->id, 'Marked patient checked in');
        Session::flash('success', "Appointment #{$appt->id} marked as checked in.");
    }

    header('Location: checkin.php');
    exit;
}

$patientNumberSearch = trim((string) ($_GET['patient_number'] ?? ''));

$sql = 'SELECT a.*, p.patient_number, p.full_name AS patient_name, p.dob, d.full_name AS doctor_name, d.consulting_room
        FROM appointments a
        INNER JOIN patients p ON a.patient_id = p.id
        INNER JOIN doctors d ON a.doctor_id = d.id
        WHERE a.appointment_date = :today';
$params = [':today' => $today];

if ($patientNumberSearch !== '') {
    $sql .= ' AND p.patient_number = :p_num';
    $params[':p_num'] = $patientNumberSearch;
}
$sql .= ' ORDER BY a.time_slot ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$todayAppointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Patient Check-In';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Patient Check-In (<?= e($today) ?>)</h2>
    <form method="get" action="checkin.php" style="display:flex; gap:10px; margin-bottom:16px; flex-wrap:wrap;">
        <input type="text" name="patient_number" placeholder="Enter Patient Number (e.g. CHK-2026-0001)" value="<?= e($patientNumberSearch) ?>" style="width:280px;">
        <button type="submit">Verify Patient</button>
        <a class="btn" href="checkin.php" style="background:#64748b;">Show All Today</a>
    </form>

    <?php if (empty($todayAppointments)): ?>
        <p class="error-text">No matching appointments found for today.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Patient #</th>
                    <th>Patient Name</th>
                    <th>DOB</th>
                    <th>Doctor (Room)</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($todayAppointments as $row): ?>
                    <tr>
                        <td><?= e(substr($row['time_slot'], 0, 5)) ?></td>
                        <td><?= e($row['patient_number']) ?></td>
                        <td><?= e($row['patient_name']) ?></td>
                        <td><?= e($row['dob']) ?></td>
                        <td><?= e($row['doctor_name']) ?> (<?= e($row['consulting_room']) ?>)</td>
                        <td><?= e(strtoupper($row['status'])) ?></td>
                        <td>
                            <?php if ($row['status'] === 'booked'): ?>
                                <form method="post" action="checkin.php">
                                    <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                                    <input type="hidden" name="appointment_id" value="<?= e($row['id']) ?>">
                                    <button type="submit">Check In</button>
                                </form>
                            <?php elseif ($row['status'] === 'cancelled'): ?>
                                <span class="error-text">Cancelled — Cannot Check In</span>
                            <?php else: ?>
                                <span>Checked in at <?= e($row['checked_in_at'] ?? '-') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';