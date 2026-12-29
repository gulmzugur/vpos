<?php

declare(strict_types=1);

namespace Vpos\Statement;

use Vpos\Enum\Direction;
use Vpos\Payment\Pending;
use Vpos\Support\Iban;

/** Separates exact transfer matches from credits requiring review. */
final class Matcher
{
    /**
     * Match unprocessed credits without confirming any payments.
     *
     * @param iterable<Pending> $pendingPayments
     * @param iterable<Transaction> $transactions
     * @param list<string> $processedKeys
     */
    public function match(
        iterable $pendingPayments,
        iterable $transactions,
        array $processedKeys = [],
    ): Report {
        $processed = array_fill_keys($processedKeys, true);

        /** @var list<Pending> $pendings */
        $pendings = [];
        foreach ($pendingPayments as $pending) {
            $pendings[] = $pending;
        }

        /** @var list<Matched> $provisional */
        $provisional = [];
        /** @var list<Review> $review */
        $review = [];
        /** @var array<string, int> $counts */
        $counts = [];

        foreach ($transactions as $transaction) {
            if ($transaction->direction !== Direction::CREDIT) {
                continue;
            }

            if (isset($processed[$transaction->key])) {
                continue;
            }

            $matches = [];
            foreach ($pendings as $pending) {
                if ($pending->reference === null || $pending->reference === '') {
                    continue;
                }

                if (self::contains($transaction->description, $pending->reference)) {
                    $matches[] = $pending;
                }
            }

            if ($matches === []) {
                $review[] = new Review($transaction, 'Açıklamada bekleyen sipariş referans kodu bulunamadı.');
                continue;
            }

            if (count($matches) > 1) {
                $review[] = new Review($transaction, 'Hareket birden fazla bekleyen siparişle eşleşiyor.');
                continue;
            }

            $candidate = $matches[0];
            $reason = $this->mismatch($candidate, $transaction);
            if ($reason !== null) {
                $review[] = new Review($transaction, $reason, $candidate);
                continue;
            }

            $provisional[] = new Matched($candidate, $transaction);
            $counts[$candidate->order] = ($counts[$candidate->order] ?? 0) + 1;
        }

        $matched = [];
        foreach ($provisional as $item) {
            if (($counts[$item->pending->order] ?? 0) > 1) {
                $review[] = new Review(
                    $item->transaction,
                    'Aynı sipariş için birden fazla eşleşen banka hareketi bulundu.',
                    $item->pending,
                );
                continue;
            }

            $matched[] = $item;
        }

        return new Report(matched: $matched, review: $review);
    }

    /** Explain an account, amount, currency or deadline mismatch. */
    private function mismatch(Pending $pending, Transaction $transaction): ?string
    {
        $ibans = $pending->context['ibans'] ?? null;
        if (is_string($ibans) && trim($ibans) !== '') {
            $allowed = array_map(
                static fn (string $iban): string => Iban::normalize($iban),
                explode(',', $ibans),
            );
            if (!in_array($transaction->iban, $allowed, true)) {
                return 'Hareketin IBAN bilgisi bekleyen siparişin hesaplarıyla uyuşmuyor.';
            }
        }

        if ($transaction->amount->currency !== $pending->amount->currency) {
            return 'Para birimi bekleyen siparişle uyuşmuyor.';
        }

        if ($transaction->amount->amount !== $pending->amount->amount) {
            return 'Tutar bekleyen siparişle birebir eşleşmiyor.';
        }

        if ($pending->expires !== null && $transaction->date > $pending->expires) {
            return 'Hareket tarihi ödeme süresini aşıyor.';
        }

        return null;
    }

    /** Match a reference as a distinct alphanumeric token. */
    private static function contains(string $description, string $code): bool
    {
        $escaped = preg_quote($code, '/');

        return preg_match('/(?<![A-Za-z0-9])' . $escaped . '(?![A-Za-z0-9])/i', $description) === 1;
    }
}
