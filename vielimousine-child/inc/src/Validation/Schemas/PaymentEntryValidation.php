<?php
declare(strict_types=1);

namespace Vie\Validation\Schemas;

final class PaymentEntryValidation
{
    public static function rules(): array
    {
        return [
            'order_id'       => 'required|int|exists:vie_order,id',
            'type'           => 'required|string|in:deposit,payment,refund,void',
            'amount'         => 'required|int|min:1',
            'method'         => 'required|string|in:sepay,bank_transfer,cash,manual',
            'gateway'        => 'nullable|string|max:30',
            'transaction_id' => 'nullable|string|max:100',
            'note'           => 'nullable|string|max:500',
            'paid_at'        => 'nullable|string|max:40',
        ];
    }

    /**
     * Normalize paid_at to MySQL DATETIME ('Y-m-d H:i:s') in site timezone (Asia/Ho_Chi_Minh).
     * Returns current_time('mysql') when omitted/empty, or null if invalid.
     */
    public static function normalizePaidAt(mixed $raw): ?string
    {
        $tz = function_exists('wp_timezone')
            ? wp_timezone()
            : new \DateTimeZone('Asia/Ho_Chi_Minh');

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return function_exists('current_time')
                ? current_time('mysql')
                : (new \DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
        }

        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $trimmed)) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $trimmed, $tz);
            if ($dt !== false && $dt->format('Y-m-d H:i:s') === $trimmed) {
                return $trimmed;
            }
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz);
            if ($dt !== false && $dt->format('Y-m-d') === $trimmed) {
                return $dt->format('Y-m-d') . ' 00:00:00';
            }
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+\-]\d{2}:?\d{2})?$/', $trimmed)) {
            try {
                $dt = new \DateTimeImmutable($trimmed, $tz);
                return $dt->setTimezone($tz)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}

