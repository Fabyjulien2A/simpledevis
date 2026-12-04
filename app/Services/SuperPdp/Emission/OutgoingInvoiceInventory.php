<?php

namespace App\Services\SuperPdp\Emission;

interface OutgoingInvoiceInventory
{
    public function outgoingPage(?int $before, int $limit): array;
}
