<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/bootstrap.php';

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if ($condition) {
        echo "OK  {$message}\n";
        return;
    }
    $failures++;
    echo "FAIL {$message}\n";
}

$codecPayload = RegisterCodec::encodeRegister(-125, 'int16');
check(RegisterCodec::decodeRegister($codecPayload, 'int16') === -125, 'signed temperature roundtrip');
check(RegisterCodec::applyFactor(215, 0.1) === 21.5, 'factor 0.1');
check(RegisterCodec::removeFactor(21.5, 0.1) === 215, 'inverse factor');
check(HeatQuantity::combine(12, 34, 56) === 5600340012, 'heat quantity formula');

$guardRegister = [
    'ident' => 'OperatingMode',
    'writeFunctionCode' => 6,
    'factor' => 1,
    'minRaw' => 0,
    'maxRaw' => 5,
    'dataType' => 'uint16'
];
check(WriteGuard::assertWritable($guardRegister, 1, [], true) === 1, 'valid operating mode write');

$rejected = false;
try {
    WriteGuard::assertWritable($guardRegister, 9, [], true);
} catch (RuntimeException $exception) {
    $rejected = true;
}
check($rejected, 'out of range write is rejected');

$locked = false;
try {
    WriteGuard::assertWritable(['ident' => 'Status', 'writeFunctionCode' => 0], 1, [], true);
} catch (RuntimeException $exception) {
    $locked = true;
}
check($locked, 'read-only register write is rejected');

$catalog = new RegisterCatalog(__DIR__ . '/../libs/data');
$profile = $catalog->loadProfile('lwpm_rtu_l23_m');
$groups = $catalog->defaultGroups($profile);
check($groups['status'] === true && $groups['power'] === false, 'optional groups disabled by default');
check($catalog->findByIdent($profile, 'OutdoorTemp')['readAddress'] === 1, 'outdoor temperature address');
check($catalog->findByIdent($profile, 'RoomAddress')['confirmed'] === false, 'room address 64 stays unconfirmed');
check($catalog->findByIdent($profile, 'SmartGrid')['readAddress'] === 374, 'smart grid register');

$tcp = $catalog->loadProfile('nwpm_tcp_jlm');
check($catalog->findByIdent($tcp, 'OperatingMode')['readAddress'] === 5015, 'NWPM operating mode address');
check($catalog->findByIdent($tcp, 'HeatHeating14')['readAddress'] === 5096, 'NWPM heat quantity address');
check($catalog->findByIdent($tcp, 'Status')['readAddress'] === 103, 'NWPM status address stays 103');

$importer = new ModbusJsonImporter();
$imported = $importer->importFile(__DIR__ . '/../libs/data/modbus.json');
check(count($imported['addresses']) === 35, 'modbus.json address count');
check($imported['intervalMs'] === 1000, 'modbus.json interval');
$report = $importer->compareWithProfile($imported, $profile);
$matched = 0;
foreach ($report as $row) {
    if (!empty($row['matched'])) {
        $matched++;
    }
}
check($matched === 35, 'every export name matches a catalog register');
check($catalog->findByIdent($profile, 'RoomAddress')['writeLocked'] === true, 'unconfirmed room address writes stay locked');

$uuids = [
    json_decode(file_get_contents(__DIR__ . '/../library.json'), true)['id'],
    json_decode(file_get_contents(__DIR__ . '/../DimplexWPMGateway/module.json'), true)['id'],
    json_decode(file_get_contents(__DIR__ . '/../DimplexWPMDevice/module.json'), true)['id'],
    json_decode(file_get_contents(__DIR__ . '/../DimplexWPMConfigurator/module.json'), true)['id'],
    json_decode(file_get_contents(__DIR__ . '/../DimplexWPMDiscovery/module.json'), true)['id'],
];
foreach ($uuids as $uuid) {
    check((bool) preg_match('/^\{[0-9A-F]{8}-[0-9A-F]{4}-4[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}\}$/', $uuid), 'UUID v4 ' . $uuid);
}

if (!class_exists('IPSModuleStrict')) {
    eval('class IPSModuleStrict {
        protected function HasActiveParent(): bool { return false; }
        protected function EnableAction(string $Ident): bool { return $Ident !== ""; }
        protected function DisableAction(string $Ident): bool { return $Ident !== ""; }
    }');
}

$modules = [
    'DimplexWPMGateway' => 'Dimplex WPM Gateway',
    'DimplexWPMDevice' => 'Dimplex WPM Device',
    'DimplexWPMConfigurator' => 'Dimplex WPM Configurator',
    'DimplexWPMDiscovery' => 'Dimplex WPM Discovery',
];
foreach ($modules as $folder => $moduleName) {
    $meta = json_decode(file_get_contents(__DIR__ . '/../' . $folder . '/module.json'), true);
    check(($meta['name'] ?? '') === $moduleName, $folder . ' module name');
    check(str_replace(' ', '', (string) ($meta['name'] ?? '')) === $folder, $folder . ' class name matches module name');
    require_once __DIR__ . '/../' . $folder . '/module.php';
    check(class_exists($folder), $folder . ' class loads against IPSModuleStrict');
    $method = new ReflectionMethod($folder, 'HasActiveParent');
    check($method->getDeclaringClass()->getName() === 'IPSModuleStrict', $folder . ' uses inherited HasActiveParent');
}

$discoveryParents = json_decode((new DimplexWPMDiscovery())->GetCompatibleParents(), true);
check(($discoveryParents['type'] ?? '') === 'connect', 'discovery connects to an existing WPM gateway');
check(($discoveryParents['moduleIDs'][0] ?? '') === WpmProtocol::MODULE_GATEWAY, 'discovery parent is the WPM gateway');
check(json_decode(file_get_contents(__DIR__ . '/../DimplexWPMDiscovery/module.json'), true)['id'] === WpmProtocol::MODULE_DISCOVERY, 'discovery module id matches protocol constant');

$gatewayMeta = json_decode(file_get_contents(__DIR__ . '/../DimplexWPMGateway/module.json'), true);
$deviceMeta = json_decode(file_get_contents(__DIR__ . '/../DimplexWPMDevice/module.json'), true);
$discoveryMeta = json_decode(file_get_contents(__DIR__ . '/../DimplexWPMDiscovery/module.json'), true);
$gatewayParents = json_decode((new DimplexWPMGateway())->GetCompatibleParents(), true);
check(($gatewayParents['moduleIDs'][0] ?? '') === WpmProtocol::MODBUS_GATEWAY_MODULE, 'WPM gateway parent is the official Modbus Gateway');
check(($gatewayMeta['parentRequirements'][0] ?? '') === WpmProtocol::MODBUS_REQUEST, 'WPM gateway sends the Modbus request data flow');
check(in_array(WpmProtocol::MODBUS_CHILD, $gatewayMeta['implemented'] ?? [], true), 'WPM gateway implements the Modbus child data flow');
check(in_array(WpmProtocol::DEVICE_TO_GATEWAY, $gatewayMeta['implemented'] ?? [], true), 'WPM gateway implements child-to-parent data flow');
check(($gatewayMeta['childRequirements'][0] ?? '') === WpmProtocol::GATEWAY_TO_DEVICE, 'WPM gateway sends parent-to-child data flow');
foreach (['device' => $deviceMeta, 'discovery' => $discoveryMeta] as $name => $meta) {
    check(($meta['parentRequirements'][0] ?? '') === WpmProtocol::DEVICE_TO_GATEWAY, $name . ' parent requirement is the child-to-parent data flow');
    check(($meta['implemented'][0] ?? '') === WpmProtocol::GATEWAY_TO_DEVICE, $name . ' implements the parent-to-child data flow');
    check(in_array($meta['parentRequirements'][0] ?? '', $gatewayMeta['implemented'] ?? [], true), $name . ' parent requirement is implemented by the WPM gateway');
    check(in_array($gatewayMeta['childRequirements'][0] ?? '', $meta['implemented'] ?? [], true), $name . ' implements the WPM gateway child requirement');
}

$gatewayForm = file_get_contents(__DIR__ . '/../DimplexWPMGateway/form.json');
$gatewayModule = file_get_contents(__DIR__ . '/../DimplexWPMGateway/module.php');
$gatewayLocale = file_get_contents(__DIR__ . '/../DimplexWPMGateway/locale.json');
check(!str_contains($gatewayForm, 'ReadFunctionOverride'), 'gateway form has no read function override');
check(!str_contains($gatewayModule, 'ReadFunctionOverride'), 'gateway code has no read function override');
check(!str_contains($gatewayLocale, 'ReadFunctionOverride') && !str_contains($gatewayLocale, 'Lesefunktion für Register'), 'gateway locale has no read function override');
check(str_contains(file_get_contents(__DIR__ . '/../DimplexWPMDevice/form.json'), 'DWD_ProbeFunctions($id);'), 'device form has the probe button');
check((new ReflectionMethod('DimplexWPMDevice', 'ProbeFunctions'))->isPublic(), 'device probe method is public');
$deviceLocale = file_get_contents(__DIR__ . '/../DimplexWPMDevice/locale.json');
check(str_contains($deviceLocale, 'Funktionscodes prüfen') && str_contains($deviceLocale, 'Probe function codes'), 'device locale has DE and EN probe labels');
check(
    ProbeReport::line('Status', 103, 4, true, '2', '', '020002', false) === 'PROBE ident=Status addr=103 fc=4 ok=1 raw=2 hex=020002',
    'successful probe line is copyable'
);
check(
    ProbeReport::line('Status', 103, 1, false, '', 'Invalid coil response.', '0100', false) === 'PROBE ident=Status addr=103 fc=1 ok=0 error=Invalid coil response. hex=0100',
    'failed probe line is copyable'
);

$enableAction = new ReflectionMethod('IPSModuleStrict', 'EnableAction');
check($enableAction->getNumberOfParameters() === 1, 'IPSModuleStrict EnableAction takes only the ident');
check($enableAction->getNumberOfRequiredParameters() === 1, 'IPSModuleStrict EnableAction requires the ident');

$phpFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/..'));
foreach ($iterator as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.php') && !str_contains($file->getPathname(), '/tests/')) {
        $phpFiles[] = $file->getPathname();
    }
}
$twoArgumentEnableAction = false;
foreach ($phpFiles as $phpFile) {
    $source = file_get_contents($phpFile);
    if (preg_match('/EnableAction\s*\([^)]*,/', $source) === 1) {
        $twoArgumentEnableAction = true;
    }
}
check(!$twoArgumentEnableAction, 'library EnableAction calls pass only the ident');
check(str_contains(file_get_contents(__DIR__ . '/../DimplexWPMDevice/module.php'), 'DisableAction($ident)'), 'device disables actions with DisableAction');

$createDevice = new ReflectionMethod('DimplexWPMConfigurator', 'CreateDevice');
check($createDevice->getReturnType() !== null && (string) $createDevice->getReturnType() === 'int', 'CreateDevice returns int');
$configuratorSource = file_get_contents(__DIR__ . '/../DimplexWPMConfigurator/module.php');
check(str_contains($configuratorSource, 'createdInstanceId'), 'configurator rejects a failed instance creation before using the id');
check(str_contains($configuratorSource, 'return 0;'), 'configurator returns 0 instead of false when creation fails');

if ($failures > 0) {
    fwrite(STDERR, "{$failures} checks failed\n");
    exit(1);
}

echo "All checks passed\n";
