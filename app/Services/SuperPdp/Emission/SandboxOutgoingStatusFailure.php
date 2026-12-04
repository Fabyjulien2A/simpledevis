<?php

namespace App\Services\SuperPdp\Emission;

use Carbon\CarbonImmutable;
use RuntimeException;

/** Operational codes only, with no provider body or chained exception. */
final class SandboxOutgoingStatusFailure extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?CarbonImmutable $retryAt = null,
        public readonly ?string $credentialGeneration = null,
    ) {
        parent::__construct('Lecture des statuts SUPER PDP indisponible.');
    }
}
