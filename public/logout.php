<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;
use App\Core\AuditLogger;
use App\Core\Session;

$user = AccessControl::currentUser();
if ($user !== null) {
    AuditLogger::log('LOGOUT', $user->getId(), 'user', $user->getId(), 'Staff logged out');
}

Session::destroy();
header('Location: login.php');
exit;