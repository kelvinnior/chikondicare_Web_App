<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Models\Doctor;


try {
    $user = AccessControl::requirePermission('view_reports');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$roleName = $user->getRoleName();
$doctors = Doctor::allActive();

// Find linked doctor profile if logged in as a Doctor
$linkedDoctorId = 0;
if ($roleName === 'Doctor') {
    $dStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = :uid LIMIT 1');
    $dStmt->execute([':uid' => $user->getId()]);
    $linkedDoctorId = (int) ($dStmt->fetchColumn() ?: 0);
}

$pageTitle = 'Reports';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>ChikondiCare Reports (<?= e($roleName) ?>)</h2>
    <p>Generate PDF documents and Excel spreadsheets based on your role permissions.</p>
</div>

<?php if (in_array($roleName, ['Administrator', 'Receptionist', 'Doctor'], true)): ?>
<div class="card">
    <h3>1. Daily Appointment List per Doctor (PDF &amp; Excel)</h3>
    <form method="get" action="report_daily_appointments.php" target="_blank" style="display:flex; gap:10px; flex-wrap:wrap; align-items:end;">
        <div>
            <label for="appt_date">Date</label>
            <input type="date" id="appt_date" name="date" required value="<?= date('Y-m-d') ?>" style="width:170px;">
        </div>
        <?php if ($roleName === 'Doctor'): ?>
            <input type="hidden" name="doctor_id" value="<?= e($linkedDoctorId) ?>">
        <?php else: ?>
            <div>
                <label for="doctor_id_1">Doctor</label>
                <select id="doctor_id_1" name="doctor_id" required style="width:220px;">
                    <?php foreach ($doctors as $doc): ?>
                        <option value="<?= e($doc->getId()) ?>"><?= e($doc->getFullName()) ?> (<?= e($doc->getDoctorNumber()) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <button type="submit" name="format" value="pdf">Download / View PDF</button>
        <button type="submit" name="format" value="excel" style="background:#166534;">Export Excel (.xlsx)</button>
    </form>
</div>
<?php endif; ?>

<?php if (in_array($roleName, ['Administrator', 'Doctor'], true)): ?>
<div class="card">
    <h3>2. Patient List per Doctor (Excel)</h3>
    <form method="get" action="report_doctor_patients.php" style="display:flex; gap:10px; flex-wrap:wrap; align-items:end;">
        <?php if ($roleName === 'Doctor'): ?>
            <input type="hidden" name="doctor_id" value="<?= e($linkedDoctorId) ?>">
        <?php else: ?>
            <div>
                <label for="doctor_id_2">Doctor</label>
                <select id="doctor_id_2" name="doctor_id" required style="width:220px;">
                    <?php foreach ($doctors as $doc): ?>
                        <option value="<?= e($doc->getId()) ?>"><?= e($doc->getFullName()) ?> (<?= e($doc->getDoctorNumber()) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <button type="submit" style="background:#166534;">Export Patient List (.xlsx)</button>
    </form>
</div>

<div class="card">
    <h3>3. Patient Prescription Record (PDF)</h3>
    <form method="get" action="report_prescription.php" target="_blank" style="display:flex; gap:10px; flex-wrap:wrap; align-items:end;">
        <div>
            <label for="patient_number">Patient Number</label>
            <input type="text" id="patient_number" name="patient_number" placeholder="e.g. CHK-2026-0001" required style="width:220px;">
        </div>
        <button type="submit">Generate Prescription PDF</button>
    </form>
</div>
<?php endif; ?>

<?php if (in_array($roleName, ['Administrator', 'Receptionist'], true)): ?>
<div class="card">
    <h3>4. Visiting Doctor Schedule (PDF)</h3>
    <form method="get" action="report_visiting_doctors.php" target="_blank">
        <button type="submit">Generate Visiting Doctor Schedule PDF</button>
    </form>
</div>
<?php endif; ?>

<?php if ($roleName === 'Administrator'): ?>
<div class="card">
    <h3>5. Revenue &amp; Attendance Summary (PDF with Chart &amp; Excel)</h3>
    <form method="get" action="report_revenue_summary.php" target="_blank" style="display:flex; gap:10px; flex-wrap:wrap; align-items:end;">
        <div>
            <label for="start_date">Start Date</label>
            <input type="date" id="start_date" name="start_date" required value="<?= date('Y-m-01') ?>" style="width:170px;">
        </div>
        <div>
            <label for="end_date">End Date</label>
            <input type="date" id="end_date" name="end_date" required value="<?= date('Y-m-d') ?>" style="width:170px;">
        </div>
        <button type="submit" name="format" value="pdf">Generate Summary PDF</button>
        <button type="submit" name="format" value="excel" style="background:#166534;">Export Summary Excel (.xlsx)</button>
    </form>
</div>
<?php endif; ?>
<?php
require_once __DIR__ . '/../views/footer.php';