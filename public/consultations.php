<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Session;
use App\Core\Validator;
use App\Exceptions\AuthorizationException;
use App\Exceptions\ValidationException;
use App\Models\Medicine;
use App\Models\Prescription;


try {
    $user = AccessControl::requirePermission('conduct_consultation');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$today = date('Y-m-d');
$isDoctorRole = $user->getRoleName() === 'Doctor';

// Find doctor profile linked to this logged-in account
$docStmt = $pdo->prepare('SELECT * FROM doctors WHERE user_id = :uid LIMIT 1');
$docStmt->execute([':uid' => $user->getId()]);
$doctorProfile = $docStmt->fetch(PDO::FETCH_ASSOC) ?: null;

// Prevent unlinked Doctor accounts from seeing or modifying any patient queue
$unlinkedDoctor = $isDoctorRole && $doctorProfile === null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: consultations.php');
        exit;
    }

    if ($unlinkedDoctor) {
        http_response_code(403);
        die('Your staff account is not linked to a doctor profile yet. Please ask an Administrator to link it in Manage Doctors.');
    }

    $apptId = (int) ($_POST['appointment_id'] ?? 0);
    $validator = new Validator();

    try {
        $validator->validate($_POST, [
            'appointment_id' => 'required|numeric',
            'diagnosis' => 'required|min:2',
        ]);

        $apptStmt = $pdo->prepare('SELECT * FROM appointments WHERE id = :id LIMIT 1');
        $apptStmt->execute([':id' => $apptId]);
        $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

        if (!$appt || $appt['status'] !== 'checked_in') {
            Session::flash('error', 'Only checked-in appointments can be consulted.');
            header('Location: consultations.php');
            exit;
        }

        if ($doctorProfile && (int) $appt['doctor_id'] !== (int) $doctorProfile['id']) {
            throw new AuthorizationException('You can only record consultations for your own appointments.');
        }

        $medIds = $_POST['medicine_id'] ?? [];
        $dosages = $_POST['dosage'] ?? [];
        $frequencies = $_POST['frequency'] ?? [];
        $durations = $_POST['duration'] ?? [];

        $pdo->beginTransaction();

        $insCons = $pdo->prepare(
            'INSERT INTO consultations (appointment_id, doctor_id, patient_id, diagnosis, notes)
             VALUES (:appt_id, :doc_id, :pat_id, :diagnosis, :notes)'
        );
        $insCons->execute([
            ':appt_id' => $apptId,
            ':doc_id' => (int) $appt['doctor_id'],
            ':pat_id' => (int) $appt['patient_id'],
            ':diagnosis' => trim((string) $_POST['diagnosis']),
            ':notes' => trim((string) ($_POST['notes'] ?? '')),
        ]);
        $consultationId = (int) $pdo->lastInsertId();

        // Save zero or more prescribed medicines
        if (is_array($medIds)) {
            foreach ($medIds as $idx => $medIdRaw) {
                $medId = (int) $medIdRaw;
                if ($medId <= 0) {
                    continue;
                }
                $dosage = trim((string) ($dosages[$idx] ?? ''));
                $freq = trim((string) ($frequencies[$idx] ?? ''));
                $dur = trim((string) ($durations[$idx] ?? ''));

                if ($dosage === '' || $freq === '' || $dur === '') {
                    throw new ValidationException(['prescriptions' => 'Dosage, frequency, and duration are required for every selected medicine.']);
                }

                $rx = new Prescription($consultationId, $medId, $dosage, $freq, $dur);
                $rx->save();
            }
        }

        $updAppt = $pdo->prepare("UPDATE appointments SET status = 'completed' WHERE id = :id");
        $updAppt->execute([':id' => $apptId]);

        $pdo->commit();
        AuditLogger::log('CONSULTATION_SAVED', $user->getId(), 'consultation', $consultationId, "Appointment #{$apptId} completed");
        Session::clearOldInput();
        Session::flash('success', 'Consultation and prescriptions saved successfully.');
        header('Location: consultations.php');
        exit;
    } catch (ValidationException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Session::setOldInput($_POST);
        Session::flash('error', implode(' ', $e->getErrors()));
    } catch (AuthorizationException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(403);
        die(e($e->getMessage()));
    }

    header('Location: consultations.php?appt_id=' . $apptId);
    exit;
}

// List today's checked-in patients (scoped to linked doctor profile)
$checkedInList = [];
if (!$unlinkedDoctor) {
    $sql = "SELECT a.*, p.patient_number, p.full_name AS patient_name, p.dob, p.gender, d.full_name AS doctor_name
            FROM appointments a
            INNER JOIN patients p ON a.patient_id = p.id
            INNER JOIN doctors d ON a.doctor_id = d.id
            WHERE a.appointment_date = :today AND a.status = 'checked_in'";
    $params = [':today' => $today];

    if ($doctorProfile) {
        $sql .= ' AND a.doctor_id = :doc_id';
        $params[':doc_id'] = (int) $doctorProfile['id'];
    }
    $sql .= ' ORDER BY a.time_slot ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $checkedInList = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Selected appointment for consultation + patient history
$selectedAppt = null;
$pastPrescriptions = [];
$medicines = Medicine::allActive();

if (!$unlinkedDoctor && !empty($_GET['appt_id'])) {
    $apptId = (int) $_GET['appt_id'];
    $sStmt = $pdo->prepare(
        "SELECT a.*, p.patient_number, p.full_name AS patient_name, p.dob, p.gender, p.address, p.phone
         FROM appointments a
         INNER JOIN patients p ON a.patient_id = p.id
         WHERE a.id = :id AND a.status = 'checked_in' LIMIT 1"
    );
    $sStmt->execute([':id' => $apptId]);
    $selectedAppt = $sStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($selectedAppt) {
        if ($doctorProfile && (int) $selectedAppt['doctor_id'] !== (int) $doctorProfile['id']) {
            http_response_code(403);
            die('Access denied: this patient is not scheduled under your profile.');
        }

        // Audit log every time a doctor views a patient's historical prescriptions
        AuditLogger::log(
            'PATIENT_HISTORY_VIEWED',
            $user->getId(),
            'patient',
            (int) $selectedAppt['patient_id'],
            "Viewed historical prescriptions during appointment #{$apptId}"
        );

        $hStmt = $pdo->prepare(
            'SELECT c.created_at, c.diagnosis, m.name AS medicine_name, m.unit, pr.dosage, pr.frequency, pr.duration
             FROM prescriptions pr
             INNER JOIN consultations c ON pr.consultation_id = c.id
             INNER JOIN medicines m ON pr.medicine_id = m.id
             WHERE c.patient_id = :pat_id
             ORDER BY c.created_at DESC'
        );
        $hStmt->execute([':pat_id' => (int) $selectedAppt['patient_id']]);
        $pastPrescriptions = $hStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$pageTitle = 'Medical Consultations';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>
        Checked-In Patients for Today (<?= e($today) ?>)
        <?php if ($doctorProfile): ?>
            — <?= e($doctorProfile['full_name']) ?> (Room <?= e($doctorProfile['consulting_room']) ?>)
        <?php endif; ?>
    </h2>

    <?php if ($unlinkedDoctor): ?>
        <div class="alert alert-warning">
            Your staff account is not linked to a doctor profile yet. Please ask an Administrator to link your account under <strong>Manage Doctors</strong> before viewing or conducting consultations.
        </div>
    <?php elseif (empty($checkedInList)): ?>
        <p>No checked-in patients waiting right now.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Patient #</th>
                    <th>Patient Name</th>
                    <th>DOB / Gender</th>
                    <?php if (!$doctorProfile): ?>
                        <th>Doctor</th>
                    <?php endif; ?>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($checkedInList as $row): ?>
                    <tr>
                        <td><?= e(substr($row['time_slot'], 0, 5)) ?></td>
                        <td><?= e($row['patient_number']) ?></td>
                        <td><?= e($row['patient_name']) ?></td>
                        <td><?= e($row['dob']) ?> (<?= e($row['gender']) ?>)</td>
                        <?php if (!$doctorProfile): ?>
                            <td><?= e($row['doctor_name']) ?></td>
                        <?php endif; ?>
                        <td><a class="btn" href="consultations.php?appt_id=<?= e($row['id']) ?>">Open Consultation</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if ($selectedAppt): ?>
<div class="card">
    <h2>Consultation: <?= e($selectedAppt['patient_name']) ?> (<?= e($selectedAppt['patient_number']) ?>)</h2>
    <p><strong>DOB:</strong> <?= e($selectedAppt['dob']) ?> | <strong>Gender:</strong> <?= e($selectedAppt['gender']) ?> | <strong>Phone:</strong> <?= e($selectedAppt['phone']) ?></p>

    <h3>Historical Prescriptions</h3>
    <?php if (empty($pastPrescriptions)): ?>
        <p>No prior prescriptions on record.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Diagnosis</th>
                    <th>Medicine</th>
                    <th>Dosage</th>
                    <th>Frequency</th>
                    <th>Duration</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pastPrescriptions as $hp): ?>
                    <tr>
                        <td><?= e($hp['created_at']) ?></td>
                        <td><?= e($hp['diagnosis']) ?></td>
                        <td><?= e($hp['medicine_name']) ?> (<?= e($hp['unit']) ?>)</td>
                        <td><?= e($hp['dosage']) ?></td>
                        <td><?= e($hp['frequency']) ?></td>
                        <td><?= e($hp['duration']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h3 style="margin-top:20px;">Record Outcome &amp; Prescriptions</h3>
    <form method="post" action="consultations.php">
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
        <input type="hidden" name="appointment_id" value="<?= e($selectedAppt['id']) ?>">

        <div class="form-group">
            <label for="diagnosis">Diagnosis</label>
            <textarea id="diagnosis" name="diagnosis" rows="3" required><?= e(Session::old('diagnosis')) ?></textarea>
        </div>

        <div class="form-group">
            <label for="notes">Consultation Notes &amp; Observations</label>
            <textarea id="notes" name="notes" rows="3"><?= e(Session::old('notes')) ?></textarea>
        </div>

        <h4>Prescribed Medicines (Optional — leave blank if none)</h4>
        <div id="rx-rows">
            <?php for ($i = 0; $i < 3; $i++): ?>
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
                    <select name="medicine_id[]" style="width:220px;">
                        <option value="0">-- Select Medicine --</option>
                        <?php foreach ($medicines as $med): ?>
                            <option value="<?= e($med->id) ?>"><?= e($med->name) ?> (<?= e($med->unit) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" name="dosage[]" placeholder="Dosage (e.g. 500mg)" style="width:150px;">
                    <input type="text" name="frequency[]" placeholder="Frequency (e.g. 3x daily)" style="width:160px;">
                    <input type="text" name="duration[]" placeholder="Duration (e.g. 5 days)" style="width:150px;">
                </div>
            <?php endfor; ?>
        </div>

        <button type="submit">Save Consultation &amp; Complete</button>
    </form>
</div>
<?php endif; ?>
<?php
Session::clearOldInput();
require_once __DIR__ . '/../views/footer.php';