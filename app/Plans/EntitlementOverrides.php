<?php

namespace App\Plans;

/**
 * Rules for per-account feature overrides (`tenant_feature_overrides`).
 *
 * An override exists to change ONE entitlement for ONE account without editing
 * the shared plan (which would change it for every customer on that plan).
 * Support uses it both to RAISE a cap / comp a feature and, occasionally, to
 * clamp one account to a lower cap on a finite plan.
 *
 * Two guarantees keep an override from silently contradicting the plan it sits
 * on top of — the systemic fix for the "stale override" class (2027-01):
 *
 *  1. An `unlimited` plan entitlement is genuinely unlimited. No finite
 *     per-account exception may cap it — that is never a legitimate state, only
 *     a leftover. Such an override is ignored when reading (PlanEngine) and
 *     rejected when written (admin API).
 *
 *  2. An override is an *exception tied to the plan it was created against*.
 *     When the account moves to a different plan, any override that would grant
 *     LESS than the new plan is retired ({@see EntitlementReconciler}), so a cap
 *     written on a lower plan (e.g. `exams_limit = 200` on Professional) never
 *     survives an upgrade to a plan granting more (`unlimited`).
 */
final class EntitlementOverrides
{
    /**
     * An `unlimited` plan entitlement capped by a finite per-account override.
     *
     * "Unlimited must be genuinely unlimited": a finite value on top of an
     * `unlimited` plan value can never be a valid exception.
     */
    public static function violatesUnlimited(?string $planValue, string $overrideValue): bool
    {
        if ($planValue === null || strtolower(trim($planValue)) !== 'unlimited') {
            return false;
        }

        return strtolower(trim($overrideValue)) !== 'unlimited';
    }

    /**
     * True when applying $overrideValue on top of $planValue would grant LESS
     * than the plan — such an override is stale once the plan has moved on.
     *
     * A missing plan value (null) never reduces: the key is unset on the plan,
     * so the override is the only grant (a comp) and is kept.
     */
    public static function reduces(?string $planValue, string $overrideValue): bool
    {
        if ($planValue === null) {
            return false;
        }

        $plan = strtolower(trim($planValue));
        $value = strtolower(trim($overrideValue));

        // The plan grants "unlimited": nothing finite can improve on it, and a
        // finite override would reduce it. Only "unlimited" itself is equal.
        if ($plan === 'unlimited') {
            return $value !== 'unlimited';
        }

        // Booleans: an override may turn a gate ON (comp) but never OFF.
        if (self::isBoolean($plan) || self::isBoolean($value)) {
            $planBool = filter_var($planValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $valueBool = filter_var($overrideValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            return $planBool === true && $valueBool === false;
        }

        // A finite override of a finite plan value reduces only when smaller.
        if ($value === 'unlimited') {
            return false;
        }

        if (is_numeric($planValue) && is_numeric($overrideValue)) {
            return (float) $overrideValue < (float) $planValue;
        }

        // Select / free-form values have no ordering — never treat as a
        // reduction, so interchangeable per-account choices survive.
        return false;
    }

    /**
     * Merge the overrides that may apply at read time over the plan's own
     * features. Only the `unlimited` guarantee is enforced here (the general
     * stale-exception rule is applied when the plan changes, in the
     * reconciler), so an intentional same-plan clamp is still honoured.
     *
     * @param  array<string, string>  $planFeatures
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    public static function apply(array $planFeatures, array $overrides): array
    {
        $effective = $planFeatures;

        foreach ($overrides as $key => $value) {
            if (self::violatesUnlimited($planFeatures[$key] ?? null, (string) $value)) {
                continue;
            }

            $effective[$key] = (string) $value;
        }

        return $effective;
    }

    private static function isBoolean(string $value): bool
    {
        return in_array($value, ['true', 'false', '1', '0'], true);
    }
}
