<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\ValidationException;
use DateTimeImmutable;
use PDO;

class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $rules
     * @param array<string, string> $labels
     * @throws ValidationException
     */
    public function validate(array $data, array $rules, array $labels = []): void
    {
        $this->errors = [];

        foreach ($rules as $field => $ruleString) {
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $rawValue = $data[$field] ?? null;
            $value = is_string($rawValue) ? trim($rawValue) : $rawValue;

            $ruleList = array_filter(explode('|', $ruleString));
            $isEmpty = ($value === null || $value === '');

            foreach ($ruleList as $rule) {
                $params = [];
                if (str_contains($rule, ':')) {
                    [$rule, $paramStr] = explode(':', $rule, 2);
                    $params = explode(',', $paramStr);
                }

                if ($rule === 'required' && $isEmpty) {
                    $this->addError($field, "{$label} is required.");
                    break;
                }

                if ($isEmpty) {
                    continue;
                }

                $strVal = (string) $value;

                switch ($rule) {
                    case 'email':
                        if (!filter_var($strVal, FILTER_VALIDATE_EMAIL)) {
                            $this->addError($field, "{$label} must be a valid email address.");
                        }
                        break;

                    case 'phone':
                        if (!preg_match('/^\+?[0-9\s\-]{7,20}$/', $strVal)) {
                            $this->addError($field, "{$label} must be a valid phone number.");
                        }
                        break;

                    case 'min':
                        $min = (int) ($params[0] ?? 0);
                        if (mb_strlen($strVal) < $min) {
                            $this->addError($field, "{$label} must be at least {$min} characters.");
                        }
                        break;

                    case 'max':
                        $max = (int) ($params[0] ?? 255);
                        if (mb_strlen($strVal) > $max) {
                            $this->addError($field, "{$label} must not exceed {$max} characters.");
                        }
                        break;

                    case 'numeric':
                        if (!is_numeric($strVal)) {
                            $this->addError($field, "{$label} must be a number.");
                        }
                        break;

                    case 'between':
                        $min = (float) ($params[0] ?? 0);
                        $max = (float) ($params[1] ?? PHP_FLOAT_MAX);
                        if (!is_numeric($strVal) || (float) $strVal < $min || (float) $strVal > $max) {
                            $this->addError($field, "{$label} must be between {$min} and {$max}.");
                        }
                        break;

                    case 'date':
                        if (!$this->parseDate($strVal)) {
                            $this->addError($field, "{$label} must be a valid date (YYYY-MM-DD).");
                        }
                        break;

                    case 'date_past':
                        $date = $this->parseDate($strVal);
                        $today = new DateTimeImmutable('today');
                        if (!$date || $date > $today) {
                            $this->addError($field, "{$label} cannot be in the future.");
                        }
                        break;

                    case 'date_not_past':
                        $date = $this->parseDate($strVal);
                        $today = new DateTimeImmutable('today');
                        if (!$date || $date < $today) {
                            $this->addError($field, "{$label} cannot be in the past.");
                        }
                        break;

                    case 'regex':
                        $pattern = $params[0] ?? '';
                        if ($pattern !== '' && @preg_match($pattern, $strVal) !== 1) {
                            $this->addError($field, "{$label} format is invalid.");
                        }
                        break;

                    case 'unique':
                        // Format: unique:table,column or unique:table,column,ignoreId
                        $table = $params[0] ?? '';
                        $column = $params[1] ?? $field;
                        $ignoreId = $params[2] ?? null;

                        if ($table !== '' && $this->isDuplicate($table, $column, $strVal, $ignoreId)) {
                            $this->addError($field, "{$label} is already in use.");
                        }
                        break;
                }
            }
        }

        if (!empty($this->errors)) {
            throw new ValidationException($this->errors);
        }
    }

    private function addError(string $field, string $message): void
    {
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = $message;
        }
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            return null;
        }
        return $dt->setTime(0, 0);
    }

    private function isDuplicate(string $table, string $column, string $value, ?string $ignoreId): bool
    {
        // Whitelist allowed table & column names to prevent SQL identifier injection
        $allowedTables = ['users', 'doctors', 'patients', 'medicines'];
        $allowedColumns = ['username', 'doctor_number', 'patient_number', 'name'];

        if (!in_array($table, $allowedTables, true) || !in_array($column, $allowedColumns, true)) {
            return false;
        }

        $pdo = Database::getInstance()->getConnection();
        $sql = "SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :val";
        $params = [':val' => $value];

        if ($ignoreId !== null && $ignoreId !== '') {
            $sql .= ' AND id != :ignore_id';
            $params[':ignore_id'] = (int) $ignoreId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() > 0;
    }
}