<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

class Patient
{
    public int $id;
    public string $patientNumber;
    public string $fullName;
    public string $dob;
    public string $gender;
    public string $address;
    public string $phone;
    public string $nextOfKinName;
    public string $nextOfKinPhone;
    public int $primaryDoctorId;

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(array $row)
    {
        $this->id = (int) $row['id'];
        $this->patientNumber = (string) $row['patient_number'];
        $this->fullName = (string) $row['full_name'];
        $this->dob = (string) $row['dob'];
        $this->gender = (string) $row['gender'];
        $this->address = (string) $row['address'];
        $this->phone = (string) $row['phone'];
        $this->nextOfKinName = (string) $row['next_of_kin_name'];
        $this->nextOfKinPhone = (string) $row['next_of_kin_phone'];
        $this->primaryDoctorId = (int) $row['primary_doctor_id'];
    }

    public static function generatePatientNumber(): string
    {
        $pdo = Database::getInstance()->getConnection();
        $year = date('Y');
        $prefix = "CHK-{$year}-";

        $stmt = $pdo->prepare(
            'SELECT patient_number FROM patients
             WHERE patient_number LIKE :prefix
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':prefix' => $prefix . '%']);
        $last = $stmt->fetchColumn();

        $nextSeq = 1;
        if (is_string($last) && preg_match('/(\d+)$/', $last, $matches)) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        return sprintf('%s%04d', $prefix, $nextSeq);
    }

    public static function findByNumber(string $patientNumber): ?self
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare('SELECT * FROM patients WHERE patient_number = :num LIMIT 1');
        $stmt->execute([':num' => $patientNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? new self($row) : null;
    }

    public static function findById(int $id): ?self
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->prepare('SELECT * FROM patients WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? new self($row) : null;
    }
}