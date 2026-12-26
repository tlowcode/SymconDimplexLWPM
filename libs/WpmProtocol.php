<?php

declare(strict_types=1);

/**
 * Data-flow identifiers used between the Dimplex WPM gateway and its children.
 * The gateway itself talks to the official IP-Symcon Modbus Gateway.
 */
final class WpmProtocol
{
    public const MODBUS_GATEWAY_MODULE = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    public const MODBUS_REQUEST = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';
    public const MODBUS_CHILD = '{77B31ABB-18FA-4B91-BB63-E5B2AB5588F4}';

    /** Parent-to-child data flow. The WPM gateway sends this GUID to its children. */
    public const GATEWAY_TO_DEVICE = '{D8EC7C74-BDD3-42DC-9F2C-2C7F06D6B39D}';
    /** Child-to-parent data flow. Device and Discovery send this GUID to the WPM gateway. */
    public const DEVICE_TO_GATEWAY = '{4EA13E05-12A6-4288-AFE5-EB2F7472E9A8}';

    public const MODULE_GATEWAY = '{D36BAE3A-0E80-4DE1-A74A-9C58F35E21E2}';
    public const MODULE_DEVICE = '{88E7AA32-DF0A-4217-B30A-68521D6C7A84}';
    public const MODULE_CONFIGURATOR = '{1FCB62FF-C635-46CB-AEC2-EB60FF2F447D}';
    public const MODULE_DISCOVERY = '{1CCA7AED-0FD1-45BE-9DEC-331390F369A6}';
}
