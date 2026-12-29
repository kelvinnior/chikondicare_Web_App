<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Exceptions\SlotUnavailableException;
use PDO;

class Appointment
{
    public int $id;
    public int $patientId;
    public int $doctorId;
    public string $appointmentDate;
    public string $timeSlot;
    public string $status;
    public ?string $checkedInAt;
    public ?string $cancelledAt;
    public ?string $cancellationReason;

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(array $row)
    {
        $this->id = (int) $row['id'];
        $this->patientId = (int) $row['patient_id'];
        $this->doctorId = (int) $row['doctor_id'];
        $this->appointmentDate = (string) $row['appointment_date'];
        $this->timeSlot = (string) $row['time_slot'];
        $this->status = (string) $row['status'];
        $this->checkedInAt = isset($row['checked_in_at']) ? (string) $row['checked_in_at'] : null;
        $this->cancelledAt = isset($row['cancelled_at']) ? (string) $row['cancelled_at'] : null;
        $this->cancellationReason = isset($row['cancellation_reason']) ? (string) $row['cancellation_reason'] : null;
    }

    public static function book(
        int $patientId,
        int $doctorId,
        string $date,
        string $timeSlot,
        int $createdBy
    ): self {
        $doctor = Doctor::findById($doctorId);
        if (!$doctor || !$doctor->isAvailableOn($date, $timeSlot)) {
            throw new SlotUnavailableException();
        }

        $pdo = Database::getInstance()->getConnection();
        $pdo->beginTransaction();

        try {
            // Re-check inside transaction to avoid race conditions
            $check = $pdo->prepare(
                'SELECT COUNT(*) FROM appointments
                 WHERE doctor_id = :doctor_id
                   AND appointment_date = :appt_date
                   AND time_slot = :time_slot
                   AND status != \'cancelled\'
                 FOR UPDATE'
            );
            $check->execute([
                ':doctor_id' => $doctorId,
                ':appt_date' => $date,
                ':time_slot' => $timeSlot,
            ]);

            if ((int) $check->fetchColumn() > 0) {
                throw new SlotUnavailableException();
            }

            $insert = $pdo->prepare(
                'INSERT INTO appointments (patient_id, doctor_id, appointment_date, time_slot, status, created_by)
                 VALUES (:patient_id, :doctor_id, :appt_date, :time_slot, \'booked\', :created_by)'
            );
            $insert->execute([
                ':patient_id' => $patientId,
                ':doctor_id' => $doctorId,
                ':appt_date' => $date,
                ':time_slot' => $timeSlot,
                ':created_by' => $createdBy,
            ]);

            $id = (int) $pdo->lastInsertId();
            $pdo->commit();

            return self::findById($id) ?? throw new SlotUnavailableException('Failed to load created appointment.');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function cancel(string $reason): void
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE appointments
             SET status = \'cancelled\', cancelled_at = NOW(), cancellation_reason = :reason
             WHERE id = :id'
        );
        $stmt->execute([
            ':reason' => $reason,
            ':id' => $this->id,
        ]);

        $this->status = 'cancelled';
        $this->cancellationReason = $reason;
    }

    public function checkIn(): void
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'UPDATE appointments
             SET status = \'checked_in\', checked_in_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([':id' => $this->id]);
        $this->status = 'checked_in';
    }

    public static function findById(int $id): ?self
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare('SELECT * FROM appointments WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? new self($row) : null;
    }
}