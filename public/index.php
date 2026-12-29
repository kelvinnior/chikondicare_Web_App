<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

use App\Core\AccessControl;

if (AccessControl::currentUser() !== null) {
    header('Location: dashboard.php');
} else {
    header('Location: login.php');
}
exit;