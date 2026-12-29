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
    $admin = AccessControl::requirePermission('manage_medicines');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: admin_medicines.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? 'create');

    if ($action === 'toggle_medicine') {
        $medId = (int) ($_POST['medicine_id'] ?? 0);
        $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
        $stmt = $pdo->prepare('UPDATE medicines SET is_active = :active WHERE id = :id');
        $stmt->execute([':active' => $active, ':id' => $medId]);
        AuditLogger::log('MEDICINE_STATUS_CHANGED', $admin->getId(), 'medicine', $medId, "is_active={$active}");
        Session::flash('success', 'Medicine status updated.');
        header('Location: admin_medicines.php');
        exit;
    }

    if ($action === 'update_medicine') {
        $medId = (int) ($_POST['medicine_id'] ?? 0);
        $validator = new Validator();
        try {
            $validator->validate($_POST, [
                'name' => "required|min:2|max:120|unique:medicines,name,{$medId}",
                'unit' => 'required|min:1|max:40',
                'description' => 'max:255',
            ]);

            $stmt = $pdo->prepare(
                'UPDATE medicines SET name = :name, unit = :unit, description = :desc WHERE id = :id'
            );
            $stmt->execute([
                ':name' => trim((string) $_POST['name']),
                ':unit' => trim((string) $_POST['unit']),
                ':desc' => trim((string) ($_POST['description'] ?? '')),
                ':id' => $medId,
            ]);
            AuditLogger::log('MEDICINE_UPDATED', $admin->getId(), 'medicine', $medId, 'Updated medicine');
            Session::flash('success', 'Medicine updated.');
            header('Location: admin_medicines.php');
            exit;
        } catch (ValidationException $e) {
            Session::flash('error', implode(' ', $e->getErrors()));
            header('Location: admin_medicines.php');
            exit;
        }
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, [
            'name' => 'required|min:2|max:120|unique:medicines,name',
            'unit' => 'required|min:1|max:40',
            'description' => 'max:255',
        ]);

        $stmt = $pdo->prepare(
            'INSERT INTO medicines (name, description, unit, is_active)
             VALUES (:name, :desc, :unit, 1)'
        );
        $stmt->execute([
            ':name' => trim((string) $_POST['name']),
            ':desc' => trim((string) ($_POST['description'] ?? '')),
            ':unit' => trim((string) $_POST['unit']),
        ]);

        $medId = (int) $pdo->lastInsertId();
        AuditLogger::log('MEDICINE_ADDED', $admin->getId(), 'medicine', $medId, 'Added medicine');
        Session::clearOldInput();
        Session::flash('success', 'Medicine added to catalogue.');
        header('Location: admin_medicines.php');
        exit;
    } catch (ValidationException $e) {
        $errors = $e->getErrors();
        Session::setOldInput($_POST);
    }
}

$medicines = $pdo->query('SELECT * FROM medicines ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Medicine Catalogue';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Add Medicine to Catalogue</h2>
    <form method="post" action="admin_medicines.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
        <input type="hidden" name="action" value="create">

        <div class="form-group">
            <label for="name">Medicine Name</label>
            <input type="text" id="name" name="name" required value="<?= e(Session::old('name')) ?>">
            <?php if (isset($errors['name'])): ?><span class="error-text"><?= e($errors['name']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="unit">Unit (e.g., tablet, capsule, bottle, ml)</label>
            <input type="text" id="unit" name="unit" required value="<?= e(Session::old('unit', 'tablet')) ?>">
            <?php if (isset($errors['unit'])): ?><span class="error-text"><?= e($errors['unit']) ?></span><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="description">Description (Optional)</label>
            <input type="text" id="description" name="description" value="<?= e(Session::old('description')) ?>">
            <?php if (isset($errors['description'])): ?><span class="error-text"><?= e($errors['description']) ?></span><?php endif; ?>
        </div>

        <button type="submit">Add Medicine</button>
    </form>
</div>

<div class="card">
    <h2>Medicine Catalogue</h2>
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Details</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($medicines as $med): ?>
                <tr>
                    <td><?= e($med['id']) ?></td>
                    <td>
                        <form method="post" action="admin_medicines.php" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                            <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="update_medicine">
                            <input type="hidden" name="medicine_id" value="<?= e($med['id']) ?>">
                            <input type="text" name="name" value="<?= e($med['name']) ?>" required style="width:180px;">
                            <input type="text" name="unit" value="<?= e($med['unit']) ?>" required style="width:100px;">
                            <input type="text" name="description" value="<?= e($med['description'] ?? '') ?>" style="width:200px;" placeholder="Description">
                            <button type="submit">Save</button>
                        </form>
                    </td>
                    <td><?= (int) $med['is_active'] === 1 ? 'Active' : 'Inactive' ?></td>
                    <td>
                        <form method="post" action="admin_medicines.php" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="toggle_medicine">
                            <input type="hidden" name="medicine_id" value="<?= e($med['id']) ?>">
                            <input type="hidden" name="is_active" value="<?= (int) $med['is_active'] === 1 ? '0' : '1' ?>">
                            <button type="submit"><?= (int) $med['is_active'] === 1 ? 'Remove / Deactivate' : 'Restore' ?></button>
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