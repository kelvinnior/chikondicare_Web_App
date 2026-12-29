<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Session;
use App\Core\Validator;
use App\Exceptions\AuthorizationException;
use App\Exceptions\SlotUnavailableException;
use App\Exceptions\ValidationException;
use App\Models\Appointment;
use App\Models\Doctor;


try {
    $user = AccessControl::requirePermission('manage_appointments');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$allDoctors = Doctor::allActive();

// Standard 30-minute clinic slots
$timeSlots = [
    '08:00:00', '08:30:00', '09:00:00', '09:30:00', '10:00:00', '10:30:00',
    '11:00:00', '11:30:00', '13:00:00', '13:30:00', '14:00:00', '14:30:00',
    '15:00:00', '15:30:00', '16:00:00', '16:30:00',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: appointments.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');
    $validator = new Validator();

    if ($action === 'book') {
        try {
            $validator->validate($_POST, [
                'patient_id' => 'required|numeric',
                'doctor_id' => 'required|numeric',
                'appointment_date' => 'required|date|date_not_past',
                'time_slot' => 'required',
            ]);

            $appt = Appointment::book(
                (int) $_POST['patient_id'],
                (int) $_POST['doctor_id'],
                trim((string) $_POST['appointment_date']),
                trim((string) $_POST['time_slot']),
                $user->getId()
            );

            AuditLogger::log('APPOINTMENT_BOOKED', $user->getId(), 'appointment', $appt->id, 'Booked appointment');
            Session::flash('success', "Appointment booked (#{$appt->id}) for {$appt->appointmentDate} at " . substr($appt->timeSlot, 0, 5) . '.');
            header('Location: appointments.php?confirmed_id=' . $appt->id);
            exit;
        } catch (ValidationException $e) {
            Session::flash('error', implode(' ', $e->getErrors()));
        } catch (SlotUnavailableException $e) {
            Session::flash('error', $e->getMessage());
        }
        header('Location: appointments.php');
        exit;
    }

    if ($action === 'cancel') {
        try {
            $validator->validate($_POST, [
                'appointment_id' => 'required|numeric',
                'cancellation_reason' => 'required|min:3|max:255',
            ]);

            $appt = Appointment::findById((int) $_POST['appointment_id']);
            if (!$appt || $appt->status !== 'booked') {
                Session::flash('error', 'Only booked appointments can be cancelled.');
            } else {
                $appt->cancel(trim((string) $_POST['cancellation_reason']));
                AuditLogger::log('APPOINTMENT_CANCELLED', $user->getId(), 'appointment', $appt->id, $appt->cancellationReason);
                Session::flash('success', 'Appointment cancelled and time slot released.');
            }
        } catch (ValidationException $e) {
            Session::flash('error', implode(' ', $e->getErrors()));
        }
        header('Location: appointments.php');
        exit;
    }
}

// Patient lookup for booking
$lookupQuery = trim((string) ($_GET['patient_lookup'] ?? ''));
$selectedPatientId = (int) ($_GET['patient_id'] ?? 0);
$targetDate = trim((string) ($_GET['target_date'] ?? date('Y-m-d')));
$matchingPatients = [];
$chosenPatient = null;

if ($lookupQuery !== '') {
    $stmt = $pdo->prepare(
        'SELECT p.*, d.full_name AS primary_doctor_name
         FROM patients p
         INNER JOIN doctors d ON p.primary_doctor_id = d.id
         WHERE p.patient_number = :exact OR p.dob = :dob OR p.full_name LIKE :like
         LIMIT 20'
    );
    $stmt->execute([
        ':exact' => $lookupQuery,
        ':dob' => $lookupQuery,
        ':like' => '%' . $lookupQuery . '%',
    ]);
    $matchingPatients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($matchingPatients) === 1 && $selectedPatientId === 0) {
        $selectedPatientId = (int) $matchingPatients[0]['id'];
    }
}

if ($selectedPatientId > 0) {
    $stmt = $pdo->prepare(
        'SELECT p.*, d.full_name AS primary_doctor_name
         FROM patients p
         INNER JOIN doctors d ON p.primary_doctor_id = d.id
         WHERE p.id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $selectedPatientId]);
    $chosenPatient = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Build slot availability for chosen patient on targetDate
$primarySlots = [];
$alternativeDoctors = [];
if ($chosenPatient && $targetDate >= date('Y-m-d')) {
    $primaryDoc = Doctor::findById((int) $chosenPatient['primary_doctor_id']);
    if ($primaryDoc) {
        foreach ($timeSlots as $slot) {
            if ($primaryDoc->isAvailableOn($targetDate, $slot)) {
                $primarySlots[] = $slot;
            }
        }
    }

    foreach ($allDoctors as $doc) {
        if ($doc->getId() === (int) $chosenPatient['primary_doctor_id']) {
            continue;
        }
        $free = [];
        foreach ($timeSlots as $slot) {
            if ($doc->isAvailableOn($targetDate, $slot)) {
                $free[] = $slot;
            }
        }
        if (!empty($free)) {
            $alternativeDoctors[] = ['doctor' => $doc, 'slots' => $free];
        }
    }
}

// Search, filter & paginate appointments list
$filterDate = trim((string) ($_GET['filter_date'] ?? ''));
$filterDoctor = (int) ($_GET['filter_doctor'] ?? 0);
$filterStatus = trim((string) ($_GET['filter_status'] ?? ''));
$filterQuery = trim((string) ($_GET['q'] ?? ''));
$allowedPerPage = [10, 25, 50];
$rawPerPage = filter_input(INPUT_GET, 'per_page', FILTER_VALIDATE_INT);
$perPage = ($rawPerPage !== false && $rawPerPage !== null && in_array($rawPerPage, $allowedPerPage, true))
    ? $rawPerPage
    : 10;
$page = max(1, (int) ($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$where = [];
$params = [];
if ($filterDate !== '') {
    $where[] = 'a.appointment_date = :f_date';
    $params[':f_date'] = $filterDate;
}
if ($filterDoctor > 0) {
    $where[] = 'a.doctor_id = :f_doc';
    $params[':f_doc'] = $filterDoctor;
}
if ($filterStatus !== '') {
    $where[] = 'a.status = :f_status';
    $params[':f_status'] = $filterStatus;
}
if ($filterQuery !== '') {
    $where[] = '(p.patient_number LIKE :f_q OR p.full_name LIKE :f_q)';
    $params[':f_q'] = '%' . $filterQuery . '%';
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM appointments a INNER JOIN patients p ON a.patient_id = p.id {$whereSql}"
);
$countStmt->execute($params);
$totalRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$listStmt = $pdo->prepare(
    "SELECT a.*, p.patient_number, p.full_name AS patient_name, d.full_name AS doctor_name, d.consulting_room
     FROM appointments a
     INNER JOIN patients p ON a.patient_id = p.id
     INNER JOIN doctors d ON a.doctor_id = d.id
     {$whereSql}
     ORDER BY a.appointment_date DESC, a.time_slot ASC
     LIMIT :limit OFFSET :offset"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$appointments = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Appointments';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Book Appointment</h2>
    <form method="get" action="appointments.php" style="display:flex; gap:10px; flex-wrap:wrap; align-items:end;">
        <div>
            <label for="patient_lookup">Patient Number, Name, or DOB (YYYY-MM-DD)</label>
            <input type="text" id="patient_lookup" name="patient_lookup" required value="<?= e($lookupQuery) ?>" style="width:260px;">
        </div>
        <div>
            <label for="target_date">Preferred Date</label>
            <input type="date" id="target_date" name="target_date" min="<?= date('Y-m-d') ?>" value="<?= e($targetDate) ?>" style="width:170px;">
        </div>
        <button type="submit">Find Patient &amp; Slots</button>
    </form>

    <?php if (count($matchingPatients) > 1): ?>
        <p style="margin-top:12px;"><strong>Select matching patient:</strong></p>
        <ul>
            <?php foreach ($matchingPatients as $mp): ?>
                <li>
                    <a href="appointments.php?patient_id=<?= e($mp['id']) ?>&target_date=<?= urlencode($targetDate) ?>&patient_lookup=<?= urlencode($lookupQuery) ?>">
                        <?= e($mp['patient_number']) ?> — <?= e($mp['full_name']) ?> (DOB: <?= e($mp['dob']) ?>)
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($chosenPatient): ?>
        <div class="card" style="background:#f8fafc; margin-top:16px;">
            <h3>Patient: <?= e($chosenPatient['full_name']) ?> (<?= e($chosenPatient['patient_number']) ?>)</h3>
            <p><strong>Primary Doctor:</strong> <?= e($chosenPatient['primary_doctor_name']) ?> | <strong>Date:</strong> <?= e($targetDate) ?></p>

            <h4>Available Slots with Primary Doctor</h4>
            <?php if (!empty($primarySlots)): ?>
                <form method="post" action="appointments.php" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                    <input type="hidden" name="action" value="book">
                    <input type="hidden" name="patient_id" value="<?= e($chosenPatient['id']) ?>">
                    <input type="hidden" name="doctor_id" value="<?= e($chosenPatient['primary_doctor_id']) ?>">
                    <input type="hidden" name="appointment_date" value="<?= e($targetDate) ?>">
                    <select name="time_slot" style="width:160px;">
                        <?php foreach ($primarySlots as $slot): ?>
                            <option value="<?= e($slot) ?>"><?= e(substr($slot, 0, 5)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit">Book with Primary Doctor</button>
                </form>
            <?php else: ?>
                <p class="error-text">Primary doctor has no available slots on <?= e($targetDate) ?>.</p>
            <?php endif; ?>

            <?php if (empty($primarySlots) && !empty($alternativeDoctors)): ?>
                <h4 style="margin-top:14px;">Alternative Available Doctors</h4>
                <?php foreach ($alternativeDoctors as $alt): ?>
                    <form method="post" action="appointments.php" style="display:flex; gap:10px; align-items:center; margin-bottom:8px; flex-wrap:wrap;">
                        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                        <input type="hidden" name="action" value="book">
                        <input type="hidden" name="patient_id" value="<?= e($chosenPatient['id']) ?>">
                        <input type="hidden" name="doctor_id" value="<?= e($alt['doctor']->getId()) ?>">
                        <input type="hidden" name="appointment_date" value="<?= e($targetDate) ?>">
                        <span style="min-width:220px;"><strong><?= e($alt['doctor']->getFullName()) ?></strong> (Room <?= e($alt['doctor']->getConsultingRoom()) ?>)</span>
                        <select name="time_slot" style="width:150px;">
                            <?php foreach ($alt['slots'] as $slot): ?>
                                <option value="<?= e($slot) ?>"><?= e(substr($slot, 0, 5)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit">Book Alternative</button>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Appointments (<?= e($totalRows) ?>)</h2>
    <form method="get" action="appointments.php" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
        <input type="text" name="q" placeholder="Patient # or Name" value="<?= e($filterQuery) ?>" style="width:180px;">
        <input type="date" name="filter_date" value="<?= e($filterDate) ?>" style="width:160px;">
        <select name="filter_doctor" style="width:180px;">
            <option value="0">All Doctors</option>
            <?php foreach ($allDoctors as $doc): ?>
                <option value="<?= e($doc->getId()) ?>" <?= $filterDoctor === $doc->getId() ? 'selected' : '' ?>>
                    <?= e($doc->getFullName()) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="filter_status" style="width:150px;">
            <option value="">All Statuses</option>
            <?php foreach (['booked', 'checked_in', 'completed', 'cancelled'] as $st): ?>
                <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="per_page" style="width:110px;">
            <?php foreach ($allowedPerPage as $size): ?>
                <option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?> / page</option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Filter</button>
        <a class="btn" href="appointments.php" style="background:#64748b;">Reset</a>
    </form>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Date &amp; Time</th>
                <th>Patient</th>
                <th>Doctor (Room)</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($appointments as $a): ?>
                <tr>
                    <td>#<?= e($a['id']) ?></td>
                    <td><?= e($a['appointment_date']) ?> <?= e(substr($a['time_slot'], 0, 5)) ?></td>
                    <td><?= e($a['patient_name']) ?> (<?= e($a['patient_number']) ?>)</td>
                    <td><?= e($a['doctor_name']) ?> (<?= e($a['consulting_room']) ?>)</td>
                    <td><?= e(strtoupper($a['status'])) ?></td>
                    <td>
                        <?php if ($a['status'] !== 'cancelled'): ?>
                            <a class="btn" href="report_confirmation.php?appointment_id=<?= e($a['id']) ?>" target="_blank">Confirmation PDF</a>
                        <?php endif; ?>
                        <?php if ($a['status'] === 'booked'): ?>
                            <form method="post" action="appointments.php" style="display:inline-flex; gap:4px; margin-top:4px;">
                                <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                                <input type="hidden" name="action" value="cancel">
                                <input type="hidden" name="appointment_id" value="<?= e($a['id']) ?>">
                                <input type="text" name="cancellation_reason" placeholder="Cancel reason" required style="width:140px;">
                                <button type="submit" style="background:#b91c1c;">Cancel</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div style="margin-top:14px;">
        <?php if ($page > 1): ?>
            <a class="btn" href="?q=<?= urlencode($filterQuery) ?>&filter_date=<?= urlencode($filterDate) ?>&filter_doctor=<?= $filterDoctor ?>&filter_status=<?= urlencode($filterStatus) ?>&per_page=<?= $perPage ?>&page=<?= $page - 1 ?>">Previous</a>
        <?php endif; ?>
        <span style="margin:0 10px;">Page <?= e($page) ?> of <?= e($totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
            <a class="btn" href="?q=<?= urlencode($filterQuery) ?>&filter_date=<?= urlencode($filterDate) ?>&filter_doctor=<?= $filterDoctor ?>&filter_status=<?= urlencode($filterStatus) ?>&per_page=<?= $perPage ?>&page=<?= $page + 1 ?>">Next</a>
        <?php endif; ?>
    </div>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';