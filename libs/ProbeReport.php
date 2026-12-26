<?php

declare(strict_types=1);

/**
 * Copyable debug lines for the device function-code probe.
 */
final class ProbeReport
{
    public static function line(
        string $ident,
        int $address,
        int $function,
        bool $ok,
        string $raw,
        string $error,
        string $hex,
        bool $unavailable
    ): string {
        $parts = [
            'PROBE',
            'ident=' . $ident,
            'addr=' . $address,
            'fc=' . $function,
            'ok=' . ($ok ? '1' : '0')
        ];

        if ($ok) {
            $parts[] = 'raw=' . $raw;
        } else {
            $parts[] = 'error=' . str_replace(["\r", "\n"], ' ', $error);
        }

        if ($hex !== '') {
            $parts[] = 'hex=' . $hex;
        }

        if ($unavailable) {
            $parts[] = 'unavailable=1';
        }

        return implode(' ', $parts);
    }
}
