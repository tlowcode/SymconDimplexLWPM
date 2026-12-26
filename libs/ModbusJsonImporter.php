<?php

declare(strict_types=1);

final class ModbusJsonImporter
{
    /**
     * Symcon Modbus device template data types used by the uploaded export.
     */
    private const DATA_TYPES = [
        0 => 'bool',
        2 => 'uint16',
        5 => 'int16'
    ];

    /**
     * @return array<string, mixed>
     */
    public function importFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('modbus.json was not found: ' . $path);
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read modbus.json.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('modbus.json is not valid JSON.');
        }

        return $this->importArray($decoded);
    }

    /**
     * @param array<string, mixed> $export
     * @return array<string, mixed>
     */
    public function importArray(array $export): array
    {
        $addresses = [];
        foreach ($export['Addresses'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $addresses[] = $this->normalizeAddress($row);
        }

        $virtual = [];
        foreach ($export['VirtualAddresses'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $virtual[] = [
                'name' => (string) ($row['Name'] ?? ''),
                'profile' => (string) ($row['Profile'] ?? ''),
                'active' => (bool) ($row['Active'] ?? false),
                'readAction' => (string) ($row['ReadAction'] ?? ''),
                'variableType' => (int) ($row['VariableType'] ?? 1)
            ];
        }

        return [
            'intervalMs' => (int) (($export['Requests']['Interval'] ?? 0)),
            'byteOrder' => (int) ($export['ByteOrder'] ?? 0),
            'addresses' => $addresses,
            'virtualAddresses' => $virtual,
            'profiles' => $export['Profiles'] ?? []
        ];
    }

    /**
     * Compare an imported export with a catalog profile.
     *
     * @param array<string, mixed> $imported
     * @param array<string, mixed> $profile
     * @return list<array<string, mixed>>
     */
    public function compareWithProfile(array $imported, array $profile): array
    {
        $byName = [];
        foreach ($profile['registers'] ?? [] as $register) {
            if (!is_array($register)) {
                continue;
            }
            $byName[(string) ($register['exportName'] ?? $register['name'] ?? '')] = $register;
        }

        $report = [];
        foreach ($imported['addresses'] ?? [] as $row) {
            $name = (string) $row['name'];
            $catalog = $byName[$name] ?? null;
            $entry = [
                'name' => $name,
                'exportAddress' => $row['readAddress'],
                'exportReadFunction' => $row['readFunctionCode'],
                'exportWriteFunction' => $row['writeFunctionCode'],
                'matched' => $catalog !== null,
                'catalogAddress' => $catalog['readAddress'] ?? null,
                'confirmed' => $catalog['confirmed'] ?? false,
                'notes' => []
            ];

            if ($catalog === null) {
                $entry['notes'][] = 'No catalog register uses this export name.';
            } else {
                if ((int) $catalog['readAddress'] !== (int) $row['readAddress']) {
                    $entry['notes'][] = 'Catalog address differs from the export.';
                }
                if ((int) $catalog['readFunctionCode'] !== (int) $row['readFunctionCode']) {
                    $entry['notes'][] = 'Catalog read function differs from the export.';
                }
            }

            $report[] = $entry;
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeAddress(array $row): array
    {
        $dataTypeCode = (int) ($row['DataType'] ?? 2);

        return [
            'active' => (bool) ($row['Active'] ?? false),
            'name' => (string) ($row['Name'] ?? ''),
            'ident' => (string) ($row['Ident'] ?? ''),
            'profile' => (string) ($row['Profile'] ?? ''),
            'dataType' => self::DATA_TYPES[$dataTypeCode] ?? 'uint16',
            'dataTypeCode' => $dataTypeCode,
            'factor' => (float) ($row['Factor'] ?? 0),
            'readAddress' => (int) ($row['ReadAddress'] ?? 0),
            'readFunctionCode' => (int) ($row['ReadFunctionCode'] ?? 0),
            'writeAddress' => (int) ($row['WriteAddress'] ?? 0),
            'writeFunctionCode' => (int) ($row['WriteFunctionCode'] ?? 0)
        ];
    }
}
