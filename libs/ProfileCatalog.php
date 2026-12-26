<?php

declare(strict_types=1);

final class ProfileCatalog
{
    /**
     * Create or update a module-owned variable profile.
     *
     * @param array<string, mixed> $definition
     */
    public static function ensureProfile(string $name, array $definition): void
    {
        if (!function_exists('IPS_VariableProfileExists')) {
            return;
        }

        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, (int) $definition['type']);
        }

        IPS_SetVariableProfileIcon($name, (string) ($definition['icon'] ?? ''));
        IPS_SetVariableProfileText($name, (string) ($definition['prefix'] ?? ''), (string) ($definition['suffix'] ?? ''));
        IPS_SetVariableProfileDigits($name, (int) ($definition['digits'] ?? 0));

        $min = $definition['min'] ?? null;
        $max = $definition['max'] ?? null;
        $step = $definition['step'] ?? null;
        if ($min !== null && $max !== null && $step !== null && (float) $step > 0) {
            IPS_SetVariableProfileValues($name, $min, $max, $step);
        }

        if (!empty($definition['associations']) && is_array($definition['associations'])) {
            foreach ($definition['associations'] as $association) {
                if (!is_array($association)) {
                    continue;
                }
                IPS_SetVariableProfileAssociation(
                    $name,
                    $association['value'],
                    (string) $association['name'],
                    (string) ($association['icon'] ?? ''),
                    (int) ($association['color'] ?? -1)
                );
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        $path = __DIR__ . '/data/variable_profiles.json';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read variable_profiles.json.');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('variable_profiles.json is invalid.');
        }

        return $decoded;
    }

    public static function ensureAll(): void
    {
        foreach (self::definitions() as $name => $definition) {
            if (is_array($definition)) {
                self::ensureProfile((string) $name, $definition);
            }
        }
    }
}
