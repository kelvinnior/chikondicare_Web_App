<?php

declare(strict_types=1);

namespace App\Models;

class VisitingDoctor extends Doctor
{
    private ?string $nextVisitDate;
    private int $visitDurationMinutes;

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(array $row)
    {
        parent::__construct($row);
        $this->nextVisitDate = isset($row['next_visit_date']) ? (string) $row['next_visit_date'] : null;
        $this->visitDurationMinutes = isset($row['visit_duration_minutes']) ? (int) $row['visit_duration_minutes'] : 120;
    }

    public function isAvailableOn(string $date, string $timeSlot): bool
    {
        if (!$this->isActive || $this->nextVisitDate === null) {
            return false;
        }

        // Visiting doctors can only be booked on their configured next visit date
        if ($date !== $this->nextVisitDate) {
            return false;
        }

        // Window starts at 09:00:00 for visit_duration_minutes
        $slotSec = strtotime("1970-01-01 {$timeSlot}");
        if ($slotSec === false) {
            return false;
        }

        $startSec = strtotime('1970-01-01 09:00:00');
        $endSec = $startSec + ($this->visitDurationMinutes * 60);

        if ($slotSec < $startSec || $slotSec >= $endSec) {
            return false;
        }

        return !$this->hasSlotConflict($date, $timeSlot);
    }

    public function getNextVisitDate(): ?string
    {
        return $this->nextVisitDate;
    }

    public function getVisitDurationMinutes(): int
    {
        return $this->visitDurationMinutes;
    }
}