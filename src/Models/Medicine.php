<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

class Medicine
{
    public int $id;
    public string $name;
    public ?string $description;
    public string $unit;
    public bool $isActive;

    /**
     * @param array<string, mixed> $row
     */
    public function __construct(array $row)
    {
        $this->id = (int) $row['id'];
        $this->name = (string) $row['name'];
        $this->description = isset($row['description']) ? (string) $row['description'] : null;
        $this->unit = (string) $row['unit'];
        $this->isActive = (bool) ($row['is_active'] ?? true);
    }

    /**
     * @return array<int, self>
     */
    public static function allActive(): array
    {
        $pdo = Database::getInstance()->getConnection();
        $stmt = $pdo->query('SELECT * FROM medicines WHERE is_active = 1 ORDER BY name ASC');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn(array $row): self => new self($row), $rows);
    }
}