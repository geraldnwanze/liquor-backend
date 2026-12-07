<?php

namespace App\Enums;

/** Courier companies used for deliveries outside our own area. A zone with no carrier is delivered by us. */
enum DeliveryCarrier: string
{
    case Fez = 'fez';
    case Guo = 'guo';

    public function label(): string
    {
        return match ($this) {
            self::Fez => 'Fez Delivery',
            self::Guo => 'GUO',
        };
    }
}
