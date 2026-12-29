<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

abstract class User
{
    protected int $id;
    protected string $username;
    protected string $passwordHash;
    protected string $fullName;
    protected int $roleId;
    protected string $roleName;
    protected bool $isActive;
    protected bool $mustChangePassword;
    protected int $failedAttempts;
    protected ?string $lockedUntil;

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(array $row)
    {
        $this->id = (int) $row['id'];
        $this->username = (string) $row['username'];
        $this->passwordHash = (string) $row['password_hash'];
        $this->fullName = (string) $row['full_name'];
        $this->roleId = (int) $row['role_id'];
        $this->roleName = (string) ($row['role_name'] ?? '');
        $this->isActive = (bool) ($row['is_active'] ?? true);
        $this->mustChangePassword = (bool) ($row['must_change_password'] ?? false);
        $this->failedAttempts = (int) ($row['failed_attempts'] ?? 0);
        $this->lockedUntil = isset($row['locked_until']) ? (string) $row['locked_until'] : null;
    }

    abstract public function getRoleSlug(): string;

    public static function findByUsername(string $username): ?self
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT u.*, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON u.role_id = r.id
             WHERE u.username = :username
             LIMIT 1'
        );
        $stmt->execute([':username' => $username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return self::fromRow($row);
    }

    public static function findById(int $id): ?self
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT u.*, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON u.role_id = r.id
             WHERE u.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return self::fromRow($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $roleName = (string) ($row['role_name'] ?? '');

        return match ($roleName) {
            'Administrator' => new Administrator($row),
            'Receptionist' => new Receptionist($row),
            'Health Care Attendant' => new Attendant($row),
            'Doctor' => new DoctorAccountUser($row),
            default => new Receptionist($row),
        };
    }

    public function isLocked(): bool
    {
        if ($this->lockedUntil === null) {
            return false;
        }

        return strtotime($this->lockedUntil) > time();
    }

    public function verifyPassword(string $plainPassword): bool
    {
        return password_verify($plainPassword, $this->passwordHash);
    }

    public function recordFailedLogin(): void
    {
        $this->failedAttempts++;
        $lockUntil = null;

        if ($this->failedAttempts >= 5) {
            $lockUntil = date('Y-m-d H:i:s', time() + 900); // 15-minute lockout
            $this->failedAttempts = 0;
        }

        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE users
             SET failed_attempts = :attempts, locked_until = :locked_until
             WHERE id = :id'
        );
        $stmt->execute([
            ':attempts' => $this->failedAttempts,
            ':locked_until' => $lockUntil,
            ':id' => $this->id,
        ]);
        $this->lockedUntil = $lockUntil;
    }

    public function resetLoginFailures(): void
    {
        $this->failedAttempts = 0;
        $this->lockedUntil = null;

        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE users
             SET failed_attempts = 0, locked_until = NULL
             WHERE id = :id'
        );
        $stmt->execute([':id' => $this->id]);
    }

    public function updatePassword(string $newPlainPassword, bool $clearForceChange = true): void
    {
        $hash = password_hash($newPlainPassword, PASSWORD_DEFAULT);
        $flag = $clearForceChange ? 0 : 1;

        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE users
             SET password_hash = :hash, must_change_password = :flag
             WHERE id = :id'
        );
        $stmt->execute([
            ':hash' => $hash,
            ':flag' => $flag,
            ':id' => $this->id,
        ]);

        $this->passwordHash = $hash;
        $this->mustChangePassword = !$clearForceChange;
    }

    public function getId(): int { return $this->id; }
    public function getUsername(): string { return $this->username; }
    public function getFullName(): string { return $this->fullName; }
    public function getRoleId(): int { return $this->roleId; }
    public function getRoleName(): string { return $this->roleName; }
    public function isActive(): bool { return $this->isActive; }
    public function mustChangePassword(): bool { return $this->mustChangePassword; }
}