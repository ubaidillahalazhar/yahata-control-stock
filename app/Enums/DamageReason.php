<?php

namespace App\Enums;

enum DamageReason: string
{
    case CHIPPING = 'CHIPPING';
    case BROKEN = 'BROKEN';
    case WEAR_NORMAL = 'WEAR_NORMAL';
    case SETUP_ERROR = 'SETUP_ERROR';
    case HABIS_LIFETIME = 'HABIS_LIFETIME';
    case PECAH_CRACK = 'PECAH_CRACK';
    case UNDER_LIFETIME = 'UNDER_LIFETIME';
    case SCRATCH = 'SCRATCH';
    case BURRY = 'BURRY';
    case OTHERS = 'OTHERS';

    public function label(): string
    {
        return match ($this) {
            self::CHIPPING => 'Chipping/Gompal',
            self::BROKEN => 'Broken/Patah',
            self::WEAR_NORMAL => 'Wear/Aus Normal',
            self::SETUP_ERROR => 'Setup Error',
            self::HABIS_LIFETIME => 'Habis Lifetime',
            self::PECAH_CRACK => 'Pecah/Crack',
            self::UNDER_LIFETIME => 'Under Lifetime',
            self::SCRATCH => 'Scratch',
            self::BURRY => 'Burry',
            self::OTHERS => 'Others',
        };
    }

    public static function options(): array
    {
        return array_map(
            fn (self $reason) => [
                'value' => $reason->value,
                'label' => $reason->label(),
            ],
            self::cases()
        );
    }
}
