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

try {
    $admin = AccessControl::requirePermission('manage_doctors');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: admin_doctors.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'create');

    if ($action === 'toggle_doctor') {
        $docId = (int) ($_POST['doctor_id'] ?? 0);
        $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('UPDATE doctors SET is_active = :active WHERE id = :id');
        $stmt->execute([':active' => $active, ':id' => $docId]);
        AuditLogger::log('DOCTOR_STATUS_CHANGED', $admin->getId(), 'doctor', $docId, "is_active={$active}");
        Session::flash('success', 'Doctor status updated.');
        header('Location: admin_doctors.php');
        exit;
    }

    if ($action === 'link_user') {
        $docId = (int) ($_POST['doctor_id'] ?? 0);
        $userId = (int) ($_POST['user_id'] ?? 0);
        $nullableUserId = $userId > 0 ? $userId : null;

        if ($nullableUserId !== null) {
            $dupStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = :uid AND id <> :did LIMIT 1');
            $dupStmt->execute([':uid' => $nullableUserId, ':did' => $docId]);
            if ($dupStmt->fetchColumn()) {
                Session::flash('error', 'That staff account is already linked to another doctor profile.');
                header('Location: admin_doctors.php');
                exit;
            }
        }

        $stmt = $pdo->prepare('UPDATE doctors SET user_id = :user_id WHERE id = :id');
        $stmt->execute([':user_id' => $nullableUserId, ':id' => $docId]);
        AuditLogger::log('DOCTOR_ACCOUNT_LINKED', $admin->getId(), 'doctor', $docId, 'user_id=' . ($nullableUserId ?? 'NULL'));
        Session::flash('success', $nullableUserId !== null ? 'Doctor profile linked to staff account.' : 'Doctor profile unlinked from staff account.');
        header('Location: admin_doctors.php');
        exit;
    }

    $type = (string) ($_POST['doctor_type'] ?? 'full_time');
    $rules = [
        'doctor_number' => 'required|min:2|max:30|unique:doctors,doctor_number',
        'full_name' => 'required|min:2|max:120',
        'phone' => 'required|phone',
        'consulting_room' => 'required|min:1|max:30',
    ];

    if ($type === 'visiting') {
        $rules['next_visit_date'] = 'required|date|date_not_past';
        $rules['visit_duration_minutes'] = 'required|numeric|between:15,480';
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, $rules);

        $selectedUserId = !empty($_POST['user_id']) ? (int) $_POST['user_id'] : null;
        if ($selectedUserId !== null) {
            $dupStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = :uid LIMIT 1');
            $dupStmt->execute([':uid' => $selectedUserId]);
            if ($dupStmt->fetchColumn()) {
                throw new ValidationException(['user_id' => 'That staff account is already linked to another doctor profile.']);
            }
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO doctors (user_id, doctor_number, full_name, phone, consulting_room, doctor_type, is_active)
             VALUES (:user_id, :doc_num, :name, :phone, :room, :type, 1)'
        );
        $stmt->execute([
            ':user_id' => $selectedUserId,
            ':doc_num' => trim((string) $_POST['doctor_number']),
            ':name' => trim((string) $_POST['full_name']),
            ':phone' => trim((string) $_POST['phone']),
            ':room' => trim((string) $_POST['consulting_room']),
            ':type' => $type === 'visiting' ? 'visiting' : 'full_time',
        ]);

        $docId = (int) $pdo->lastInsertId();

        if ($type === 'visiting') {
            $vStmt = $pdo->prepare(
                'INSERT INTO visiting_doctor_schedules (doctor_id, next_visit_date, visit_duration_minutes)
                 VALUES (:doc_id, :visit_date, :duration)'
            );
            $vStmt->execute([
                ':doc_id' => $docId,
                ':visit_date' => trim((string) $_POST['next_visit_date']),
                ':duration' => (int) $_POST['visit_duration_minutes'],
            ]);
        }

        $pdo->commit();
        AuditLogger::log('DOCTOR_REGISTERED', $admin->getId(), 'doctor', $docId, "Type: {$type}");
        Session::clearOldInput();
        Session::flash('success', 'Doctor registered successfully.');
        header('Location: admin_doctors.php');
        exit;
    } catch (ValidationException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errors = $e->getErrors();
        Session::setOldInput($_POST);
    }
}

$doctorUsers = $pdo->query(
    "SELECT u.id, u.full_name, u.username
     FROM users u
     INNER JOIN roles r ON u.role_id = r.id
     WHERE r.name = 'Doctor' AND u.is_active = 1
     ORDER BY u.full_name ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$doctors = $pdo->query(
    'SELECT d.*, v.next_visit_date, v.visit_duration_minutes
     FROM doctors d
     LEFT JOIN visiting_doctor_schedules v ON d.id = v.doctor_id
     ORDER BY d.id ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Manage Doctors';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Register Doctor</h2>
    <form method="post" action="admin_doctors.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
        <input type="hidden" name="action" value="create">

        <div class="form-group">
            <label for="doctor_type">Employment Type</label>
            <select id="doctor_type" name="doctor_type">
                <option value="full_time" <?= Session::old('doctor_type') === 'full_time' ? 'selected' : '' ?>>Full-Time</option>
                <option value="visiting" <?= Session::old('doctor_type') === 'visiting' ? 'selected' : '' ?>>Visiting</option>
            </select>
        </div>

        <div class="form-group">
            <label for="user_id">Linked Doctor Login Account (Optional)</label>
            <select id="user_id" name="user_id">
                <option value="">-- Not Linked Yet --</option>
                <?php foreach ($doctorUsers as $du): ?>
                    <option value="<?= e($du['id']) ?>" <?= Session::old('user_id') === (string) $du['id'] ? 'selected' : '' ?>>
                        <?= e($du['full_name']) ?> (<?= e($du['username']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['user_id'])): ?><span class="error-text"><?= e($errors['user_id']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="doctor_number">Doctor Number</label>
            <input type="text" id="doctor_number" name="doctor_number" required value="<?= e(Session::old('doctor_number')) ?>">
            <?php if (isset($errors['doctor_number'])): ?><span class="error-text"><?= e($errors['doctor_number']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="full_name">Full Name</label>
            <input type="text" id="full_name" name="full_name" required value="<?= e(Session::old('full_name')) ?>">
            <?php if (isset($errors['full_name'])): ?><span class="error-text"><?= e($errors['full_name']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="phone">Telephone Number</label>
            <input type="text" id="phone" name="phone" required value="<?= e(Session::old('phone')) ?>">
            <?php if (isset($errors['phone'])): ?><span class="error-text"><?= e($errors['phone']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="consulting_room">Consulting Room</label>
            <input type="text" id="consulting_room" name="consulting_room" required value="<?= e(Session::old('consulting_room')) ?>">
            <?php if (isset($errors['consulting_room'])): ?><span class="error-text"><?= e($errors['consulting_room']) ?></span><?php endif; ?>
        </div>

        <div id="visiting_fields" class="card" style="background:#f8fafc;">
            <h3>Visiting Doctor Schedule (if Visiting)</h3>
            <div class="form-group">
                <label for="next_visit_date">Next Visit Date</label>
                <input type="date" id="next_visit_date" name="next_visit_date" value="<?= e(Session::old('next_visit_date')) ?>">
                <?php if (isset($errors['next_visit_date'])): ?><span class="error-text"><?= e($errors['next_visit_date']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label for="visit_duration_minutes">Visit Duration (minutes)</label>
                <input type="number" id="visit_duration_minutes" name="visit_duration_minutes" min="15" max="480" value="<?= e(Session::old('visit_duration_minutes', '120')) ?>">
                <?php if (isset($errors['visit_duration_minutes'])): ?><span class="error-text"><?= e($errors['visit_duration_minutes']) ?></span><?php endif; ?>
            </div>
        </div>

        <button type="submit">Save Doctor</button>
    </form>
</div>

<div class="card">
    <h2>Registered Doctors</h2>
    <table>
        <thead>
            <tr>
                <th>Doc #</th>
                <th>Name</th>
                <th>Type</th>
                <th>Room</th>
                <th>Visit Schedule</th>
                <th>Linked Staff Account</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($doctors as $doc): ?>
                <tr>
                    <td><?= e($doc['doctor_number']) ?></td>
                    <td><?= e($doc['full_name']) ?></td>
                    <td><?= e($doc['doctor_type'] === 'visiting' ? 'Visiting' : 'Full-Time') ?></td>
                    <td><?= e($doc['consulting_room']) ?></td>
                    <td>
                        <?php if ($doc['doctor_type'] === 'visiting'): ?>
                            <?= e($doc['next_visit_date'] ?? 'N/A') ?> (<?= e($doc['visit_duration_minutes'] ?? 0) ?> mins)
                        <?php else: ?>
                            Standard Clinic Hours
                        <?php endif; ?>
                    </td>
                    <td>
                        <form method="post" action="admin_doctors.php" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="link_user">
                            <input type="hidden" name="doctor_id" value="<?= e($doc['id']) ?>">
                            <select name="user_id" style="width:auto;">
                                <option value="0">-- Unlinked --</option>
                                <?php foreach ($doctorUsers as $du): ?>
                                    <option value="<?= e($du['id']) ?>" <?= (int) ($doc['user_id'] ?? 0) === (int) $du['id'] ? 'selected' : '' ?>>
                                        <?= e($du['full_name']) ?> (<?= e($du['username']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit">Save Link</button>
                        </form>
                    </td>
                    <td><?= (int) $doc['is_active'] === 1 ? 'Active' : 'Inactive' ?></td>
                    <td>
                        <form method="post" action="admin_doctors.php" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="toggle_doctor">
                            <input type="hidden" name="doctor_id" value="<?= e($doc['id']) ?>">
                            <input type="hidden" name="is_active" value="<?= (int) $doc['is_active'] === 1 ? '0' : '1' ?>">
                            <button type="submit"><?= (int) $doc['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php
Session::clearOldInput();
require_once __DIR__ . '/../views/footer.php';