<?php

declare(strict_types=1);

namespace VaAcars;

final class AircraftSpeeds
{
    /** Nominal groundspeed in knots for 100–50, 50–25, 25–10, 10–5 and 5–0 NM. */
    private static function speeds(string $aircraft): ?array
    {
        // Also accept ICAO FPL forms such as H/B744/L and A320/M.
        $code = strtoupper(trim($aircraft));
        if (!preg_match('~^(?:[HLMJ]/)?([A-Z0-9]{2,4})(?:/|$)~D', $code, $parts)) {
            return null;
        }
        // Fleet exports may use non-ICAO labels for the 777F, MD-11F and PA-28.
        $type = match ($parts[1]) {
            'B77F' => 'B77L',
            'MD1F' => 'MD11',
            'PA28' => 'P28A',
            default => $parts[1],
        };
        return match ($type) {
            'A306', 'A30B', 'A310', 'A332', 'A333', 'A338', 'A339', 'A342', 'A343', 'A345', 'A346',
            'A359', 'A35K', 'A388', 'B741', 'B742', 'B743', 'B744', 'B748', 'B74S', 'B762', 'B763',
            'B764', 'B772', 'B773', 'B77L', 'B77W', 'B779', 'B788', 'B789', 'B78X', 'DC10', 'MD11',
            'A337', 'A3ST', 'B74R', 'B778', 'BLCF', 'IL62', 'IL86', 'IL96', 'L101'
                => [360, 290, 220, 175, 150],
            'A318', 'A319', 'A320', 'A321', 'A19N', 'A20N', 'A21N', 'BCS1', 'BCS3', 'B712', 'B732',
            'B733', 'B734', 'B735', 'B736', 'B737', 'B738', 'B739', 'B37M', 'B38M', 'B39M', 'B3XM',
            'B752', 'B753', 'MD81', 'MD82', 'MD83', 'MD87', 'MD88', 'MD90', 'C919', 'T204'
                => [350, 280, 210, 165, 140],
            'B701', 'B703', 'B720', 'B721', 'B722', 'DC86', 'DC87', 'T154' => [330, 270, 210, 170, 145],
            'A124', 'IL76' => [300, 250, 210, 170, 145],
            'CRJ1', 'CRJ2', 'CRJ7', 'CRJ9', 'CRJX', 'E135', 'E145', 'E170', 'E75L', 'E75S', 'E190',
            'E195', 'E290', 'E295', 'F70', 'F100', 'RJ70', 'RJ85', 'RJ1H', 'B461', 'B462', 'B463',
            'A148', 'A158', 'AJ27', 'AN72', 'DC91', 'DC92', 'DC93', 'DC94', 'DC95', 'E275', 'E45X',
            'F28', 'J328', 'SU95', 'T134', 'YK42'
                => [330, 270, 200, 160, 135],
            'C25A', 'C25B', 'C25C', 'C510', 'C525', 'C550', 'C560', 'C56X', 'C680', 'C68A', 'C700',
            'C750', 'CL30', 'CL35', 'CL60', 'GLF4', 'GLF5', 'GLF6', 'GLEX', 'GL7T', 'E50P', 'E55P',
            'BE40', 'BE4W', 'C25M', 'C650', 'E35L', 'E545', 'E550', 'F2TH', 'F900', 'FA7X', 'FA8X',
            'G280', 'GA6C', 'GA7C', 'GL5T', 'H25B', 'H25C', 'LJ31', 'LJ35', 'LJ40', 'LJ45', 'LJ60', 'LJ75', 'PC24'
                => [340, 275, 205, 160, 130],
            'AT43', 'AT45', 'AT46', 'AT72', 'AT75', 'AT76', 'DH8A', 'DH8B', 'DH8C', 'DH8D', 'D328',
            'F50', 'SF34', 'SB20', 'AT44', 'AT73', 'A140', 'AN12', 'AN24', 'AN26', 'AN32', 'C130', 'C30J',
            'C27J', 'C295', 'CN35', 'CVLT', 'E120', 'F27', 'JS41', 'L188', 'P180'
                => [250, 220, 170, 140, 115],
            'PC12', 'TBM7', 'TBM8', 'TBM9', 'B350', 'BE20', 'BE9L', 'C408', 'B190', 'BE10', 'BE30', 'BE9T',
            'C425', 'C441', 'D228', 'E110', 'JS31', 'JS32', 'L410', 'SW3', 'SW4'
                => [230, 200, 155, 125, 100],
            'A748', 'BE99', 'C212', 'DHC7', 'SH33', 'SH36', 'DC3T' => [190, 170, 145, 120, 100],
            'C208', 'DHC6', 'PC6T', 'SC7', 'Y12' => [155, 140, 120, 100, 85],
            'C402', 'C404', 'C414', 'C421', 'PA31', 'PA34' => [175, 150, 125, 110, 95],
            'DC6', 'DC7', 'CONI', 'CVLP' => [220, 190, 155, 130, 110],
            'DC3', 'DC3S', 'DC4', 'C46' => [155, 135, 115, 95, 80],
            'JU52', 'AN2', 'DHC2', 'DHC3', 'BN2P' => [105, 95, 85, 75, 65],
            'C150', 'C152', 'C172', 'C182', 'C206', 'DA40', 'DA42', 'DA62', 'P28A', 'P28R', 'P28B', 'P28S', 'P28T', 'P28U',
            'SR20', 'SR22', 'BE36', 'BE58', 'BE33', 'BE35', 'BE55', 'BE76', 'C210', 'C82R', 'T206', 'T210'
                => [110, 105, 95, 80, 65],
            default => null,
        };
    }

    public static function landing(mixed $type, mixed $distance, mixed $speed, int $stamp): ?int
    {
        if (!is_string($type) || !is_numeric($speed) || $speed <= 50 || !is_finite((float) $speed)
            || !is_numeric($distance) || $distance < 0 || !is_finite((float) $distance)) {
            return null;
        }
        $limits = self::speeds($type);
        if ($limits === null) {
            return null;
        }
        $hours = max(0, $distance - 100) / $speed;
        $outer = 100;
        foreach ([50, 25, 10, 5, 0] as $i => $inner) {
            $knots = min($speed, $limits[$i]);
            if ($inner === 0 && $distance <= 5) {
                // In the final five miles the observed wind-adjusted speed is more useful.
                $knots = $speed;
            }
            $hours += max(0, min($outer, $distance) - $inner) / $knots;
            $outer = $inner;
        }
        return $stamp + (int) round($hours * 3600);
    }
}
