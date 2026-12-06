<?php

declare(strict_types=1);

namespace App\Enums;

enum StudentCareerStatus: string
{
    case ACTIVO = 'activo';
    case EGRESADO = 'egresado';
    case TITULADO = 'titulado';
    case EN_RESERVA = 'en_reserva';
    case RETIRADO = 'retirado';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVO => 'Activo',
            self::EGRESADO => 'Egresado',
            self::TITULADO => 'Titulado',
            self::EN_RESERVA => 'En Reserva',
            self::RETIRADO => 'Retirado',
        };
    }
}
