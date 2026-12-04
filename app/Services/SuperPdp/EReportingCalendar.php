<?php

namespace App\Services\SuperPdp;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class EReportingCalendar
{
    public const REGIMES = [
        'normal_monthly' => 'Réel normal mensuel',
        'normal_quarterly' => 'Réel normal trimestriel',
        'franchise' => 'Franchise en base',
        'simplified' => 'Régime simplifié hors agriculture',
    ];

    public function period(CarbonImmutable $day, string $regime, string $flow): array
    {
        if (! isset(self::REGIMES[$regime]) || ! in_array($flow, ['transaction', 'payment'], true)) {
            throw new InvalidArgumentException('Périmètre déclaratif inconnu.');
        }
        // The transition depends on the company's actual fiscal year and regime.
        if ($regime === 'simplified' && $day->year >= 2027) {
            throw new InvalidArgumentException('Confirmez le régime applicable après la transition fiscale de 2027.');
        }

        $start = $day->startOfMonth();
        $end = $day->endOfMonth();
        if ($regime === 'franchise') {
            $start = $day->month % 2 === 0 ? $start->subMonth() : $start;
            $end = $start->addMonth()->endOfMonth();
        } elseif ($regime === 'normal_monthly' && $flow === 'transaction') {
            if ($day->day <= 10) {
                $end = $day->day(10);
            } elseif ($day->day <= 20) {
                $start = $day->day(11);
                $end = $day->day(20);
            } else {
                $start = $day->day(21);
            }
        }
        if (in_array($regime, ['franchise', 'simplified'], true)) {
            $following = $end->startOfMonth()->addMonth();
            $from = $following->day(25)->toDateString();
            // Annex IV, articles 41 septies M and P, specify the 30th for both flows.
            $deadline = $following->day(min(30, $following->daysInMonth))->toDateString();
        } else {
            $from = null;
            $deadline = $end->addDays(10)->toDateString();
        }

        return ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'window_start' => $from, 'deadline' => $deadline];
    }
}
