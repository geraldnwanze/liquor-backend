<?php

namespace App\Enums;

/** What a bulk order is for. */
enum EventType: string
{
    case Wedding = 'wedding';
    case Burial = 'burial';
    case Party = 'party';
    case Corporate = 'corporate';
    case Resale = 'resale';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Wedding => 'Wedding',
            self::Burial => 'Burial or memorial',
            self::Party => 'Party or celebration',
            self::Corporate => 'Company event or gifts',
            self::Resale => 'Bar, shop or resale',
            self::Other => 'Something else',
        };
    }
}
