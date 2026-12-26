# Dimplex WPM for IP-Symcon

IP-Symcon library for Dimplex heat pump managers. The first transport is LWPM 410 over Modbus RTU. The same gateway, discovery, configurator and device modules also carry NWPM / NWPM Touch over Modbus TCP and additional WPM firmware profiles.

Compatible with IP-Symcon 8.1 and later. All modules use `IPSModuleStrict` and `declare(strict_types=1)`.

## Architecture

The existing IP-Symcon Modbus world stays in place. This library does not replace the official Modbus Gateway.

```
Serial Port / Client Socket
        |
IP-Symcon Modbus Gateway          RTU or TCP, device ID, request delay
        |
Dimplex WPM Gateway               splitter: polling, cache, rate limit, write protection
        |  ForwardData / SendDataToChildren
        +-- Dimplex WPM Device    register groups, profiles, RequestAction, ReceiveData
        +-- Dimplex WPM Discovery optional bus / network probe and instance assignment

Dimplex WPM Configurator          variant, firmware profile, group defaults
```

1. **Gateway / transport adapter** (`DimplexWPMGateway`) sits under the official Modbus Gateway. It abstracts LWPM-RTU and NWPM-TCP, polls registers, caches values, spaces requests and blocks writes when write protection is on. Children talk to it with `SendDataToParent`. The gateway answers in `ForwardData` and pushes poll results with `SendDataToChildren`.
2. **Discovery** (`DimplexWPMDiscovery`) is optional. It probes the status register on the currently configured Modbus device and, if enabled, scans a local `/24`…`/30` network for TCP port 502. Found devices can be assigned as WPM device instances. Multi-slave RTU scanning is prepared; the official Modbus Gateway owns the active device ID.
3. **Configurator** (`DimplexWPMConfigurator`) exposes `GetConfigurationForm` with transport, WPM variant / firmware profile and the default register-group set. It can create gateway and device instances.
4. **Device** (`DimplexWPMDevice`) creates profiles and variables idempotently by Ident, handles `RequestAction` and `ReceiveData`, and maps status, lockout and operating-mode values. `EnableAction` is set only when `WriteFunctionCode !== 0`.

Register tables live in `libs/data/` so addresses, factors and confirmation flags can be corrected without code changes. `libs/ModbusJsonImporter.php` reads the uploaded `modbus.json` export.

## Installation

1. Install the official Modbus RTU/TCP modules.
2. Add this library from the repository URL.
3. Create a Modbus Gateway with the heat-pump device ID. LWPM RTU over a Waveshare RS485 interface uses a Client Socket as the Modbus Gateway parent, with the gateway set to Modbus RTU. Baud rate is typically 9600 or 19200, 8 data bits, and the parity/stop bits set on the WPM. NWPM Modbus TCP uses port 502 and slave ID 1.
4. Create a Dimplex WPM Gateway and select that Modbus Gateway as the parent. Do not select the Client Socket or Serial Port.
5. Create a Dimplex WPM Device below the Dimplex WPM Gateway and choose the firmware profile.
6. Optional: create Dimplex WPM Discovery and select the same Dimplex WPM Gateway as the parent. Discovery does not connect directly to the Modbus Gateway.

Default profile: `lwpm_rtu_l23_m` (WPM L23/M, address range 1–207). Optional groups heat source, power, room control and test/firmware are disabled by default.

To compare function codes on the installed controller, open the Dimplex WPM Device, click **Probe function codes** (German: **Funktionscodes prüfen**), and copy the `Probe` lines from the instance debug output. The probe reads every point in the active profile with FC 1, FC 3 and FC 4. It uses the gateway request delay and does not write.

The current NWPM product page lists firmware A1.6.0–B1.3.0 and user interface v16. The older NWPM Modbus TCP page still lists firmware A1.5.0 and user interface v12. Register maps follow the Modbus TCP pages, not the NWPM firmware number.

BMS note from the Dimplex project planning handbook: primary pump M11 and secondary pump M16, or heating pump M13 depending on the hydraulic layout, must remain wired to the WPM so pump prerun/overrun and safety functions stay active.

## Register confirmation

Addresses below are the LWPM RTU L23/M map used by `modbus.json`. Function codes follow the export: coils FC 1, registers FC 4 read and FC 6 write.

| Ident | Export name | Address | Confirmed | Notes |
| --- | --- | --- | --- | --- |
| Status | Status | 103 FC4 | yes | Official status 0–30 |
| Lockout | Sperrmeldungen | 104 FC4 | yes | Official lockout messages |
| SmartGrid 1 | SmartGrid ID2 | coil 3 FC1 | address yes | Export swapped ID1/ID2 names |
| SmartGrid 2 | SmartGrid ID1 | coil 4 FC1 | address yes | Official SmartGrid 1 = coil 3, SmartGrid 2 = coil 4 |
| SmartGrid | SmartGrid | 374 FC4/6 | yes | 0, 10, 11, 12, 13 from M1.3 |
| Outdoor temperature | Außentemperaturfühler | 1 | yes | int16, 0.1 °C |
| Return / DHW / flow | Temperatur Rücklauf / Warmwasser / Vorlauf | 2 / 3 / 5 | yes | int16, 0.1 °C |
| Return / DHW setpoint | Rücklaufsoll / Warmwassersoll | 53 / 58 | yes | int16, 0.1 °C |
| Outdoor BMS | Aussentemperatur BMS extern | 112 RW | yes | from L23.0, factor 0.1 |
| Hysteresis | Hysterese | 47 RW | yes | 0.5–5.0 K |
| Operating mode | Betriebsmodus | 222 RW | yes | 0–5 |
| Parallel shift / curve end | Parallelverschiebung / Heizkurvenendpunkt | 243 / 245 | yes | |
| DHW setpoint / max / min | Warmwasser-Soll / Max / Min | 254 / 255 / 352 | yes | whole °C |
| Heat quantities | Wärmemenge Heizen / WW blocks | 303–308 | yes | combined by Ident sums |
| Heat source | Wärmequelleneintritt / -austritt | 6 / 7 | yes | optional, default off |
| Power | Leist_Heiz / Leist_Elekt | 375 / 377 | yes | from M3.5, W/10 |
| Room values | Raumtemperatur, Feuchte, Soll, Freigabe | 11 / 13 / 288 / 371 | yes | optional; BMS writes from L23.1 |
| Room address | Raumadresse | 64 | **unconfirmed** | kept from modbus.json; official selector is register 272; writes stay locked |
| Heating hysteresis on J | Hysterese | 47 | **unconfirmed on J** | handbook J column is blank; address kept from modbus.json |
| Test | Test | 67 | address yes | official name is SWa_Index, not Test |

NWPM TCP keeps operating-data and status addresses, and remaps settings: operating mode 5015, parallel shift 5036, curve end 5038, DHW 5047/5048/5145, heat quantities 5096–5101, Smart Grid 5167, room selector 5065, room setpoint 5081, room release 5164. Outdoor BMS 112, power 375/377, firmware registers 65–67 and room address 64 are marked unconfirmed on the TCP profile.

### Conflicts between modbus.json and official documentation

- SmartGrid ID1/ID2 names are swapped relative to the Dimplex coil list.
- Betriebsmodus value 1 is Winter in the current wiki and in modbus.json; the 2023 handbook says Auto. Value 5 Cooling is documented and missing from the export associations.
- Status and lockout associations in the export are a subset of the official L/M tables. The library uses the official tables.
- Power registers are int16 in the official EMS page; the export uses unsigned type 2.
- Room registers 11 and 13 are read-only in the operating-data table and writable in the Smart-RTC+ description. The export enables writes.
- Register 67 is named Test in the export and SWa_Index in the EMS documentation.
- Register 64 as Raumadresse is not present in the official room-control description. Official room selection uses register 272 on RTU and 5065 on Modbus TCP. Writes to register 64 stay locked.
- Smart Grid coils 3 and 4 are documented as R/W for WPM L20.2 to L23.7. modbus.json and this library keep them read-only.
- The older NWPM Modbus TCP page lists only FC 01 in the extracted function-code table. Current Modbus TCP examples use holding-register reads. The library reads registers with FC 4 to match modbus.json. The device probe button tries FC 1, FC 3 and FC 4 and writes the result to the debug output.
- Handbook hysteresis for heating lists register 47 for L23/M and leaves the J column blank. The J profile keeps address 47 and marks it unconfirmed.
- Official documentation lists both FC 3 and FC 4 for register reads. The export and the profile use FC 4. The device probe button records whether FC 1, FC 3 and FC 4 succeed on the installed controller.
- Older NWPM Modbus TCP pages describe operating temperatures as Float 16 bit °C. The current Modbus TCP Betriebsdaten page lists int16 0.1 °C, matching RTU and modbus.json.
- The EMS page lists Smart Grid range 0–12 and omits values 10 and 13. The Smart Grid page and handbook list 0, 10, 11, 12, 13.
- BMS outdoor-temperature wiki unit column says °C while the range −999…999 and KNX scaling are 0.1 °C. Factor 0.1 is kept.

No register address was invented. Unconfirmed values stay at the modbus.json address and are flagged in the data files.

## Test and migration checklist

- [ ] Compare every enabled LWPM RTU register with the Dimplex Modbus RTU documentation (Datenpunktliste, Systemstatus, Betriebsdaten, Einstellungen, Smart Grid, Raumregelung, Energiemanagement).
- [ ] Confirm FC 4 versus FC 3 on the installed LWPM 410 and WPM software.
- [ ] Confirm SmartGrid coil names against the WPM display.
- [ ] Confirm Betriebsmodus value 1 as Winter or Auto on the installed firmware.
- [ ] Confirm register 64 and the room-control sequence via register 272 (RTU) or 5065 (TCP) before unlocking room-address writes.
- [ ] Confirm heating hysteresis register 47 on WPM J / L up to L22.9.
- [ ] Confirm register 67 as software index.
- [ ] For NWPM TCP, confirm the 5xxx setting addresses and whether temperatures arrive as int16 0.1 °C or float °C.
- [ ] Migrate an existing Symcon Modbus device that used modbus.json: create the Dimplex gateway and device, map old variable IDs in scripts, then disable the old Modbus device.
- [ ] Keep poll interval at 10 s or higher on RS485 until the bus load is measured. The export interval of 1000 ms is not confirmed as a recommended rate.
- [ ] Hardware read/write, timing and discovery results were not verified on a live heat pump in this repository.
