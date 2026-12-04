<?php

namespace App\Models;

use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Modèle devis.
 *
 * Un devis appartient à un utilisateur et à un client.
 * Il contient plusieurs lignes et peut être converti en facture.
 */
class Quote extends Model
{
    /**
     * Les attributs assignables en masse.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'client_id',
        'quote_number',
        'date',
        'status',
        'subtotal_ht',
        'total_tva',
        'total_ttc',
        'notes',
    ];

    /**
     * Conversion automatique du champ date.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'date' => 'date',
        'subtotal_ht' => 'decimal:2',
        'total_tva' => 'decimal:2',
        'total_ttc' => 'decimal:2',
    ];

    /**
     * Un devis appartient à un utilisateur.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Un devis appartient à un client.
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Un devis contient plusieurs lignes.
     */
    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class);
    }

    /**
     * Un devis peut être converti en une facture.
     */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /**
     * Génère un numéro de devis du type DEV-2026-0001.
     */
    public static function generateQuoteNumber(): string
    {
        $prefix = 'DEV-'.now()->year.'-';
        $numbers = self::query()->where('quote_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(quote_number) DESC')
            ->orderByDesc('quote_number')
            ->cursor(['quote_number']);

        foreach ($numbers as $quote) {
            $suffix = substr($quote->quote_number, strlen($prefix));
            if (str_starts_with($quote->quote_number, $prefix)
                && preg_match('/\A(?:[0-9]{4}|[1-9][0-9]{4,})\z/', $suffix)) {
                return $prefix.str_pad((string) BigInteger::of($suffix)->plus(1), 4, '0', STR_PAD_LEFT);
            }
        }

        return $prefix.'0001';
    }
}
