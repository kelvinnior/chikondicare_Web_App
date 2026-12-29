<?php

declare(strict_types=1);

namespace App\Models;

class FullTimeDoctor extends Doctor
{
    public function isAvailableOn(string $date, string $timeSlot): bool
    {
        if (!$this->isActive) {
            return false;
        }

        // Standard clinic hours: 08:00:00 to 16:30:00, Monday to Saturday
        $dayOfWeek = (int) date('N', strtotime($date));
        if ($dayOfWeek === 7) {
            return false;
        }

        $slotSec = strtotime("1970-01-01 {$timeSlot}");
        if ($slotSec === false) {
            return false;
        }

        $startSec = strtotime('1970-01-01 08:00:00');
        $endSec = strtotime('1970-01-01 16:30:00');
        if ($slotSec < $startSec || $slotSec > $endSec) {
            return false;
        }

        return !$this->hasSlotConflict($date, $timeSlot);
    }
}