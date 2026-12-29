<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\AuthorizationException;
use App\Models\User;
use PDO;

class AccessControl
{
    /** @var array<int, array<int, string>>|null */
    private static ?array $rolePermissions = null;

    public static function currentUser(): ?User
    {
        Session::start();
        if (empty($_SESSION['user_id'])) {
            return null;
        }

        return User::findById((int) $_SESSION['user_id']);
    }

    public static function requireLogin(): User
    {
        $user = self::currentUser();
        if (!$user || !$user->isActive()) {
            Session::destroy();
            header('Location: login.php?timeout=1');
            exit;
        }

        // Enforce first-login password change on all pages except change_password.php and logout.php
        $scriptName = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if ($user->mustChangePassword() && !in_array($scriptName, ['change_password.php', 'logout.php'], true)) {
            Session::flash('warning', 'You must change your initial password before continuing.');
            header('Location: change_password.php');
            exit;
        }

        return $user;
    }

    /**
     * @return array<int, string>
     */
    private static function permissionsForRole(int $roleId): array
    {
        if (self::$rolePermissions === null) {
            self::$rolePermissions = [];
            $pdo = Database::getInstance()->getConnection();
            $stmt = $pdo->query(
                'SELECT rp.role_id, p.slug
                 FROM role_permission rp
                 INNER JOIN permissions p ON rp.permission_id = p.id'
            );
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                self::$rolePermissions[(int) $row['role_id']][] = (string) $row['slug'];
            }
        }

        return self::$rolePermissions[$roleId] ?? [];
    }

    public static function can(string $permissionSlug, ?User $user = null): bool
    {
        $activeUser = $user ?? self::currentUser();
        if (!$activeUser || !$activeUser->isActive()) {
            return false;
        }

        return in_array($permissionSlug, self::permissionsForRole($activeUser->getRoleId()), true);
    }

    /**
     * @throws AuthorizationException
     */
    public static function requirePermission(string $permissionSlug): User
    {
        $user = self::requireLogin();
        if (!self::can($permissionSlug, $user)) {
            AuditLogger::log(
                'UNAUTHORIZED_ACCESS',
                $user->getId(),
                'permission',
                null,
                "Denied access to '{$permissionSlug}'"
            );
            throw new AuthorizationException("Access denied: missing permission '{$permissionSlug}'.");
        }

        return $user;
    }
}