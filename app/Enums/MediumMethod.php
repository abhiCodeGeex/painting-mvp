<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;
use Filament\Support\Contracts\HasLabel;

/**
 * How a medium is produced. Machine: priced from paint/ink and machine cost per m², and its paints
 * and inks are taken from stock. Hand-painted: an artist paints it (their fee prices it, no stock).
 */
enum MediumMethod: string implements HasLabel
{
    use HasOptions;

    case Machine = 'machine';
    case HandPainted = 'hand_painted';

    public function getLabel(): string
    {
        return match ($this) {
            self::Machine => 'Machine',
            self::HandPainted => 'Hand-painted by artist',
        };
    }
}
