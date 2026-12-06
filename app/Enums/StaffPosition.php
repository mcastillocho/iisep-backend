<?php

declare(strict_types=1);

namespace App\Enums;

enum StaffPosition: string
{
    case ADMIN = 'admin';
    case COORD = 'coord';
    case SECRE = 'secre';
    case RECEP = 'recep';

    public function label(): string
    {
        return match ($this) {
            self::ADMIN => 'Dirección General / Admin',
            self::COORD => 'Coordinación Académica',
            self::SECRE => 'Secretaría Académica',
            self::RECEP => 'Recepción / Front-Desk',
        };
    }

    public function level(): int
    {
        return match ($this) {
            self::ADMIN => 4,
            self::COORD => 3,
            self::SECRE => 2,
            self::RECEP => 1,
        };
    }
}
