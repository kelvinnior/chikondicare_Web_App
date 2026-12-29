<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;


$user = AccessControl::requireLogin();
$isAdmin = $user->getRoleName() === 'Administrator';
$pdo = Database::getInstance()->getConnection();
$today = date('Y-m-d');

$canPatients = AccessControl::can('register_patient', $user);
$canAppointments = AccessControl::can('manage_appointments', $user) || AccessControl::can('checkin_patient', $user);
$canConsultations = AccessControl::can('conduct_consultation', $user);
$canPaymentsOrReports = AccessControl::can('record_payment', $user) || AccessControl::can('view_reports', $user);
$canDoctors = AccessControl::can('manage_doctors', $user) || $isAdmin || $canAppointments || $canConsultations;

// Summary metrics
$totalPatients = 0;
if ($canPatients) {
    $totalPatients = (int) $pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
}

$totalDoctors = 0;
$permanentDoctors = 0;
$visitingDoctors = 0;
if ($canDoctors) {
    $dStmt = $pdo->query(
        'SELECT doctor_type, COUNT(*) AS cnt
         FROM doctors
         GROUP BY doctor_type'
    );
    foreach ($dStmt->fetchAll(PDO::FETCH_ASSOC) as $dRow) {
        $docType = (string) $dRow['doctor_type'];
        $cnt = (int) $dRow['cnt'];
        if ($docType === 'visiting') {
            $visitingDoctors = $cnt;
        } else {
            $permanentDoctors += $cnt;
        }
        $totalDoctors += $cnt;
    }
}

$todayAppointmentsCount = 0;
$checkedInCount = 0;
$statusCounts = [
    'booked' => 0,
    'checked_in' => 0,
    'completed' => 0,
    'cancelled' => 0,
];

if ($canAppointments || $canConsultations) {
    $stStmt = $pdo->prepare(
        'SELECT status, COUNT(*) AS cnt
         FROM appointments
         WHERE appointment_date = :today
         GROUP BY status'
    );
    $stStmt->execute([':today' => $today]);
    foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $status = (string) $row['status'];
        $cnt = (int) $row['cnt'];
        if (array_key_exists($status, $statusCounts)) {
            $statusCounts[$status] = $cnt;
        }
        $todayAppointmentsCount += $cnt;
    }
    $checkedInCount = $statusCounts['checked_in'];
}

$completedTodayCount = 0;
if ($canConsultations || $canPaymentsOrReports) {
    $cStmt = $pdo->prepare('SELECT COUNT(*) FROM consultations WHERE DATE(created_at) = :today');
    $cStmt->execute([':today' => $today]);
    $completedTodayCount = (int) $cStmt->fetchColumn();
}

$revenueToday = 0.0;
$methodTotals = [
    'Cash' => 0.0,
    'Mobile Money' => 0.0,
    'Card' => 0.0,
];

if ($canPaymentsOrReports) {
    $rStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE DATE(paid_at) = :today');
    $rStmt->execute([':today' => $today]);
    $revenueToday = (float) $rStmt->fetchColumn();

    $mStmt = $pdo->prepare(
        'SELECT payment_method, COALESCE(SUM(amount), 0) AS total_amt
         FROM payments
         WHERE DATE(paid_at) >= DATE_SUB(:today, INTERVAL 6 DAY)
         GROUP BY payment_method'
    );
    $mStmt->execute([':today' => $today]);
    foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mRow) {
        $method = (string) $mRow['payment_method'];
        if (array_key_exists($method, $methodTotals)) {
            $methodTotals[$method] = (float) $mRow['total_amt'];
        }
    }
}

$pageTitle = 'Dashboard';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Welcome, <?= e($user->getFullName()) ?></h2>
    <p><strong>Role:</strong> <?= e($user->getRoleName()) ?> | <strong>Date:</strong> <?= e($today) ?></p>
    <p>Use the quick actions below or the navigation bar above to access the workflows permitted for your role.</p>

    
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 16px;">
    <?php if ($canPatients): ?>
        <div class="card" style="margin-bottom: 0;">
            <div style="font-size: 13px; color: #64748b;">Total Registered Patients</div>
            <div style="font-size: 26px; font-weight: 700; margin-top: 6px;"><?= e($totalPatients) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($canDoctors): ?>
        <div class="card" style="margin-bottom: 0;">
            <div style="font-size: 13px; color: #64748b;">Registered Doctors</div>
            <div style="font-size: 26px; font-weight: 700; margin-top: 6px;"><?= e($totalDoctors) ?></div>
            <div style="font-size: 12px; color: #475569; margin-top: 4px;">
                Permanent: <strong><?= e($permanentDoctors) ?></strong> | Visiting: <strong><?= e($visitingDoctors) ?></strong>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($canAppointments || $canConsultations): ?>
        <div class="card" style="margin-bottom: 0;">
            <div style="font-size: 13px; color: #64748b;">Today's Appointments</div>
            <div style="font-size: 26px; font-weight: 700; margin-top: 6px;"><?= e($todayAppointmentsCount) ?></div>
            <div style="font-size: 12px; color: #475569; margin-top: 4px;">Checked in: <?= e($checkedInCount) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($canConsultations || $canPaymentsOrReports): ?>
        <div class="card" style="margin-bottom: 0;">
            <div style="font-size: 13px; color: #64748b;">Consultations Today</div>
            <div style="font-size: 26px; font-weight: 700; margin-top: 6px;"><?= e($completedTodayCount) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($canPaymentsOrReports): ?>
        <div class="card" style="margin-bottom: 0;">
            <div style="font-size: 13px; color: #64748b;">Revenue Collected Today</div>
            <div style="font-size: 26px; font-weight: 700; margin-top: 6px;">MWK <?= e(number_format($revenueToday, 2)) ?></div>
        </div>
    <?php endif; ?>
</div>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px;">
    <?php if ($canDoctors): ?>
        <div class="card" style="margin-bottom: 0;">
            <h3>Doctors by Employment Type</h3>
            <canvas id="doctorsChart" height="220"></canvas>
        </div>
    <?php endif; ?>

    <?php if ($canAppointments || $canConsultations): ?>
        <div class="card" style="margin-bottom: 0;">
            <h3>Today's Appointments by Status</h3>
            <canvas id="appointmentsChart" height="220"></canvas>
        </div>
    <?php endif; ?>

    <?php if ($canPaymentsOrReports): ?>
        <div class="card" style="margin-bottom: 0;">
            <h3>Payments by Method (Last 7 Days, MWK)</h3>
            <canvas id="paymentsChart" height="220"></canvas>
        </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const docCanvas = document.getElementById('doctorsChart');
    if (docCanvas) {
        new Chart(docCanvas, {
            type: 'pie',
            data: {
                labels: ['Permanent (Full-Time)', 'Visiting'],
                datasets: [{
                    data: [
                        <?= (int) $permanentDoctors ?>,
                        <?= (int) $visitingDoctors ?>
                    ],
                    backgroundColor: ['#0284c7', '#f59e0b']
                }]
            },
            options: {
                responsive: true,
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }

    const apptCanvas = document.getElementById('appointmentsChart');
    if (apptCanvas) {
        new Chart(apptCanvas, {
            type: 'doughnut',
            data: {
                labels: ['Booked', 'Checked In', 'Completed', 'Cancelled'],
                datasets: [{
                    data: [
                        <?= (int) $statusCounts['booked'] ?>,
                        <?= (int) $statusCounts['checked_in'] ?>,
                        <?= (int) $statusCounts['completed'] ?>,
                        <?= (int) $statusCounts['cancelled'] ?>
                    ],
                    backgroundColor: ['#3b82f6', '#f59e0b', '#10b981', '#ef4444']
                }]
            },
            options: {
                responsive: true,
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }

    const payCanvas = document.getElementById('paymentsChart');
    if (payCanvas) {
        new Chart(payCanvas, {
            type: 'bar',
            data: {
                labels: ['Cash', 'Mobile Money', 'Card'],
                datasets: [{
                    label: 'Amount (MWK)',
                    data: [
                        <?= (float) $methodTotals['Cash'] ?>,
                        <?= (float) $methodTotals['Mobile Money'] ?>,
                        <?= (float) $methodTotals['Card'] ?>
                    ],
                    backgroundColor: ['#0ea5e9', '#8b5cf6', '#14b8a6']
                }]
            },
            options: {
                responsive: true,
                scales: { y: { beginAtZero: true } },
                plugins: { legend: { display: false } }
            }
        });
    }
});
</script>
<?php
require_once __DIR__ . '/../views/footer.php';