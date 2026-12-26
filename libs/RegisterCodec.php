<?php

declare(strict_types=1);

final class RegisterCodec
{
    public static function decodeRegister(string $payload, string $dataType): int
    {
        if (strlen($payload) < 2) {
            throw new InvalidArgumentException('Register payload is shorter than 2 bytes.');
        }

        $unsigned = unpack('n', substr($payload, 0, 2));
        if ($unsigned === false) {
            throw new RuntimeException('Unable to unpack register payload.');
        }

        $value = $unsigned[1];
        if ($dataType === 'int16' && $value >= 0x8000) {
            $value -= 0x10000;
        }

        return $value;
    }

    public static function encodeRegister(int $value, string $dataType): string
    {
        if ($dataType === 'int16') {
            if ($value < -32768 || $value > 32767) {
                throw new InvalidArgumentException('Signed register value is out of range.');
            }
            if ($value < 0) {
                $value += 0x10000;
            }
        } elseif ($value < 0 || $value > 65535) {
            throw new InvalidArgumentException('Unsigned register value is out of range.');
        }

        return pack('n', $value);
    }

    public static function decodeCoil(string $payload): bool
    {
        if ($payload === '') {
            throw new InvalidArgumentException('Coil payload is empty.');
        }

        return (ord($payload[0]) & 0x01) === 0x01;
    }

    public static function encodeCoil(bool $value): string
    {
        return $value ? "\xFF\x00" : "\x00\x00";
    }

    public static function applyFactor(int $raw, float $factor): float|int
    {
        if ($factor === 0.0 || $factor === 1.0) {
            return $raw;
        }

        return round($raw * $factor, 4);
    }

    public static function removeFactor(float|int $engineering, float $factor): int
    {
        if ($factor === 0.0 || $factor === 1.0) {
            return (int) round((float) $engineering);
        }

        return (int) round(((float) $engineering) / $factor);
    }

    public static function decodeResponse(string $response, int $functionCode, string $dataType): int|bool
    {
        if ($response === '') {
            throw new RuntimeException('Empty Modbus response.');
        }

        if ($functionCode === 1 || $functionCode === 2) {
            $byteCount = ord($response[0]);
            if ($byteCount < 1 || strlen($response) < 2) {
                throw new RuntimeException('Invalid coil response.');
            }

            return self::decodeCoil(substr($response, 1, 1));
        }

        if ($functionCode === 3 || $functionCode === 4) {
            $byteCount = ord($response[0]);
            if ($byteCount < 2 || strlen($response) < 3) {
                throw new RuntimeException('Invalid register response.');
            }

            return self::decodeRegister(substr($response, 1, 2), $dataType);
        }

        throw new InvalidArgumentException('Unsupported read function code ' . $functionCode . '.');
    }
}
