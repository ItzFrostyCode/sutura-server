<?php

namespace App\Support;

use App\Models\CatalogItem;
use App\Models\Service;
use App\Models\Store;
use Illuminate\Validation\Rule;

/**
 * Measurement / final-fitting / payment requirements.
 *
 * Precedence (most specific wins, per field): design -> its linked service ->
 * store default.
 * Job orders snapshot the resolved values when they are created.
 */
class OrderRequirements
{
    public const MEASUREMENT = ['none', 'existing', 'shop'];

    public const FITTING = ['none', 'optional', 'required'];

    public const PAYMENT = ['none', 'full', 'deposit', 'custom'];

    /** What an owner can choose. "Pay at pick-up" is gone: production never starts on less than MIN_DEPOSIT_PERCENT. */
    public const PAYMENT_CHOICES = ['full', 'deposit', 'custom'];

    /** What a rush order is paid when ordered online (per service / design; null = the usual rule). */
    public const RUSH_PAYMENT = ['full', 'deposit'];

    /** Shop rule (2026-11-15): a made-to-order job, walk-in or online, starts production only after at least half is paid. */
    public const MIN_DEPOSIT_PERCENT = 50;

    /** Validation rules for the nullable offering-level fields (service/design). */
    public static function offeringRules(): array
    {
        return [
            'measurement_requirement' => ['nullable', Rule::in(self::MEASUREMENT)],
            'fitting_requirement' => ['nullable', Rule::in(self::FITTING)],
            'payment_policy' => ['nullable', Rule::in(self::PAYMENT_CHOICES)],
            'payment_policy_percent' => ['nullable', 'integer', 'min:'.self::MIN_DEPOSIT_PERCENT, 'max:100'],
            'rush_payment_policy' => ['nullable', Rule::in(self::RUSH_PAYMENT)],
        ];
    }

    /** Validation rules for the store-wide defaults (never null). */
    public static function storeRules(): array
    {
        return [
            'default_measurement_requirement' => ['sometimes', Rule::in(self::MEASUREMENT)],
            'default_measurement_unit' => ['sometimes', Rule::in(['in', 'cm'])],
            'default_fitting_requirement' => ['sometimes', Rule::in(self::FITTING)],
            'default_payment_policy' => ['sometimes', Rule::in(self::PAYMENT_CHOICES)],
            'default_payment_percent' => ['sometimes', 'integer', 'min:'.self::MIN_DEPOSIT_PERCENT, 'max:100'],
        ];
    }

    /**
     * @param  array<int, CatalogItem|Service|null>  $chain  most specific first
     * @return array{measurement_requirement:string,fitting_requirement:string,payment_policy:string,payment_policy_percent:int}
     */
    public static function resolve(Store $store, array $chain): array
    {
        $pick = function (string $field, string $storeValue) use ($chain) {
            foreach ($chain as $source) {
                if ($source && $source->{$field} !== null) {
                    return $source->{$field};
                }
            }

            return $storeValue;
        };

        $policy = $pick('payment_policy', $store->default_payment_policy ?? 'deposit');
        // The percent travels with whichever level supplied the policy.
        $percent = $store->default_payment_percent ?? 50;
        foreach ($chain as $source) {
            if ($source && $source->payment_policy !== null) {
                $percent = $source->payment_policy_percent ?? 50;
                break;
            }
        }

        return [
            'measurement_requirement' => $pick('measurement_requirement', $store->default_measurement_requirement ?? 'shop'),
            'fitting_requirement' => $pick('fitting_requirement', $store->default_fitting_requirement ?? 'optional'),
            'payment_policy' => $policy,
            'payment_policy_percent' => (int) $percent,
        ];
    }

    /**
     * The requirements a specific customer's online order runs under: the resolved hierarchy
     * Trust no longer waives the deposit: every made-to-order job needs MIN_DEPOSIT_PERCENT before production.
     *
     * @return array{measurement_requirement:string,fitting_requirement:string,payment_policy:string,payment_policy_percent:int}
     */
    public static function forCustomer(Store $store, array $chain, int $customerId): array
    {
        return self::resolve($store, $chain);
    }

    /**
     * The payment rule an online order is placed under (2026-11-30): the usual rule (design → service → shop), and for a
     * rush order the rush rule the design or service set (full or a 50% deposit), else the usual one. What this says is
     * what the customer pays when ordering: the customer does not choose it.
     *
     * @param  array<int, CatalogItem|Service|\App\Models\ServicePackage|null>  $chain  most specific first
     * @return array{measurement_requirement:string,fitting_requirement:string,payment_policy:string,payment_policy_percent:int,rush_payment_policy:?string}
     */
    public static function forOrder(Store $store, array $chain, bool $rush): array
    {
        $resolved = self::resolve($store, $chain);
        $rushPolicy = null;
        foreach ($chain as $source) {
            $value = $source?->getAttribute('rush_payment_policy');
            if (in_array($value, self::RUSH_PAYMENT, true)) {
                $rushPolicy = $value;
                break;
            }
        }
        $resolved['rush_payment_policy'] = $rushPolicy;
        if ($rush && $rushPolicy !== null) {
            $resolved['payment_policy'] = $rushPolicy;
            $resolved['payment_policy_percent'] = $rushPolicy === 'full' ? 100 : max(self::MIN_DEPOSIT_PERCENT, min(99, (int) $resolved['payment_policy_percent'] ?: 50));
        }

        return $resolved;
    }

    /** Share of the amount due that must be paid before production. */
    public static function depositFraction(string $policy, int $percent): float
    {
        // 'none' (pay at pick-up) and anything under the minimum are read as the minimum: older settings cannot skip it.
        return $policy === 'full' ? 1.0 : max(self::MIN_DEPOSIT_PERCENT, min(100, $percent)) / 100;
    }
}
