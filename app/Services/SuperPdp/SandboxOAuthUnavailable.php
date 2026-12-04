<?php

namespace App\Services\SuperPdp;

use RuntimeException;

final class SandboxOAuthUnavailable extends RuntimeException
{
    public const BUSY = 'Renouvellement temporairement en cours, veuillez réessayer.';

    public const RENEW = 'Connexion SUPER PDP à renouveler.';

    public const RECONNECT = 'Reconnexion à SUPER PDP nécessaire.';

    public const UNAVAILABLE = 'Synchronisation temporairement indisponible.';
}
