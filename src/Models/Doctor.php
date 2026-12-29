<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

abstract class Doctor
{
    protected int $id;
    protected ?int $userId;
    protected string $doctorNumber;
    protected string $fullName;
    protected string $phone;
    protected string $consultingRoom;
    protected string $doctorType;
    protected bool $isActive;

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(array $row)
    {
        $this->id = (int) $row['id'];
        $this->userId = isset($row['user_id']) ? (int) $row['user_id'] : null;
        $this->doctorNumber = (string) $row['doctor_number'];
        $this->fullName = (string) $row['full_name'];
        $this->phone = (string) $row['phone'];
        $this->consultingRoom = (string) $row['consulting_room'];
        $this->doctorType = (string) $row['doctor_type'];
        $this->isActive = (bool) ($row['is_active'] ?? true);
    }

    abstract public function isAvailableOn(string $date, string $timeSlot): bool;

    public static function findById(int $id): ?self
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT d.*, v.next_visit_date, v.visit_duration_minutes
             FROM doctors d
             LEFT JOIN visiting_doctor_schedules v ON d.id = v.doctor_id
             WHERE d.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return $row['doctor_type'] === 'visiting'
            ? new VisitingDoctor($row)
            : new FullTimeDoctor($row);
    }

    /**
     * @return array<int, self>
     */
    public static function allActive(): array
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->query(
            'SELECT d.*, v.next_visit_date, v.visit_duration_minutes
             FROM doctors d
             LEFT JOIN visiting_doctor_schedules v ON d.id = v.doctor_id
             WHERE d.is_active = 1
             ORDER BY d.full_name ASC'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $doctors = [];
        foreach ($rows as $row) {
            $doctors[] = $row['doctor_type'] === 'visiting'
                ? new VisitingDoctor($row)
                : new FullTimeDoctor($row);
        }

        return $doctors;
    }

    protected function hasSlotConflict(string $date, string $timeSlot): bool
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM appointments
             WHERE doctor_id = :doctor_id
               AND appointment_date = :appt_date
               AND time_slot = :time_slot
               AND status != \'cancelled\''
        );
        $stmt->execute([
            ':doctor_id' => $this->id,
            ':appt_date' => $date,
            ':time_slot' => $timeSlot,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    public function getId(): int { return $this->id; }
    public function getUserId(): ?int { return $this->userId; }
    public function getDoctorNumber(): string { return $this->doctorNumber; }
    public function getFullName(): string { return $this->fullName; }
    public function getPhone(): string { return $this->phone; }
    public function getConsultingRoom(): string { return $this->consultingRoom; }
    public function getDoctorType(): string { return $this->doctorType; }
    public function isActive(): bool { return $this->isActive; }
}