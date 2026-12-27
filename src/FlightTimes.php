<?php

declare(strict_types=1);

namespace VaAcars;

/** Gate clocks for OPS and the public board, with separate runway events for FLT INFO. */
final class FlightTimes
{
    private const NAMES = [
        'STD' => 'Scheduled Time of Departure', 'ETD' => 'Estimated Time of Departure', 'ATD' => 'Actual Time of Departure',
        'EOBT' => 'Estimated Off-Block Time', 'TOBT' => 'Target Off-Block Time', 'TSAT' => 'Target Start-Up Approval Time',
        'AOBT' => 'Actual Off-Block Time', 'CTOT' => 'Calculated Take-Off Time', 'ETOT' => 'Estimated Take-Off Time',
        'ATOT' => 'Actual Take-Off Time', 'ELDT' => 'Estimated Landing Time', 'ALDT' => 'Actual Landing Time',
        'STA' => 'Scheduled Time of Arrival', 'ETA' => 'Estimated Time of Arrival', 'ATA' => 'Actual Time of Arrival',
        'EIBT' => 'Estimated In-Block Time', 'AIBT' => 'Actual In-Block Time',
    ];

    public array $details = [];
    public ?string $inBlockHint = null;
    public ?array $departure;
    public ?array $arrival;
    public ?array $primary;
    public bool $airborne;
    public bool $landed;
    public ?string $progressText = null;

    private static function clock(string $label, ?string $value, string $source, ?string $calc = null): ?array
    {
        if ($value === null) {
            return null;
        }
        $description = self::NAMES[$label] . "\nSource: " . $source . ($calc === null ? '' : "\nCalc: " . $calc);
        return compact('label', 'value', 'description');
    }

    private static function countdown(string $event, ?int $minutes, ?int $difference = null): ?string
    {
        if ($minutes === null || $minutes < 0) {
            return null;
        }
        $duration = static fn (int $n): string => $n === 1 ? '1 minute' : "$n minutes";
        $when = $minutes === 0 ? 'now' : 'in ' . $duration($minutes);
        $offset = $difference ? ', ' . $duration(abs($difference)) . ($difference > 0 ? ' late' : ' early') : '';
        return "Estimated $event $when$offset.";
    }

    public function __construct(Flight $model, bool $details = false, ?int $now = null)
    {
        $leg = $model->booking;
        $live = $model->atc;
        $sample = $live['sample'] ?? [];
        $si = $model->si['sample'] ?? [];
        $network = isset($model->row['vatsim']) ? 'VATSIM' : 'IVAO';
        $std = $leg['std'] ?? (!empty($leg['booking_only']) || $model->phase === 'Scheduled' ? ($leg['eobt'] ?? null) : null);
        $sta = $leg['sta'] ?? null;
        $out = $leg['taxi_out'] ?? $live['taxi_out'] ?? null;
        $in = $leg['taxi_in'] ?? $live['taxi_in'] ?? $model->si['taxi_in'] ?? null;
        $off = FlightForecast::offBlocksAt($model->row);
        $atd = $off === null ? ($leg['atd'] ?? null) : gmdate('Hi\Z', $off);
        $offSource = $off !== null && $off === ($sample['off_blocks_at'] ?? null) ? $network : ($leg['off_source'] ?? 'vAMSYS');
        $offRule = $off === null ? null : 'First observed pushback or taxi';
        $takeoff = $leg['takeoff_at'] ?? $sample['takeoff_at'] ?? null;
        $landing = $leg['landing_at'] ?? $sample['landing_at'] ?? $si['landing_at'] ?? null;
        $landingSource = $leg['landing_source'] ?? (isset($sample['landing_at']) ? $network : 'SI');
        $phase = strtolower($model->phase ?? '');
        $taxiIn = FlightPhase::taxiIn($phase);
        $ata = $taxiIn ? null : ($leg['ata'] ?? null);
        $onBlocks = in_array($phase, ['on blocks', 'completed'], true)
            || ($phase === 'arrived' && empty($leg['booking_only'])) || !empty($leg['completed']);
        $landed = $onBlocks || $taxiIn || $landing !== null || !empty($leg['landed']) || $ata !== null;
        $this->landed = $landed;
        $this->airborne = !$landed && ($takeoff !== null || !empty($leg['airborne']) || !empty($sample['airborne']) || !empty($si['airborne']));
        $departed = $landed || $this->airborne || $atd !== null || !empty($sample['off_blocks'])
            || !empty($si['off_blocks']) || FlightPhase::taxiOut($model->phase);
        $eobt = $live['eobt'] ?? $leg['eobt'] ?? null;
        $eobtSource = isset($live['eobt']) ? $network : 'vAMSYS';
        $slot = $live['ctot'] ?? null;
        $base = !$departed || ($details && !$landed && !$this->airborne) ? FlightForecast::departure($model->row) : null;
        $basis = $base['label'] ?? 'STD';
        $source = match ($basis) {
            'CTOT', 'TOBT', 'TSAT' => 'vIFF',
            'EOBT' => $eobtSource,
            'AOBT' => $offSource,
            default => 'vAMSYS',
        };
        $etd = $base['value'] ?? $std;
        $rule = $basis;
        if (!$departed && $slot !== null && $out !== null) {
            $target = FlightForecast::shift($slot, -$out);
            if ($etd === null || FlightPhase::scheduleDifference($etd, $target) > 0) {
                $etd = $target;
                $source = 'vIFF';
                $rule = "CTOT - $out min taxi-out";
            }
        }

        $forecast = !$landed && ($details || $departed) ? FlightForecast::arrival($model->row) : null;
        $eta = $forecast['value'] ?? null;
        $etaSource = $forecast['source'] ?? 'vAMSYS';
        $etaRule = $forecast['gate_calc'] ?? null;
        if ($landing !== null && $ata === null && $in !== null && !$onBlocks) {
            $eta = gmdate('Hi\Z', $landing + 60 * $in);
            $etaSource = $landingSource;
            $etaRule = "ALDT + $in min taxi-in";
        }
        $scheduled = !$departed && $phase === 'scheduled';
        $this->departure = match (true) {
            $scheduled => self::clock('STD', $std, 'vAMSYS'),
            $departed => self::clock('ATD', $atd, $offSource, $offRule),
            default => self::clock('ETD', $etd, $source, $rule),
        };
        $this->arrival = match (true) {
            !$departed => self::clock('STA', $sta, 'vAMSYS'),
            $ata !== null => self::clock('ATA', $ata, 'vAMSYS'),
            default => self::clock('ETA', $eta, $etaSource, $etaRule),
        };
        $this->primary = $departed ? ($this->arrival ?? $this->departure) : $this->departure;
        if (!$details) {
            return;
        }

        $ctot = $slot ?? $live['assigned_ctot'] ?? $leg['assigned_ctot'] ?? null;
        $etot = !$landed && !$this->airborne ? FlightForecast::takeoff($model->row) : null;
        $now ??= time();
        $clock = gmdate('Hi\Z', $now);
        // Count down to the runway, but compare the two gate times for punctuality.
        $this->progressText = match (true) {
            $landed => 'Flight has landed.',
            $scheduled => 'Flight is scheduled.',
            $this->airborne => self::countdown('landing',
                isset($forecast['at']) && $in !== null
                    ? intdiv($forecast['at'], 60) - $in - intdiv($now, 60)
                    : FlightPhase::scheduleDifference($clock, $forecast['eldt'] ?? null),
                FlightPhase::scheduleDifference($sta, $eta)),
            default => self::countdown('departure', FlightPhase::scheduleDifference($clock, $slot ?? $etot)),
        };
        $inBlock = self::clock('EIBT', $eta, $etaSource, $etaRule);
        $this->inBlockHint = $inBlock['description'] ?? null;
        $this->details = array_filter([
            'STD' => self::clock('STD', $std, 'vAMSYS'),
            'EOBT' => !$departed && !isset($live['tobt']) && $eobt !== $std ? self::clock('EOBT', $eobt, $eobtSource) : null,
            'TOBT' => !$departed ? self::clock('TOBT', $live['tobt'] ?? null, 'vIFF') : null,
            'TSAT' => !$departed ? self::clock('TSAT', $live['tsat'] ?? null, 'vIFF') : null,
            'AOBT' => self::clock('AOBT', $atd, $offSource, $offRule),
            'CTOT' => self::clock('CTOT', $ctot, 'vIFF'),
            'ETOT' => $etot !== $ctot ? self::clock('ETOT', $etot, $source, "$basis + $out min taxi-out") : null,
            'ATOT' => $takeoff === null ? null : self::clock('ATOT', gmdate('Hi\Z', $takeoff),
                $leg['takeoff_source'] ?? $network, 'First airborne observation'),
            'ELDT' => self::clock('ELDT', $forecast['eldt'] ?? null, $etaSource, $forecast['landing_calc'] ?? null),
            'ALDT' => $landing === null ? null : self::clock('ALDT', gmdate('Hi\Z', $landing), $landingSource, 'First landing observation'),
            'STA' => self::clock('STA', $sta, 'vAMSYS'),
            'EIBT' => $eta !== $sta ? $inBlock : null,
            'AIBT' => self::clock('AIBT', $ata, 'vAMSYS'),
        ]);
    }
}
