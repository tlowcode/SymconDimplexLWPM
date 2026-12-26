<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/bootstrap.php';

class DimplexWPMDevice extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('ProfileId', 'lwpm_rtu_l23_m');
        $this->RegisterPropertyBoolean('WritesEnabled', true);
        $this->RegisterPropertyBoolean('GroupStatus', true);
        $this->RegisterPropertyBoolean('GroupTemperatures', true);
        $this->RegisterPropertyBoolean('GroupOperation', true);
        $this->RegisterPropertyBoolean('GroupHeat', true);
        $this->RegisterPropertyBoolean('GroupHeatSource', false);
        $this->RegisterPropertyBoolean('GroupPower', false);
        $this->RegisterPropertyBoolean('GroupRoom', false);
        $this->RegisterPropertyBoolean('GroupTest', false);
        $this->RegisterPropertyBoolean('Active', true);
    }

    public function GetCompatibleParents(): string
    {
        return json_encode([
            'type' => 'connect',
            'moduleIDs' => [WpmProtocol::MODULE_GATEWAY]
        ], JSON_THROW_ON_ERROR);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        ProfileCatalog::ensureAll();
        $this->syncVariables();
        $this->registerWithGateway();

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetStatus(IS_INACTIVE);
            return;
        }

        if (!$this->HasActiveParent()) {
            $this->SetStatus(201);
            return;
        }

        $this->SetStatus(IS_ACTIVE);
    }

    public function GetConfigurationForm(): string
    {
        $catalog = new RegisterCatalog();
        $options = [];
        foreach ($catalog->listProfiles() as $profile) {
            $options[] = [
                'caption' => (string) $profile['name'],
                'value' => (string) $profile['id']
            ];
        }

        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'ProfileId') {
                $element['options'] = $options;
            }
        }
        unset($element);

        return json_encode($form);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if (!$this->ReadPropertyBoolean('WritesEnabled')) {
            $this->LogMessage('Write rejected because writes are disabled.', KL_WARNING);
            return;
        }

        $result = $this->SendDataToParent(json_encode([
            'DataID' => WpmProtocol::DEVICE_TO_GATEWAY,
            'Command' => 'write',
            'SenderID' => $this->InstanceID,
            'Ident' => $Ident,
            'Value' => $Value,
            'ProfileId' => $this->ReadPropertyString('ProfileId'),
            'Groups' => $this->groupMap(),
            'WritesEnabled' => true
        ]));

        $decoded = json_decode((string) $result, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $message = is_array($decoded) ? (string) ($decoded['error'] ?? 'Write failed.') : 'Write failed.';
            $this->LogMessage($message, KL_ERROR);
            $this->SetStatus(203);
            return;
        }

        $this->SetValue($Ident, $Value);
        $this->SetStatus(IS_ACTIVE);
    }

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || ($data['DataID'] ?? '') !== WpmProtocol::GATEWAY_TO_DEVICE) {
            return '';
        }

        if ((int) ($data['TargetID'] ?? 0) !== $this->InstanceID) {
            return '';
        }

        $command = (string) ($data['Command'] ?? '');
        if ($command === 'requestConfigure') {
            $this->registerWithGateway();
            return '';
        }

        if ($command !== 'values') {
            return '';
        }

        $error = (string) ($data['Error'] ?? '');
        if ($error !== '') {
            $this->SetStatus(202);
            $this->SendDebug('Poll error', $error, 0);
            return '';
        }

        $values = $data['Values'] ?? [];
        if (!is_array($values)) {
            return '';
        }

        foreach ($values as $ident => $value) {
            if ($this->GetIDForIdent((string) $ident) > 0) {
                $this->SetValue((string) $ident, $value);
            }
        }

        $this->updateAggregates($values);
        $this->SetStatus(IS_ACTIVE);

        return '';
    }

    public function Update(): void
    {
        $result = $this->SendDataToParent(json_encode([
            'DataID' => WpmProtocol::DEVICE_TO_GATEWAY,
            'Command' => 'poll',
            'SenderID' => $this->InstanceID,
            'ProfileId' => $this->ReadPropertyString('ProfileId'),
            'Groups' => $this->groupMap(),
            'WritesEnabled' => $this->ReadPropertyBoolean('WritesEnabled')
        ]));

        $decoded = json_decode((string) $result, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $this->SetStatus(202);
            return;
        }

        $values = $decoded['values'] ?? [];
        if (is_array($values)) {
            foreach ($values as $ident => $value) {
                if ($this->GetIDForIdent((string) $ident) > 0) {
                    $this->SetValue((string) $ident, $value);
                }
            }
            $this->updateAggregates($values);
        }

        $this->SetStatus(IS_ACTIVE);
    }

    public function ProbeFunctions(): void
    {
        if (!$this->HasActiveParent()) {
            $this->SendDebug('Probe', 'PROBE error=No WPM gateway parent.', 0);
            $this->SetStatus(201);
            return;
        }

        $profileId = $this->ReadPropertyString('ProfileId');
        $this->SendDebug('Probe', 'PROBE begin profile=' . $profileId . ' writes=none', 0);

        $result = $this->SendDataToParent(json_encode([
            'DataID' => WpmProtocol::DEVICE_TO_GATEWAY,
            'Command' => 'probe',
            'SenderID' => $this->InstanceID,
            'ProfileId' => $profileId,
            'Groups' => $this->groupMap(),
            'WritesEnabled' => false
        ]));

        $decoded = json_decode((string) $result, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $message = is_array($decoded) ? (string) ($decoded['error'] ?? 'Probe failed.') : 'Probe failed.';
            $this->SendDebug('Probe', 'PROBE error=' . $message, 0);
            $this->SetStatus(202);
            return;
        }

        $this->SendDebug(
            'Probe',
            'PROBE gateway writeProtection=' . (!empty($decoded['writeProtection']) ? '1' : '0')
                . ' requestDelayMs=' . (int) ($decoded['requestDelayMs'] ?? 0),
            0
        );

        $lines = $decoded['lines'] ?? [];
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $this->SendDebug('Probe', (string) $line, 0);
            }
        }

        $this->SendDebug('Probe', 'PROBE end profile=' . $profileId, 0);
        $this->SetStatus(IS_ACTIVE);
    }

    private function syncVariables(): void
    {
        $catalog = new RegisterCatalog();
        $profile = $catalog->loadProfile($this->ReadPropertyString('ProfileId'));
        $registers = $catalog->registersForGroups($profile, $this->groupMap());
        $keep = [];
        $position = 10;

        foreach ($registers as $register) {
            if (!empty($register['unavailable'])) {
                continue;
            }

            $ident = (string) $register['ident'];
            $keep[] = $ident;
            $name = $this->Translate((string) $register['name']);
            $profileName = (string) ($register['profile'] ?? '');
            $type = (int) ($register['variableType'] ?? 1);

            if ($type === 0) {
                $this->RegisterVariableBoolean($ident, $name, $profileName, $position);
            } elseif ($type === 2) {
                $this->RegisterVariableFloat($ident, $name, $profileName, $position);
            } else {
                $this->RegisterVariableInteger($ident, $name, $profileName, $position);
            }

            $writable = ((int) ($register['writeFunctionCode'] ?? 0)) !== 0
                && $this->ReadPropertyBoolean('WritesEnabled')
                && empty($register['writeLocked']);
            if ($writable) {
                $this->EnableAction($ident);
            } else {
                $this->DisableAction($ident);
            }
            $position++;
        }

        if ($this->ReadPropertyBoolean('GroupHeat')) {
            foreach ($profile['aggregates'] ?? [] as $aggregate) {
                if (!is_array($aggregate)) {
                    continue;
                }
                $ident = (string) $aggregate['ident'];
                $keep[] = $ident;
                $this->RegisterVariableFloat($ident, $this->Translate((string) $aggregate['name']), (string) $aggregate['profile'], $position);
                $this->DisableAction($ident);
                $position++;
            }
        }

        foreach ($this->GetRegisteredVariables() as $ident) {
            if (!in_array($ident, $keep, true)) {
                $this->UnregisterVariable($ident);
            }
        }
    }

    /**
     * IPSModuleStrict does not expose a public list helper in all versions.
     * Collect idents from the object tree of this instance.
     *
     * @return list<string>
     */
    private function GetRegisteredVariables(): array
    {
        $idents = [];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childId) {
            $object = IPS_GetObject($childId);
            if (($object['ObjectType'] ?? -1) === 2 && ($object['ObjectIdent'] ?? '') !== '') {
                $idents[] = (string) $object['ObjectIdent'];
            }
        }

        return $idents;
    }

    private function registerWithGateway(): void
    {
        if (!$this->HasActiveParent()) {
            return;
        }

        $this->SendDataToParent(json_encode([
            'DataID' => WpmProtocol::DEVICE_TO_GATEWAY,
            'Command' => 'configure',
            'SenderID' => $this->InstanceID,
            'ProfileId' => $this->ReadPropertyString('ProfileId'),
            'Groups' => $this->groupMap(),
            'WritesEnabled' => $this->ReadPropertyBoolean('WritesEnabled')
        ]));
    }

    /**
     * @return array<string, bool>
     */
    private function groupMap(): array
    {
        return [
            'status' => $this->ReadPropertyBoolean('GroupStatus'),
            'temperatures' => $this->ReadPropertyBoolean('GroupTemperatures'),
            'operation' => $this->ReadPropertyBoolean('GroupOperation'),
            'heat' => $this->ReadPropertyBoolean('GroupHeat'),
            'heatsource' => $this->ReadPropertyBoolean('GroupHeatSource'),
            'power' => $this->ReadPropertyBoolean('GroupPower'),
            'room' => $this->ReadPropertyBoolean('GroupRoom'),
            'test' => $this->ReadPropertyBoolean('GroupTest')
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function updateAggregates(array $values): void
    {
        if (!$this->ReadPropertyBoolean('GroupHeat')) {
            return;
        }

        if (isset($values['HeatHeating14'], $values['HeatHeating58'], $values['HeatHeating912'])
            && $this->GetIDForIdent('HeatHeatingTotal') > 0) {
            $this->SetValue('HeatHeatingTotal', HeatQuantity::combine(
                (int) $values['HeatHeating14'],
                (int) $values['HeatHeating58'],
                (int) $values['HeatHeating912']
            ));
        }

        if (isset($values['HeatHotWater14'], $values['HeatHotWater58'], $values['HeatHotWater912'])
            && $this->GetIDForIdent('HeatHotWaterTotal') > 0) {
            $this->SetValue('HeatHotWaterTotal', HeatQuantity::combine(
                (int) $values['HeatHotWater14'],
                (int) $values['HeatHotWater58'],
                (int) $values['HeatHotWater912']
            ));
        }
    }
}
