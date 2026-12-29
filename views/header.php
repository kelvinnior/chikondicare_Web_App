<?php

declare(strict_types=1);

use App\Core\AccessControl;
use App\Core\Session;

$currentUser = AccessControl::currentUser();
$isAdmin = $currentUser !== null && $currentUser->getRoleName() === 'Administrator';
$flashes = Session::pullFlashes();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle ?? 'ChikondiCare') ?> - ChikondiCare</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<header class="topbar">
    <div class="brand">
        <a href="dashboard.php">ChikondiCare</a>
    </div>
    <?php if ($currentUser !== null): ?>
        <nav class="nav-links">
            <a href="dashboard.php">Dashboard</a>
            <?php if (AccessControl::can('register_patient', $currentUser)): ?>
                <a href="patients.php">Patients</a>
            <?php endif; ?>
            <?php if (AccessControl::can('manage_appointments', $currentUser)): ?>
                <a href="appointments.php">Appointments</a>
            <?php endif; ?>
            <?php if (AccessControl::can('checkin_patient', $currentUser)): ?>
                <a href="checkin.php">Check-In</a>
            <?php endif; ?>
            <?php if (AccessControl::can('conduct_consultation', $currentUser)): ?>
                <a href="consultations.php">Consultations</a>
            <?php endif; ?>
            <?php if (AccessControl::can('record_payment', $currentUser)): ?>
                <a href="payments.php">Payments</a>
            <?php endif; ?>
            <?php if (AccessControl::can('view_reports', $currentUser)): ?>
                <a href="reports.php">Reports</a>
            <?php endif; ?>
            <?php if (AccessControl::can('manage_staff', $currentUser)): ?>
                <a href="admin_staff.php">Staff</a>
            <?php endif; ?>
            <?php if (AccessControl::can('manage_doctors', $currentUser)): ?>
                <a href="admin_doctors.php">Doctors</a>
            <?php endif; ?>
            <?php if (AccessControl::can('manage_medicines', $currentUser)): ?>
                <a href="admin_medicines.php">Medicines</a>
            <?php endif; ?>
            <?php if (AccessControl::can('manage_fees', $currentUser)): ?>
                <a href="admin_settings.php">Fees</a>
            <?php endif; ?>
            <?php if (AccessControl::can('view_audit_logs', $currentUser)): ?>
                <a href="admin_audit.php">Audit Logs</a>
            <?php endif; ?>
        </nav>
        <div class="user-menu">
            <span><?= e($currentUser->getFullName()) ?> (<?= e($currentUser->getRoleName()) ?>)</span>
            <a href="change_password.php">Change Password</a>
            <?php if ($isAdmin): ?>
                <a href="admin_permissions.php">Role Permissions</a>
            <?php endif; ?>
            <a href="logout.php">Logout</a>
        </div>
    <?php endif; ?>
</header>
<main class="container">
    <?php foreach ($flashes as $flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>">
            <?= e($flash['message']) ?>
        </div>
    <?php endforeach; ?>