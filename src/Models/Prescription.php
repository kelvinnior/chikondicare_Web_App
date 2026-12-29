<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

class Prescription
{
    public int $consultationId;
    public int $medicineId;
    public string $dosage;
    public string $frequency;
    public string $duration;

    public function __construct(
        int $consultationId,
        int $medicineId,
        string $dosage,
        string $frequency,
        string $duration
    ) {
        $this->consultationId = $consultationId;
        $this->medicineId = $medicineId;
        $this->dosage = $dosage;
        $this->frequency = $frequency;
        $this->duration = $duration;
    }

    public function save(): void
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO prescriptions (consultation_id, medicine_id, dosage, frequency, duration)
             VALUES (:consultation_id, :medicine_id, :dosage, :frequency, :duration)'
        );
        $stmt->execute([
            ':consultation_id' => $this->consultationId,
            ':medicine_id' => $this->medicineId,
            ':dosage' => $this->dosage,
            ':frequency' => $this->frequency,
            ':duration' => $this->duration,
        ]);
    }
}