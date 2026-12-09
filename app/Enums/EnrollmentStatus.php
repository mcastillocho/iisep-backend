<?php

declare(strict_types=1);

namespace App\Enums;

enum EnrollmentStatus: string
{
    case PREINSCRITO = 'preinscrito';
    case ACTIVO = 'activo';
    case COMPLETADO = 'completado';
    case CONVALIDADO = 'convalidado';
    case RETIRADO = 'retirado';
    case ANULADO = 'anulado';

    public function label(): string
    {
        return match ($this) {
            self::PREINSCRITO => 'Preinscrito',
            self::ACTIVO => 'Activo',
            self::COMPLETADO => 'Completado',
            self::CONVALIDADO => 'Convalidado',
            self::RETIRADO => 'Retirado',
            self::ANULADO => 'Anulado',
        };
    }
}
