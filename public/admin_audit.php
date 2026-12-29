<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\Database;
use App\Exceptions\AuthorizationException;


try {
    $admin = AccessControl::requirePermission('view_audit_logs');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();

$perPage = 25;
$page = max(1, (int) ($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$totalRows = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$stmt = $pdo->prepare(
    'SELECT a.*, u.username, u.full_name
     FROM audit_logs a
     LEFT JOIN users u ON a.user_id = u.id
     ORDER BY a.created_at DESC, a.id DESC
     LIMIT :limit OFFSET :offset'
);
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Audit Logs';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card">
    <h2>System Audit Logs (<?= e($totalRows) ?> records)</h2>
    <table>
        <thead>
            <tr>
                <th>Timestamp</th>
                <th>Staff User</th>
                <th>Action</th>
                <th>Target</th>
                <th>Details</th>
                <th>IP Address</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><?= e($log['created_at']) ?></td>
                    <td><?= e($log['username'] ? "{$log['full_name']} ({$log['username']})" : 'Guest / System') ?></td>
                    <td><strong><?= e($log['action']) ?></strong></td>
                    <td><?= e($log['target_type'] ? "{$log['target_type']} #{$log['target_id']}" : '-') ?></td>
                    <td><?= e($log['details'] ?? '-') ?></td>
                    <td><?= e($log['ip_address'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div style="margin-top: 16px;">
        <?php if ($page > 1): ?>
            <a class="btn" href="admin_audit.php?page=<?= $page - 1 ?>">Previous</a>
        <?php endif; ?>
        <span style="margin: 0 10px;">Page <?= e($page) ?> of <?= e($totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
            <a class="btn" href="admin_audit.php?page=<?= $page + 1 ?>">Next</a>
        <?php endif; ?>
    </div>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';