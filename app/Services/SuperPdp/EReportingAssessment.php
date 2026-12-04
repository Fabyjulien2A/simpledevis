<?php

namespace App\Services\SuperPdp;

/** Assessment of declared facts for an ordinary sale. No document or payment is transmitted. */
final class EReportingAssessment
{
    public function assess(string $scope, string $buyerTaxStatus, string $buyerEstablishment, string $vatDueOnCollection): array
    {
        if ($scope === 'outside') {
            return ['transaction' => 'outside', 'payment' => 'outside'];
        }
        if ($scope !== 'within') {
            return ['transaction' => 'review', 'payment' => 'review'];
        }

        $transaction = match (true) {
            $buyerTaxStatus === 'non_taxable' => 'b2c',
            $buyerTaxStatus === 'taxable' && $buyerEstablishment === 'france' => 'domestic_invoice',
            $buyerTaxStatus === 'taxable' && $buyerEstablishment === 'abroad' => 'international_b2b',
            default => 'review',
        };

        return ['transaction' => $transaction, 'payment' => match (true) {
            $transaction === 'review' => 'review',
            $vatDueOnCollection === 'yes' => 'collection',
            $vatDueOnCollection === 'no' => 'outside',
            default => 'review',
        }];
    }
}
