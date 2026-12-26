<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/bootstrap.php';

class DimplexWPMConfigurator extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('ProfileId', 'lwpm_rtu_l23_m');
        $this->RegisterPropertyString('Transport', 'rtu');
    }

    public function GetCompatibleParents(): string
    {
        return '{}';
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetStatus(IS_ACTIVE);
    }

    public function GetConfigurationForm(): string
    {
        $catalog = new RegisterCatalog();
        $profileId = $this->ReadPropertyString('ProfileId');
        try {
            $profile = $catalog->loadProfile($profileId);
        } catch (Throwable $exception) {
            $profile = $catalog->loadProfile('lwpm_rtu_l23_m');
        }

        $defaults = $catalog->defaultGroups($profile);
        $values = [];
        $gateways = IPS_GetInstanceListByModuleID(WpmProtocol::MODULE_GATEWAY);
        foreach ($gateways as $gatewayId) {
            $values[] = [
                'name' => IPS_GetName($gatewayId),
                'address' => IPS_GetProperty($gatewayId, 'Transport'),
                'instanceID' => $gatewayId,
                'profile' => IPS_GetProperty($gatewayId, 'ProfileId')
            ];
        }

        $devices = IPS_GetInstanceListByModuleID(WpmProtocol::MODULE_DEVICE);
        foreach ($devices as $deviceId) {
            $values[] = [
                'name' => IPS_GetName($deviceId),
                'address' => IPS_GetProperty($deviceId, 'ProfileId'),
                'instanceID' => $deviceId,
                'profile' => IPS_GetProperty($deviceId, 'ProfileId')
            ];
        }

        $profileOptions = [];
        foreach ($catalog->listProfiles() as $item) {
            $profileOptions[] = [
                'caption' => (string) $item['name'],
                'value' => (string) $item['id']
            ];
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
                    'type' => 'Select',
                    'name' => 'ProfileId',
                    'caption' => 'WPM variant / firmware profile',
                    'options' => $profileOptions
                ],
                [
                    'type' => 'Label',
                    'caption' => 'Optional register groups stay disabled until they are enabled on the device instance.'
                ],
                [
                    'type' => 'Configurator',
                    'name' => 'Instances',
                    'caption' => 'Existing Dimplex instances',
                    'rowCount' => 8,
                    'add' => false,
                    'delete' => false,
                    'columns' => [
                        ['caption' => 'Profile', 'name' => 'profile', 'width' => '220px']
                    ],
                    'values' => $values
                ]
            ],
            'actions' => [
                [
                    'type' => 'Label',
                    'caption' => 'Create a gateway below a Modbus Gateway, then create a device below that gateway.'
                ],
                [
                    'type' => 'Button',
                    'caption' => 'Create gateway instance',
                    'onClick' => 'DWC_CreateGateway($id);'
                ],
                [
                    'type' => 'Button',
                    'caption' => 'Create device instance',
                    'onClick' => 'DWC_CreateDevice($id);'
                ],
                [
                    'type' => 'Label',
                    'name' => 'GroupHint',
                    'caption' => 'Default groups for the selected profile: ' . $this->groupSummary($defaults)
                ]
            ],
            'status' => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Configurator ready'],
                ['code' => 104, 'icon' => 'inactive', 'caption' => 'Configurator inactive']
            ]
        ]);
    }

    public function CreateGateway(): int
    {
        $id = $this->createdInstanceId(IPS_CreateInstance(WpmProtocol::MODULE_GATEWAY));
        if ($id === 0) {
            $this->LogMessage('Gateway instance could not be created.', KL_ERROR);
            return 0;
        }

        IPS_SetName($id, 'Dimplex WPM Gateway');
        IPS_SetProperty($id, 'Transport', $this->ReadPropertyString('Transport'));
        IPS_SetProperty($id, 'ProfileId', $this->ReadPropertyString('ProfileId'));
        $this->applyCreatedInstance($id);
        $this->UpdateFormField('Instances', 'values', json_encode([]));
        $this->ReloadForm();

        return $id;
    }

    public function CreateDevice(): int
    {
        $id = $this->createdInstanceId(IPS_CreateInstance(WpmProtocol::MODULE_DEVICE));
        if ($id === 0) {
            $this->LogMessage('Device instance could not be created.', KL_ERROR);
            return 0;
        }

        IPS_SetName($id, 'Dimplex WPM Device');
        IPS_SetProperty($id, 'ProfileId', $this->ReadPropertyString('ProfileId'));

        $catalog = new RegisterCatalog();
        $profile = $catalog->loadProfile($this->ReadPropertyString('ProfileId'));
        $defaults = $catalog->defaultGroups($profile);
        $map = [
            'status' => 'GroupStatus',
            'temperatures' => 'GroupTemperatures',
            'operation' => 'GroupOperation',
            'heat' => 'GroupHeat',
            'heatsource' => 'GroupHeatSource',
            'power' => 'GroupPower',
            'room' => 'GroupRoom',
            'test' => 'GroupTest'
        ];
        foreach ($map as $group => $property) {
            IPS_SetProperty($id, $property, (bool) ($defaults[$group] ?? false));
        }

        $this->applyCreatedInstance($id);
        $this->ReloadForm();

        return $id;
    }

    private function createdInstanceId(mixed $id): int
    {
        if (!is_int($id) || $id <= 0 || !IPS_InstanceExists($id)) {
            return 0;
        }

        return $id;
    }

    private function applyCreatedInstance(int $id): void
    {
        try {
            IPS_ApplyChanges($id);
        } catch (Throwable $exception) {
            $this->LogMessage('Instance #' . $id . ' was created, but applying changes failed: ' . $exception->getMessage(), KL_ERROR);
        }
    }

    /**
     * @param array<string, bool> $defaults
     */
    private function groupSummary(array $defaults): string
    {
        $parts = [];
        foreach ($defaults as $group => $enabled) {
            $parts[] = $group . '=' . ($enabled ? 'on' : 'off');
        }

        return implode(', ', $parts);
    }
}
