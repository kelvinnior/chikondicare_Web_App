<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

class Payment
{
    public static function generateReceiptNumber(): string
    {
        $pdo = Database::getInstance()->getConnection();
        $year = date('Y');
        $prefix = "RCT-{$year}-";

        $stmt = $pdo->prepare(
            'SELECT receipt_number FROM payments
             WHERE receipt_number LIKE :prefix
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

    public static function record(
        int $consultationId,
        int $patientId,
        float $amount,
        string $paymentMethod,
        int $recordedBy
    ): string {
        $receiptNumber = self::generateReceiptNumber();
        $pdo = Database::getInstance()->getConnection();

        $stmt = $pdo->prepare(
            'INSERT INTO payments (receipt_number, consultation_id, patient_id, amount, payment_method, recorded_by)
             VALUES (:receipt_number, :consultation_id, :patient_id, :amount, :payment_method, :recorded_by)'
        );
        $stmt->execute([
            ':receipt_number' => $receiptNumber,
            ':consultation_id' => $consultationId,
            ':patient_id' => $patientId,
            ':amount' => number_format($amount, 2, '.', ''),
            ':payment_method' => $paymentMethod,
            ':recorded_by' => $recordedBy,
        ]);

        return $receiptNumber;
    }
}