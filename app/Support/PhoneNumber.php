<?php

namespace App\Support;

/** Canonical contact-number handling shared by registration, profiles, orders, imports, and SMS. */
class PhoneNumber
{
    /** @return string|null canonical string, or null when the value is incomplete/invalid */
    public static function normalize(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === '') {
            return null;
        }

        // Philippine local/international variants always use the canonical +63 form.
        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            if (! str_starts_with($digits, '09')) {
                return null;
            }
            $digits = '63'.substr($digits, 1);
        } elseif (str_starts_with($digits, '0')) {
            return null;
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '63'.$digits;
        } elseif (str_starts_with($digits, '63') && strlen($digits) === 12) {
            // Already in international digits; retain the country code.
            $digits = $digits;
        } elseif (str_starts_with($digits, '0063') && strlen($digits) === 14) {
            $digits = substr($digits, 2);
        }

        if (preg_match('/^639\d{9}$/', $digits)) {
            return '+'.$digits;
        }

        // Preserve valid non-Philippine numbers as strings. International
        // prefixes are normalized to "+", while plain domestic numbers retain
        // their digits so they are never parsed as numeric values.
        if ($hasPlus || str_starts_with($digits, '00')) {
            $international = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
            if (preg_match('/^\d{7,15}$/', $international)) {
                return '+'.$international;
            }
        }

        return preg_match('/^\d{7,15}$/', $digits) ? $digits : null;
    }

    /** "+63 917 *** 4567" — enough to recognise, not enough to copy. */
    public static function mask(?string $normalized): string
    {
        return $normalized ? substr($normalized, 0, 3).' '.substr($normalized, 3, 3).' *** '.substr($normalized, -4) : '—';
    }
}
