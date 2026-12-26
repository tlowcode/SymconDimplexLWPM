<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/bootstrap.php';

class DimplexWPMGateway extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Transport', 'rtu');
        $this->RegisterPropertyString('ProfileId', 'lwpm_rtu_l23_m');
        $this->RegisterPropertyInteger('PollIntervalMs', 10000);
        $this->RegisterPropertyInteger('RequestDelayMs', 50);
        $this->RegisterPropertyInteger('CacheTtlMs', 5000);
        $this->RegisterPropertyBoolean('WriteProtection', false);
        $this->RegisterPropertyBoolean('Active', true);

        $this->RegisterTimer('PollTimer', 0, 'DWG_Poll($_IPS[\'TARGET\']);');
        $this->SetBuffer('Cache', json_encode(new stdClass()));
        $this->SetBuffer('LastRequestMs', '0');
        $this->SetBuffer('ChildConfig', json_encode(new stdClass()));
    }

    public function GetCompatibleParents(): string
    {
        return json_encode([
            'type' => 'require',
            'moduleIDs' => [WpmProtocol::MODBUS_GATEWAY_MODULE]
        ], JSON_THROW_ON_ERROR);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $interval = $this->ReadPropertyInteger('PollIntervalMs');
        if ($interval < 1000) {
            $interval = 1000;
        }

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetTimerInterval('PollTimer', 0);
            $this->SetStatus(IS_INACTIVE);
            return;
        }

        if (!$this->hasModbusParent()) {
            $this->SetTimerInterval('PollTimer', 0);
            $this->SetStatus(201);
            return;
        }

        $this->SetTimerInterval('PollTimer', $interval);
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

    public function ForwardData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || ($data['DataID'] ?? '') !== WpmProtocol::DEVICE_TO_GATEWAY) {
            return json_encode(['ok' => false, 'error' => 'Unsupported data packet.']);
        }

        $command = (string) ($data['Command'] ?? '');
        try {
            return match ($command) {
                'configure' => $this->handleConfigure($data),
                'read' => $this->handleRead($data),
                'write' => $this->handleWrite($data),
                'poll' => $this->handlePollRequest($data),
                'probe' => $this->handleProbe($data),
                default => json_encode(['ok' => false, 'error' => 'Unknown command.']),
            };
        } catch (Throwable $exception) {
            $this->SetStatus(202);
            $this->SendDebug('ForwardData', $exception->getMessage(), 0);
            return json_encode(['ok' => false, 'error' => $exception->getMessage()]);
        }
    }

    public function ReceiveData(string $JSONString): string
    {
        $this->SendDebug('ReceiveData', 'Gateway does not consume unsolicited parent frames.', 0);
        return '';
    }

    public function Poll(): void
    {
        if (!$this->ReadPropertyBoolean('Active') || !$this->hasModbusParent()) {
            return;
        }

        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childId) {
            $instance = IPS_GetInstance($childId);
            if (($instance['ModuleInfo']['ModuleID'] ?? '') !== WpmProtocol::MODULE_DEVICE) {
                continue;
            }

            $config = $this->childConfig($childId);
            if ($config === null) {
                $this->SendDataToChildren(json_encode([
                    'DataID' => WpmProtocol::GATEWAY_TO_DEVICE,
                    'Command' => 'requestConfigure',
                    'TargetID' => $childId
                ]));
                continue;
            }

            try {
                $values = $this->pollChild($childId, $config);
                $this->SendDataToChildren(json_encode([
                    'DataID' => WpmProtocol::GATEWAY_TO_DEVICE,
                    'Command' => 'values',
                    'TargetID' => $childId,
                    'Values' => $values,
                    'Error' => ''
                ]));
                $this->SetStatus(IS_ACTIVE);
            } catch (Throwable $exception) {
                $this->SetStatus(202);
                $this->SendDataToChildren(json_encode([
                    'DataID' => WpmProtocol::GATEWAY_TO_DEVICE,
                    'Command' => 'values',
                    'TargetID' => $childId,
                    'Values' => new stdClass(),
                    'Error' => $exception->getMessage()
                ]));
            }
        }
    }

    public function ClearCache(): void
    {
        $this->SetBuffer('Cache', json_encode(new stdClass()));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleConfigure(array $data): string
    {
        $childId = (int) ($data['SenderID'] ?? 0);
        $all = $this->allChildConfig();
        $all[(string) $childId] = [
            'profileId' => (string) ($data['ProfileId'] ?? $this->ReadPropertyString('ProfileId')),
            'groups' => $data['Groups'] ?? [],
            'writesEnabled' => (bool) ($data['WritesEnabled'] ?? false)
        ];
        $this->SetBuffer('ChildConfig', json_encode($all));

        return json_encode(['ok' => true]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleRead(array $data): string
    {
        $ident = (string) ($data['Ident'] ?? '');
        $childId = (int) ($data['SenderID'] ?? 0);
        $config = $this->requireChildConfig($childId, $data);
        $register = $this->registerFor($config, $ident);
        $value = $this->readRegister($childId, $register, false);

        return json_encode(['ok' => true, 'ident' => $ident, 'value' => $value]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handleWrite(array $data): string
    {
        if ($this->ReadPropertyBoolean('WriteProtection')) {
            throw new RuntimeException('Gateway write protection is enabled.');
        }

        $childId = (int) ($data['SenderID'] ?? 0);
        $config = $this->requireChildConfig($childId, $data);
        $ident = (string) ($data['Ident'] ?? '');
        $register = $this->registerFor($config, $ident);
        $current = $this->cachedValues($childId);
        $raw = WriteGuard::assertWritable(
            $register,
            $data['Value'],
            $current,
            (bool) ($config['writesEnabled'] ?? false)
        );

        $this->writeRegister($register, $raw);
        $this->storeCache($childId, $ident, $data['Value']);

        return json_encode(['ok' => true, 'ident' => $ident, 'raw' => $raw]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function handlePollRequest(array $data): string
    {
        $childId = (int) ($data['SenderID'] ?? 0);
        $config = $this->requireChildConfig($childId, $data);
        $values = $this->pollChild($childId, $config);

        return json_encode(['ok' => true, 'values' => $values]);
    }

    /**
     * Read every profile point with FC 1, FC 3 and FC 4. Never writes.
     *
     * @param array<string, mixed> $data
     */
    private function handleProbe(array $data): string
    {
        if (!$this->hasModbusParent()) {
            throw new RuntimeException('No Modbus Gateway parent.');
        }

        $profileId = (string) ($data['ProfileId'] ?? $this->ReadPropertyString('ProfileId'));
        $catalog = new RegisterCatalog();
        $profile = $catalog->loadProfile($profileId);
        $lines = [];

        foreach ($profile['registers'] ?? [] as $register) {
            if (!is_array($register) || ($register['ident'] ?? '') === '') {
                continue;
            }

            $ident = (string) $register['ident'];
            $address = (int) ($register['readAddress'] ?? 0);
            $unavailable = !empty($register['unavailable']);

            foreach ([1, 3, 4] as $function) {
                $lines[] = $this->probeOne($ident, $address, $function, (string) ($register['dataType'] ?? 'uint16'), $unavailable);
            }
        }

        return json_encode([
            'ok' => true,
            'profileId' => $profileId,
            'writeProtection' => $this->ReadPropertyBoolean('WriteProtection'),
            'requestDelayMs' => $this->ReadPropertyInteger('RequestDelayMs'),
            'lines' => $lines
        ]);
    }

    private function probeOne(string $ident, int $address, int $function, string $dataType, bool $unavailable): string
    {
        $hex = '';
        try {
            $response = $this->modbusRequest($function, $address, 1, '');
            $hex = strtoupper(bin2hex($response));
            $raw = RegisterCodec::decodeResponse($response, $function, $dataType);
            $rawText = is_bool($raw) ? ($raw ? '1' : '0') : (string) $raw;

            return ProbeReport::line($ident, $address, $function, true, $rawText, '', $hex, $unavailable);
        } catch (Throwable $exception) {
            return ProbeReport::line($ident, $address, $function, false, '', $exception->getMessage(), $hex, $unavailable);
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, float|int|bool>
     */
    private function pollChild(int $childId, array $config): array
    {
        $catalog = new RegisterCatalog();
        $profile = $catalog->loadProfile((string) $config['profileId']);
        $groups = is_array($config['groups'] ?? null) ? $config['groups'] : $catalog->defaultGroups($profile);
        $values = [];

        foreach ($catalog->registersForGroups($profile, $groups) as $register) {
            if (!empty($register['unavailable'])) {
                continue;
            }
            $ident = (string) $register['ident'];
            $values[$ident] = $this->readRegister($childId, $register, true);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $register
     */
    private function readRegister(int $childId, array $register, bool $useCache): float|int|bool
    {
        $ident = (string) $register['ident'];
        if ($useCache) {
            $cached = $this->cachedEntry($childId, $ident);
            if ($cached !== null) {
                return $cached;
            }
        }

        $function = (int) $register['readFunctionCode'];

        $response = $this->modbusRequest($function, (int) $register['readAddress'], 1, '');
        $raw = RegisterCodec::decodeResponse($response, $function, (string) $register['dataType']);
        if (is_bool($raw)) {
            $this->storeCache($childId, $ident, $raw);
            return $raw;
        }

        $factor = (float) ($register['factor'] ?? 1);
        $value = RegisterCodec::applyFactor($raw, $factor === 0.0 ? 1.0 : $factor);
        $this->storeCache($childId, $ident, $value);

        return $value;
    }

    /**
     * @param array<string, mixed> $register
     */
    private function writeRegister(array $register, int|bool $raw): void
    {
        $function = (int) $register['writeFunctionCode'];
        $address = (int) $register['writeAddress'];
        if ($function === 5) {
            $payload = RegisterCodec::encodeCoil((bool) $raw);
            $this->modbusRequest(5, $address, 0, $payload);
            return;
        }
        if ($function === 6) {
            $payload = RegisterCodec::encodeRegister((int) $raw, (string) $register['dataType']);
            $this->modbusRequest(6, $address, 1, $payload);
            return;
        }

        throw new RuntimeException('Unsupported write function code.');
    }

    private function modbusRequest(int $function, int $address, int $quantity, string $payload): string
    {
        $this->respectRateLimit();

        $request = [
            'DataID' => WpmProtocol::MODBUS_REQUEST,
            'Function' => $function,
            'Address' => $address,
            'Quantity' => $quantity,
            'Data' => $payload === '' ? '' : bin2hex($payload)
        ];
        $this->SendDebug('Modbus TX', 'FC ' . $function . ' addr ' . $address . ' qty ' . $quantity, 0);

        $response = $this->SendDataToParent(json_encode($request));
        $this->SetBuffer('LastRequestMs', (string) $this->nowMs());

        if (!is_string($response) || $response === '') {
            throw new RuntimeException('Modbus gateway returned no data.');
        }

        if (ctype_xdigit($response) && (strlen($response) % 2 === 0)) {
            $decoded = hex2bin($response);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $response;
    }

    private function respectRateLimit(): void
    {
        $delay = $this->ReadPropertyInteger('RequestDelayMs');
        if ($delay <= 0) {
            return;
        }

        $last = (int) $this->GetBuffer('LastRequestMs');
        $elapsed = $this->nowMs() - $last;
        if ($last > 0 && $elapsed < $delay) {
            IPS_Sleep($delay - $elapsed);
        }
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function hasModbusParent(): bool
    {
        if (!$this->HasActiveParent()) {
            return false;
        }

        $parentId = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        if ($parentId <= 0 || !IPS_InstanceExists($parentId)) {
            return false;
        }

        $parent = IPS_GetInstance($parentId);
        return ($parent['ModuleInfo']['ModuleID'] ?? '') === WpmProtocol::MODBUS_GATEWAY_MODULE;
    }

    /**
     * @return array<string, mixed>
     */
    private function allChildConfig(): array
    {
        $decoded = json_decode($this->GetBuffer('ChildConfig'), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function childConfig(int $childId): ?array
    {
        $all = $this->allChildConfig();
        $config = $all[(string) $childId] ?? null;
        return is_array($config) ? $config : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function requireChildConfig(int $childId, array $data): array
    {
        $config = $this->childConfig($childId);
        if ($config !== null) {
            return $config;
        }

        if (isset($data['ProfileId'])) {
            $this->handleConfigure($data);
            $config = $this->childConfig($childId);
            if ($config !== null) {
                return $config;
            }
        }

        throw new RuntimeException('Child device has not registered its configuration.');
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function registerFor(array $config, string $ident): array
    {
        $catalog = new RegisterCatalog();
        $profile = $catalog->loadProfile((string) $config['profileId']);
        $register = $catalog->findByIdent($profile, $ident);
        if ($register === null || !empty($register['unavailable'])) {
            throw new RuntimeException('Unknown register ident ' . $ident . '.');
        }

        return $register;
    }

    /**
     * @return array<string, mixed>
     */
    private function cacheRoot(): array
    {
        $decoded = json_decode($this->GetBuffer('Cache'), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function storeCache(int $childId, string $ident, float|int|bool $value): void
    {
        $cache = $this->cacheRoot();
        $cache[(string) $childId][$ident] = [
            'value' => $value,
            'time' => $this->nowMs()
        ];
        $this->SetBuffer('Cache', json_encode($cache));
    }

    private function cachedEntry(int $childId, string $ident): float|int|bool|null
    {
        $cache = $this->cacheRoot();
        $entry = $cache[(string) $childId][$ident] ?? null;
        if (!is_array($entry)) {
            return null;
        }

        $ttl = $this->ReadPropertyInteger('CacheTtlMs');
        if ($ttl > 0 && ($this->nowMs() - (int) $entry['time']) > $ttl) {
            return null;
        }

        return $entry['value'];
    }

    /**
     * @return array<string, float|int|bool>
     */
    private function cachedValues(int $childId): array
    {
        $cache = $this->cacheRoot();
        $values = [];
        foreach ($cache[(string) $childId] ?? [] as $ident => $entry) {
            if (is_array($entry) && array_key_exists('value', $entry)) {
                $values[(string) $ident] = $entry['value'];
            }
        }

        return $values;
    }
}
