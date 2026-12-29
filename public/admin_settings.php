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
    $admin = AccessControl::requirePermission('manage_fees');
} catch (AuthorizationException $e) {
    http_response_code(403);
    die(e($e->getMessage()));
}

$pdo = Database::getInstance()->getConnection();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid CSRF token.');
        header('Location: admin_settings.php');
        exit;
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, [
            'consultation_fee' => 'required|numeric|between:0,10000000',
        ]);

        $fee = number_format((float) $_POST['consultation_fee'], 2, '.', '');
        $stmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value)
             VALUES (\'consultation_fee\', :val)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute([':val' => $fee]);

        AuditLogger::log('FEE_UPDATED', $admin->getId(), 'settings', 'consultation_fee', "New fee: {$fee}");
        Session::flash('success', 'Consultation fee updated successfully.');
        header('Location: admin_settings.php');
        exit;
    } catch (ValidationException $e) {
        $errors = $e->getErrors();
    }
}

$stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = \'consultation_fee\' LIMIT 1');
$stmt->execute();
$currentFee = (string) ($stmt->fetchColumn() ?: '5000.00');

$pageTitle = 'Consultation Fee Settings';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card" style="max-width: 480px;">
    <h2>Configure Consultation Fee</h2>
    <form method="post" action="admin_settings.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">

        <div class="form-group">
            <label for="consultation_fee">Standard Consultation Fee (MWK)</label>
            <input type="number" step="0.01" min="0" id="consultation_fee" name="consultation_fee" required value="<?= e($currentFee) ?>">
            <?php if (isset($errors['consultation_fee'])): ?><span class="error-text"><?= e($errors['consultation_fee']) ?></span><?php endif; ?>
        </div>

        <button type="submit">Save Fee</button>
    </form>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';