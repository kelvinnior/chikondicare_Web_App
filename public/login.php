<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AuditLogger;
use App\Core\Session;
use App\Core\Validator;
use App\Exceptions\ValidationException;
use App\Models\User;

Session::start();

if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

if (isset($_GET['timeout'])) {
    Session::flash('warning', 'Your session expired due to inactivity. Please log in again.');
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf_token'] ?? null)) {
        Session::flash('error', 'Invalid request token. Please try again.');
        header('Location: login.php');
        exit;
    }

    $validator = new Validator();
    try {
        $validator->validate($_POST, [
            'username' => 'required|min:2|max:60',
            'password' => 'required|min:1',
        ]);

        $username = trim((string) $_POST['username']);
        $password = (string) $_POST['password'];
        $user = User::findByUsername($username);

        if (!$user || !$user->isActive()) {
            AuditLogger::log('LOGIN_FAILED', null, 'user', null, "Unknown or inactive username: {$username}");
            $errors['username'] = 'Invalid username or password.';
        } elseif ($user->isLocked()) {
            AuditLogger::log('LOGIN_LOCKED', $user->getId(), 'user', $user->getId(), 'Account temporarily locked');
            $errors['username'] = 'Account is temporarily locked due to repeated failed attempts. Try again in 15 minutes.';
        } elseif (!$user->verifyPassword($password)) {
            $user->recordFailedLogin();
            AuditLogger::log('LOGIN_FAILED', $user->getId(), 'user', $user->getId(), 'Incorrect password');
            $errors['username'] = 'Invalid username or password.';
        } else {
            $user->resetLoginFailures();
            Session::regenerate();
            $_SESSION['user_id'] = $user->getId();
            Session::clearOldInput();

            AuditLogger::log('LOGIN_SUCCESS', $user->getId(), 'user', $user->getId(), 'Staff logged in');

            if ($user->mustChangePassword()) {
                Session::flash('warning', 'Please set a new password for your first login.');
                header('Location: change_password.php');
                exit;
            }

            header('Location: dashboard.php');
            exit;
        }
    } catch (ValidationException $e) {
        $errors = $e->getErrors();
    }

    Session::setOldInput($_POST);
}

$pageTitle = 'Staff Login';
require_once __DIR__ . '/../views/header.php';
?>
<div class="card login-card" style="max-width: 440px; margin: 40px auto;">
    <div class="login-logo">
        <img src="images/logo.png" alt="ChikondiCare Logo">
    </div>

<div class="card" style="max-width: 440px; margin: 40px auto;">


    <h2>ChikondiCare Health Centre</h2>
    <form method="post" action="login.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(Session::csrfToken()) ?>">

        <div class="form-group">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" required value="<?= e(Session::old('username')) ?>">
            <?php if (isset($errors['username'])): ?>
                <span class="error-text"><?= e($errors['username']) ?></span>
            <?php endif; ?>
        </div>

        <div class="form-group">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
            <?php if (isset($errors['password'])): ?>
                <span class="error-text"><?= e($errors['password']) ?></span>
            <?php endif; ?>
        </div>

        <button type="submit">Log In</button>
    </form>
</div>
<?php
Session::clearOldInput();
require_once __DIR__ . '/../views/footer.php';