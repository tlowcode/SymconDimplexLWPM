<?php

declare(strict_types=1);

final class WriteGuard
{
    /**
     * @param array<string, mixed> $register
     * @param array<string, float|int|bool> $currentValues
     */
    public static function assertWritable(array $register, float|int|bool $engineeringValue, array $currentValues, bool $writesEnabled): int|bool
    {
        if (!$writesEnabled) {
            throw new RuntimeException('Writes are locked for this heat pump instance.');
        }

        $writeFunction = (int) ($register['writeFunctionCode'] ?? 0);
        if ($writeFunction === 0) {
            throw new RuntimeException('Register ' . $register['ident'] . ' is read-only.');
        }

        if (!empty($register['writeLocked'])) {
            throw new RuntimeException('Register ' . $register['ident'] . ' is locked.');
        }

        if (($register['kind'] ?? 'register') === 'coil') {
            return (bool) $engineeringValue;
        }

        $factor = (float) ($register['factor'] ?? 1);
        $raw = RegisterCodec::removeFactor($engineeringValue, $factor === 0.0 ? 1.0 : $factor);

        if (isset($register['minRaw']) && $raw < (int) $register['minRaw']) {
            throw new RuntimeException('Value for ' . $register['ident'] . ' is below the documented minimum.');
        }
        if (isset($register['maxRaw']) && $raw > (int) $register['maxRaw']) {
            throw new RuntimeException('Value for ' . $register['ident'] . ' is above the documented maximum.');
        }

        if (!empty($register['allowedRaw']) && is_array($register['allowedRaw'])) {
            $allowed = array_map('intval', $register['allowedRaw']);
            if (!in_array($raw, $allowed, true)) {
                throw new RuntimeException('Value for ' . $register['ident'] . ' is not an allowed discrete value.');
            }
        }

        self::assertCrossLimits($register, $raw, $currentValues);

        return $raw;
    }

    /**
     * @param array<string, mixed> $register
     * @param array<string, float|int|bool> $currentValues
     */
    private static function assertCrossLimits(array $register, int $raw, array $currentValues): void
    {
        $ident = (string) $register['ident'];

        if ($ident === 'HotWaterSetpoint') {
            $min = self::numeric($currentValues, 'HotWaterMin');
            $max = self::numeric($currentValues, 'HotWaterMax');
            if ($min !== null && $raw < $min) {
                throw new RuntimeException('Hot water setpoint is below the configured minimum.');
            }
            if ($max !== null && $raw > $max) {
                throw new RuntimeException('Hot water setpoint is above the configured maximum.');
            }
        }

        if ($ident === 'HotWaterMin') {
            $setpoint = self::numeric($currentValues, 'HotWaterSetpoint');
            if ($setpoint !== null && $raw > $setpoint) {
                throw new RuntimeException('Hot water minimum is above the current setpoint.');
            }
        }

        if ($ident === 'HotWaterMax') {
            $setpoint = self::numeric($currentValues, 'HotWaterSetpoint');
            if ($setpoint !== null && $raw < $setpoint) {
                throw new RuntimeException('Hot water maximum is below the current setpoint.');
            }
        }
    }

    /**
     * @param array<string, float|int|bool> $currentValues
     */
    private static function numeric(array $currentValues, string $ident): ?int
    {
        if (!array_key_exists($ident, $currentValues) || is_bool($currentValues[$ident])) {
            return null;
        }

        return (int) round((float) $currentValues[$ident]);
    }
}
