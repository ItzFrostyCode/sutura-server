<?php

namespace App\Support;

use App\Models\JobOrder;
use App\Models\Store;

/** A globally unique tracking code for the public tracker: the shop's prefix and 6 random characters. */
class TrackingCode
{
    /**
     * The shop's part of a tracking code: its store_code, else the first four letters of its name (padded
     * with X), or SUTR when there is no shop. Codes are unique across all shops, because the public tracker
     * only gets the code.
     */
    public static function prefix($store): string
    {
        if (is_numeric($store)) {
            $store = Store::find($store);
        }
        if (! $store) {
            return 'SUTR';
        }
        if (! empty($store->store_code)) {
            return strtoupper($store->store_code);
        }
        $known = [
            'thread-needle' => 'TNED',
        ];
        if (isset($known[$store->slug])) {
            return $known[$store->slug];
        }

        $letters = preg_replace('/[^A-Za-z]/', '', $store->name);
        if (strlen($letters) >= 4) {
            return strtoupper(substr($letters, 0, 4));
        }

        return strtoupper(str_pad($letters, 4, 'X'));
    }

    public static function make(?Store $store = null): string
    {
        $prefix = self::prefix($store);
        $charset = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

        while (true) {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $charset[random_int(0, strlen($charset) - 1)];
            }
            // Ensure a combination of letters and numbers.
            if (! preg_match('/[0-9]/', $suffix) || ! preg_match('/[A-Z]/', $suffix)) {
                continue;
            }
            $code = "{$prefix}{$suffix}";
            if (! JobOrder::withTrashed()->where('tracking_code', $code)->exists()) {
                return $code;
            }
        }
    }
}
