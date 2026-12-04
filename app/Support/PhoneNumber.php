<?php

namespace App\Support;

class PhoneNumber
{
    /**
     * ITU-T E.164 international phone numbers (+ followed by 7-15 digits, first digit 1-9)
     * or local/national digit sequences (7-15 digits).
     */
    public const VALIDATION_REGEX = '/^(\+[1-9][0-9]{6,14}|[0-9]{7,15})$/';

    /**
     * Strip visual formatting (spaces, hyphens, parentheses, dots) while preserving leading '+'.
     */
    public static function sanitize(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if ($digits === '') {
            return '';
        }

        if (!$hasPlus && str_starts_with($digits, '00') && strlen($digits) >= 9) {
            return '+' . substr($digits, 2);
        }

        return ($hasPlus ? '+' : '') . $digits;
    }

    public static function validationRule(): string
    {
        return 'regex:' . self::VALIDATION_REGEX;
    }
}
