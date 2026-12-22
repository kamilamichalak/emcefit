<?php

namespace App\Domain\Reservations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Zasady odrabiania ustalone z Majką 6.12.2026, obowiązujące dla zajęć od stycznia 2027
 * (grudzień zostaje po staremu):
 * - odwołanie przez studio (także święta): odrobienie ważne od ogłoszenia do 30 dni po
 *   odwołanych zajęciach, także w kolejnym miesiącu — ale zajęcia w innym miesiącu niż
 *   odwołane tylko z aktywnym karnetem na tamten miesiąc,
 * - własna nieobecność: bez zmian (tylko w miesiącu zajęć),
 * - tańszy karnet za opuszczone całe tygodnie: za te tygodnie bez odrobień.
 *
 * Wyjątek (22.12.2026, prośba Mai): 30 dni ważności odrobienia za odwołanie przez studio
 * obowiązuje już dla zajęć od grudnia 2026 (STUDIO_CANCELLATION_FROM); reszta zasad od 2027.
 */
final class MakeupRules
{
    public const FROM = '2027-01-01';

    public const STUDIO_CANCELLATION_DAYS = 30;

    /** Od kiedy odrobienie za odwołanie przez studio jest ważne 30 dni (a nie do końca miesiąca). */
    public const STUDIO_CANCELLATION_FROM = '2026-12-01';

    public static function appliesTo(CarbonInterface $classDate): bool
    {
        return CarbonImmutable::parse($classDate->toDateString())->gte(CarbonImmutable::parse(self::FROM));
    }

    /**
     * Atrybuty odrobienia za zajęcia odwołane przez studio.
     *
     * @return array{expires_end_of_month: bool, valid_until: ?string}
     */
    public static function studioCancellation(CarbonInterface $classDate): array
    {
        if (CarbonImmutable::parse($classDate->toDateString())->lt(CarbonImmutable::parse(self::STUDIO_CANCELLATION_FROM))) {
            return ['expires_end_of_month' => true, 'valid_until' => null];
        }

        return [
            'expires_end_of_month' => false,
            'valid_until' => CarbonImmutable::parse($classDate->toDateString())->addDays(self::STUDIO_CANCELLATION_DAYS)->toDateString(),
        ];
    }
}
