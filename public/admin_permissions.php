<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Session;
use App\Exceptions\AuthorizationException;

try {
    $admin = AccessControl::requirePermission('manage_staff');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$roles = $pdo->query('SELECT id, name FROM roles ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: admin_permissions.php');
        exit;
    }

    $submittedMatrix = $_POST['role_perms'] ?? [];
    $allRoleRows = $pdo->query('SELECT id, name FROM roles')->fetchAll(PDO::FETCH_ASSOC);
    $manageStaffPermId = (int) $pdo->query("SELECT id FROM permissions WHERE slug = 'manage_staff' LIMIT 1")->fetchColumn();

    $pdo->beginTransaction();
    try {
        $delStmt = $pdo->prepare('DELETE FROM role_permission WHERE role_id = :role_id');
        $insStmt = $pdo->prepare('INSERT INTO role_permission (role_id, permission_id) VALUES (:role_id, :perm_id)');

        foreach ($allRoleRows as $rRow) {
            $rId = (int) $rRow['id'];
            $selectedPermIds = array_map('intval', $submittedMatrix[$rId] ?? []);

            // Safety lock: always keep manage_staff on Administrator so you never lock yourself out
            if ($rRow['name'] === 'Administrator' && $manageStaffPermId > 0 && !in_array($manageStaffPermId, $selectedPermIds, true)) {
                $selectedPermIds[] = $manageStaffPermId;
            }

            $delStmt->execute([':role_id' => $rId]);
            foreach (array_unique($selectedPermIds) as $pId) {
                if ($pId > 0) {
                    $insStmt->execute([':role_id' => $rId, ':perm_id' => $pId]);
                }
            }
        }

        $pdo->commit();
        AuditLogger::log('ROLE_PERMISSIONS_UPDATED', $admin->getId(), 'role_permission', null, 'Updated role permissions matrix');
        Session::flash('success', 'Role permissions updated successfully.');
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Session::flash('error', 'Failed to update role permissions.');
    }

    header('Location: admin_permissions.php');
    exit;
}

$allPermissions = $pdo->query('SELECT id, slug, description FROM permissions ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);

$assignedMap = [];
$rpRows = $pdo->query('SELECT role_id, permission_id FROM role_permission')->fetchAll(PDO::FETCH_ASSOC);
foreach ($rpRows as $rp) {
    $assignedMap[(int) $rp['role_id']][(int) $rp['permission_id']] = true;
}

$pageTitle = 'Role Permissions';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>Role Permissions Matrix</h2>
    <p>Check or uncheck permissions for each staff role, then click <strong>Save Role Permissions</strong>.</p>
    <form method="post" action="admin_permissions.php">
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">

        <table>
            <thead>
                <tr>
                    <th>Permission</th>
                    <?php foreach ($roles as $role): ?>
                        <th style="text-align:center;"><?= e($role['name']) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allPermissions as $perm): ?>
                    <tr>
                        <td>
                            <strong><?= e($perm['slug']) ?></strong><br>
                            <small style="color:#555;"><?= e($perm['description'] ?? '') ?></small>
                        </td>
                        <?php foreach ($roles as $role): ?>
                            <?php
                            $rId = (int) $role['id'];
                            $pId = (int) $perm['id'];
                            $checked = isset($assignedMap[$rId][$pId]);
                            $isLockedAdmin = ($role['name'] === 'Administrator' && $perm['slug'] === 'manage_staff');
                            ?>
                            <td style="text-align:center;">
                                <input
                                    type="checkbox"
                                    name="role_perms[<?= $rId ?>][]"
                                    value="<?= $pId ?>"
                                    style="width:auto;"
                                    <?= $checked ? 'checked' : '' ?>
                                    <?= $isLockedAdmin ? 'disabled' : '' ?>
                                >
                                <?php if ($isLockedAdmin): ?>
                                    <input type="hidden" name="role_perms[<?= $rId ?>][]" value="<?= $pId ?>">
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div style="margin-top: 14px;">
            <button type="submit">Save Role Permissions</button>
            <a class="btn" href="admin_staff.php" style="background:#64748b;">Back to Staff Accounts</a>
        </div>
    </form>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';