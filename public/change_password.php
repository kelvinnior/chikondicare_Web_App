<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Session;
use App\Core\Validator;
use App\Exceptions\ValidationException;

$user = AccessControl::requireLogin();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid request token.');
        header('Location: change_password.php');
        exit;
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, [
            'current_password' => 'required',
            'new_password' => 'required|min:8|max:100|regex:/^(?=.*[A-Za-z])(?=.*\d).+$/',
            'confirm_password' => 'required',
        ], [
            'new_password' => 'New password (must include letters and numbers)',
        ]);

        if (!$user->verifyPassword((string) $_POST['current_password'])) {
            $errors['current_password'] = 'Current password is incorrect.';
        } elseif ((string) $_POST['new_password'] !== (string) $_POST['confirm_password']) {
            $errors['confirm_password'] = 'Password confirmation does not match.';
        } else {
            $user->updatePassword((string) $_POST['new_password'], true);
            AuditLogger::log('PASSWORD_CHANGED', $user->getId(), 'user', $user->getId(), 'Password updated');
            Session::flash('success', 'Your password has been updated.');
            header('Location: dashboard.php');
            exit;
        }
    } catch (ValidationException $e) {
        $errors = $e->getErrors();
    }
}

$pageTitle = 'Change Password';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card" style="max-width: 480px; margin: 24px auto;">
    <h2>Change Password</h2>
    <form method="post" action="change_password.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">

        <div class="form-group">
            <label for="current_password">Current Password</label>
            <input type="password" id="current_password" name="current_password" required>
            <?php if (isset($errors['current_password'])): ?>
                <span class="error-text"><?= e($errors['current_password']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="new_password">New Password (min 8 chars, letters &amp; numbers)</label>
            <input type="password" id="new_password" name="new_password" required minlength="8">
            <?php if (isset($errors['new_password'])): ?>
                <span class="error-text"><?= e($errors['new_password']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="confirm_password">Confirm New Password</label>
            <input type="password" id="confirm_password" name="confirm_password" required minlength="8">
            <?php if (isset($errors['confirm_password'])): ?>
                <span class="error-text"><?= e($errors['confirm_password']) ?></span>
            <?php endif; ?>
        </div>

        <button type="submit">Update Password</button>
    </form>
</div>
<?php
require_once __DIR__ . '/../views/footer.php';