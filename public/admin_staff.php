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
    $admin = AccessControl::requirePermission('manage_staff');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$roles = $pdo->query('SELECT id, name FROM roles ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: admin_staff.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'create');

    if ($action === 'toggle_active') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId === $admin->getId()) {
            Session::flash('error', 'You cannot deactivate your own active administrator account.');
            header('Location: admin_staff.php');
            exit;
        }
        $newActive = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('UPDATE users SET is_active = :active WHERE id = :id');
        $stmt->execute([':active' => $newActive, ':id' => $targetId]);
        AuditLogger::log('STAFF_STATUS_CHANGED', $admin->getId(), 'user', $targetId, "is_active={$newActive}");
        Session::flash('success', 'Staff account status updated.');
        header('Location: admin_staff.php');
        exit;
    }

    if ($action === 'change_role') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $roleId = (int) ($_POST['role_id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE users SET role_id = :role_id WHERE id = :id');
        $stmt->execute([':role_id' => $roleId, ':id' => $targetId]);
        AuditLogger::log('STAFF_ROLE_CHANGED', $admin->getId(), 'user', $targetId, "role_id={$roleId}");
        Session::flash('success', 'Staff role updated.');
        header('Location: admin_staff.php');
        exit;
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, [
            'full_name' => 'required|min:2|max:120',
            'username' => 'required|min:3|max:60|unique:users,username',
            'role_id' => 'required|numeric',
            'temp_password' => 'required|min:8',
        ]);

        $hash = password_hash((string) $_POST['temp_password'], PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            'INSERT INTO users (username, password_hash, full_name, role_id, is_active, must_change_password)
             VALUES (:username, :hash, :full_name, :role_id, 1, 1)'
        );
        $stmt->execute([
            ':username' => trim((string) $_POST['username']),
            ':hash' => $hash,
            ':full_name' => trim((string) $_POST['full_name']),
            ':role_id' => (int) $_POST['role_id'],
        ]);

        $newId = (int) $pdo->lastInsertId();
        AuditLogger::log('STAFF_CREATED', $admin->getId(), 'user', $newId, 'Created staff account');
        Session::clearOldInput();
        Session::flash('success', 'Staff account created. User must change password on first login.');
        header('Location: admin_staff.php');
        exit;
    } catch (ValidationException $e) {
        $errors = $e->getErrors();
        Session::setOldInput($_POST);
    }
}

$staffList = $pdo->query(
    'SELECT u.id, u.username, u.full_name, u.role_id, u.is_active, u.must_change_password, r.name AS role_name
     FROM users u
     INNER JOIN roles r ON u.role_id = r.id
     ORDER BY u.id ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Manage Staff';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Create Staff Account</h2>
    <form method="post" action="admin_staff.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
        <input type="hidden" name="action" value="create">

        <div class="form-group">
            <label for="full_name">Full Name</label>
            <input type="text" id="full_name" name="full_name" required value="<?= e(Session::old('full_name')) ?>">
            <?php if (isset($errors['full_name'])): ?><span class="error-text"><?= e($errors['full_name']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" required value="<?= e(Session::old('username')) ?>">
            <?php if (isset($errors['username'])): ?><span class="error-text"><?= e($errors['username']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="role_id">Role</label>
            <select id="role_id" name="role_id" required>
                <option value="">-- Select Role --</option>
                <?php foreach ($roles as $role): ?>
                    <option value="<?= e($role['id']) ?>" <?= Session::old('role_id') === (string) $role['id'] ? 'selected' : '' ?>>
                        <?= e($role['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['role_id'])): ?><span class="error-text"><?= e($errors['role_id']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="temp_password">Initial Temporary Password</label>
            <input type="password" id="temp_password" name="temp_password" required minlength="8">
            <?php if (isset($errors['temp_password'])): ?><span class="error-text"><?= e($errors['temp_password']) ?></span><?php endif; ?>
        </div>

        <button type="submit">Create Account</button>
    </form>
</div>

<div class="card">
    <h2>Staff Accounts</h2>
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Full Name</th>
                <th>Username</th>
                <th>Role</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($staffList as $row): ?>
                <tr>
                    <td><?= e($row['id']) ?></td>
                    <td><?= e($row['full_name']) ?></td>
                    <td><?= e($row['username']) ?></td>
                    <td>
                        <form method="post" action="admin_staff.php" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="change_role">
                            <input type="hidden" name="user_id" value="<?= e($row['id']) ?>">
                            <select name="role_id" style="width:auto;">
                                <?php foreach ($roles as $r): ?>
                                    <option value="<?= e($r['id']) ?>" <?= (int) $r['id'] === (int) $row['role_id'] ? 'selected' : '' ?>>
                                        <?= e($r['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit">Save Role</button>
                        </form>
                    </td>
                    <td><?= (int) $row['is_active'] === 1 ? 'Active' : 'Inactive' ?></td>
                    <td>
                        <form method="post" action="admin_staff.php" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="toggle_active">
                            <input type="hidden" name="user_id" value="<?= e($row['id']) ?>">
                            <input type="hidden" name="is_active" value="<?= (int) $row['is_active'] === 1 ? '0' : '1' ?>">
                            <button type="submit"><?= (int) $row['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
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