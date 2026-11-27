<?php

declare(strict_types=1);

namespace App\Enums;

enum AttendanceStatus: string
{
    case PRESENTE = 'presente';
    case TARDANZA = 'tardanza';
    case FALTA = 'falta';
    case JUSTIFICADO = 'justificado';

    public function label(): string
    {
        return match ($this) {
            self::PRESENTE => 'Presente',
            self::TARDANZA => 'Tardanza',
            self::FALTA => 'Falta',
            self::JUSTIFICADO => 'Justificado',
        };
    }

    public function isPresent(): bool
    {
        return in_array($this, [self::PRESENTE, self::TARDANZA], true);
    }
}
