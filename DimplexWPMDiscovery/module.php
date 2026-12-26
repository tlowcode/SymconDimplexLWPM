<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/bootstrap.php';

class DimplexWPMDiscovery extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Transport', 'rtu');
        $this->RegisterPropertyString('ProfileId', 'lwpm_rtu_l23_m');
        $this->RegisterPropertyInteger('FirstSlaveId', 1);
        $this->RegisterPropertyInteger('LastSlaveId', 16);
        $this->RegisterPropertyString('NetworkCidr', '192.168.1.0/24');
        $this->RegisterPropertyInteger('TcpPort', 502);
        $this->RegisterPropertyBoolean('EnableNetworkScan', false);

        $this->SetBuffer('Devices', json_encode([]));
        $this->SetBuffer('SearchActive', json_encode(false));
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $parentId = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        $this->SetStatus($parentId > 0 && IPS_InstanceExists($parentId) ? IS_ACTIVE : 201);
    }

    public function GetConfigurationForm(): string
    {
        $devices = json_decode($this->GetBuffer('Devices'), true);
        if (!is_array($devices)) {
            $devices = [];
        }

        if (!json_decode($this->GetBuffer('SearchActive'))) {
            $this->SetBuffer('SearchActive', json_encode(true));
            $this->RegisterOnceTimer('ScanTimer', 'DWDISC_Scan($_IPS[\'TARGET\']);');
        }

        return json_encode([
            'elements' => [
                [
                    'type' => 'Select',
                    'name' => 'Transport',
                    'caption' => 'Transport',
                    'options' => [
                        ['caption' => 'LWPM Modbus RTU', 'value' => 'rtu'],
                        ['caption' => 'NWPM Modbus TCP', 'value' => 'tcp']
                    ]
                ],
                [
                    'type' => 'NumberSpinner',
                    'name' => 'FirstSlaveId',
                    'caption' => 'First slave ID',
                    'minimum' => 1,
                    'maximum' => 207
                ],
                [
                    'type' => 'NumberSpinner',
                    'name' => 'LastSlaveId',
                    'caption' => 'Last slave ID',
                    'minimum' => 1,
                    'maximum' => 207
                ],
                [
                    'type' => 'CheckBox',
                    'name' => 'EnableNetworkScan',
                    'caption' => 'Scan local network for Modbus TCP port 502'
                ],
                [
                    'type' => 'ValidationTextBox',
                    'name' => 'NetworkCidr',
                    'caption' => 'Network CIDR'
                ],
                [
                    'type' => 'NumberSpinner',
                    'name' => 'TcpPort',
                    'caption' => 'Modbus TCP port',
                    'minimum' => 1,
                    'maximum' => 65535
                ],
                [
                    'type' => 'Label',
                    'caption' => 'Discovery is prepared for bus and network detection. A positive probe reads the status register and still needs confirmation on the real heat pump.'
                ]
            ],
            'actions' => [
                [
                    'type' => 'ProgressBar',
                    'name' => 'searchingInfo',
                    'caption' => 'Discovery is scanning for Dimplex WPM devices...',
                    'indeterminate' => true,
                    'visible' => count($devices) === 0
                ],
                [
                    'type' => 'Configurator',
                    'name' => 'devices',
                    'caption' => 'Discovered devices',
                    'discoveryInterval' => 120,
                    'rowCount' => 10,
                    'values' => $devices
                ],
                [
                    'type' => 'Button',
                    'caption' => 'Scan now',
                    'onClick' => 'DWDISC_Scan($id);'
                ]
            ],
            'status' => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Discovery ready'],
                ['code' => 201, 'icon' => 'error', 'caption' => 'No gateway parent'],
                ['code' => 202, 'icon' => 'error', 'caption' => 'Scan failed']
            ]
        ]);
    }

    public function ReceiveData(string $JSONString): string
    {
        return '';
    }

    public function Scan(): void
    {
        $found = [];

        try {
            if ($this->ReadPropertyString('Transport') === 'tcp' && $this->ReadPropertyBoolean('EnableNetworkScan')) {
                $found = array_merge($found, $this->scanNetwork());
            }

            $found = array_merge($found, $this->scanBus());
            $this->SetStatus(IS_ACTIVE);
        } catch (Throwable $exception) {
            $this->SetStatus(202);
            $this->SendDebug('Scan', $exception->getMessage(), 0);
        }

        $this->SetBuffer('Devices', json_encode($found));
        $this->SetBuffer('SearchActive', json_encode(false));
        $this->UpdateFormField('devices', 'values', json_encode($found));
        $this->UpdateFormField('searchingInfo', 'visible', false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scanBus(): array
    {
        $found = [];
        if (!$this->HasActiveParent()) {
            return $found;
        }

        $catalog = new RegisterCatalog();
        $profile = $catalog->loadProfile($this->ReadPropertyString('ProfileId'));
        $status = $catalog->findByIdent($profile, 'Status');
        if ($status === null) {
            return $found;
        }

        $result = $this->SendDataToParent(json_encode([
            'DataID' => WpmProtocol::DEVICE_TO_GATEWAY,
            'Command' => 'read',
            'SenderID' => $this->InstanceID,
            'Ident' => 'Status',
            'ProfileId' => $this->ReadPropertyString('ProfileId'),
            'Groups' => ['status' => true],
            'WritesEnabled' => false
        ]));
        $decoded = json_decode((string) $result, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $this->SendDebug('Scan', 'Status register did not answer on the configured Modbus device ID.', 0);
            return $found;
        }

        $found[] = [
            'name' => 'Dimplex WPM',
            'address' => 'status=' . (string) $decoded['value'],
            'instanceID' => $this->findExistingDevice(),
            'create' => [
                'moduleID' => WpmProtocol::MODULE_DEVICE,
                'configuration' => [
                    'ProfileId' => $this->ReadPropertyString('ProfileId')
                ]
            ]
        ];

        $this->SendDebug(
            'Scan',
            'Slave ID range ' . $this->ReadPropertyInteger('FirstSlaveId') . '-' . $this->ReadPropertyInteger('LastSlaveId') . ' is prepared. The official Modbus Gateway owns the active device ID, so discovery probes the currently configured slave.',
            0
        );

        return $found;
    }

    /**
     * Network scan only checks whether TCP port 502 accepts a connection.
     * It does not invent a Modbus identity.
     *
     * @return list<array<string, mixed>>
     */
    private function scanNetwork(): array
    {
        $found = [];
        $cidr = $this->ReadPropertyString('NetworkCidr');
        $port = $this->ReadPropertyInteger('TcpPort');
        foreach ($this->hostsFromCidr($cidr) as $host) {
            $socket = @fsockopen($host, $port, $errno, $errstr, 0.15);
            if ($socket === false) {
                continue;
            }
            fclose($socket);
            $found[] = [
                'name' => 'Modbus TCP host ' . $host,
                'address' => $host . ':' . $port,
                'instanceID' => 0,
                'create' => [
                    'moduleID' => WpmProtocol::MODULE_GATEWAY,
                    'configuration' => [
                        'Transport' => 'tcp',
                        'ProfileId' => 'nwpm_tcp_jlm'
                    ]
                ]
            ];
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function hostsFromCidr(string $cidr): array
    {
        if (!preg_match('/^(\d+\.\d+\.\d+\.\d+)\/(\d+)$/', $cidr, $matches)) {
            return [];
        }

        $prefix = (int) $matches[2];
        if ($prefix < 24 || $prefix > 30) {
            return [];
        }

        $base = ip2long($matches[1]);
        if ($base === false) {
            return [];
        }

        $mask = -1 << (32 - $prefix);
        $network = $base & $mask;
        $broadcast = $network | (~$mask & 0xFFFFFFFF);
        $hosts = [];
        for ($ip = $network + 1; $ip < $broadcast; $ip++) {
            $hosts[] = long2ip($ip);
        }

        return $hosts;
    }

    private function findExistingDevice(): int
    {
        $parentId = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        foreach (IPS_GetInstanceListByModuleID(WpmProtocol::MODULE_DEVICE) as $deviceId) {
            $connection = (int) (IPS_GetInstance($deviceId)['ConnectionID'] ?? 0);
            if ($connection === $parentId) {
                return $deviceId;
            }
        }

        return 0;
    }

    private function HasActiveParent(): bool
    {
        $instance = IPS_GetInstance($this->InstanceID);
        $parentId = (int) ($instance['ConnectionID'] ?? 0);
        return $parentId > 0 && IPS_InstanceExists($parentId);
    }
}
