<?php

namespace App\Services\SuperPdp\Emission;

use RuntimeException;

final class SandboxOutgoingStatusStopped extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Exécution du suivi sortant interrompue.');
    }
}
