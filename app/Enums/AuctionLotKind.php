<?php

namespace App\Enums;

/**
 * How a lot is sold. Recording the winner works the same for both (at close
 * from the bid sheet, or as the auctioneer sells it); the kind is a label
 * for the lots list and reporting.
 */
enum AuctionLotKind: string
{
    case Silent = 'silent';
    case Live = 'live';

    public function label(): string
    {
        return match ($this) {
            self::Silent => __('Silent'),
            self::Live => __('Live'),
        };
    }
}
