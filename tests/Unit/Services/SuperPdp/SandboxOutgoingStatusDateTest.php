<?php

use App\Services\SuperPdp\Emission\SandboxOutgoingStatusSync;

it('interprets absolute provider timestamps in UTC without inventing dates', function ($value, ?string $expected) {
    $service = new ReflectionClass(SandboxOutgoingStatusSync::class);
    $date = $service->getMethod('eventDate')->invoke($service->newInstanceWithoutConstructor(), $value);

    expect($date?->format('Y-m-d\TH:i:s.uP'))->toBe($expected);
})->with([
    'microseconds' => ['2026-11-24T16:57:15.529441Z', '2026-11-24T16:57:15.529441+00:00'],
    'whole seconds' => ['2026-11-24T16:57:15Z', '2026-11-24T16:57:15.000000+00:00'],
    'explicit offset' => ['2026-11-24T22:27:15.529441+05:30', '2026-11-24T16:57:15.529441+00:00'],
    'missing date' => [null, null],
    'empty date' => ['', null],
    'invalid date' => ['not-a-date', null],
    'relative date' => ['tomorrow', null],
    'calendar overflow' => ['2026-02-30T16:57:15Z', null],
]);
