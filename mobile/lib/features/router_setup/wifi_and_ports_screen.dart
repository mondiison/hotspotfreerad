import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/detected_router_hardware.dart';
import '../../models/router_catalog_match.dart';
import '../../models/mikrotik_router.dart';
import '../../widgets/zero_touch_elapsed_banner.dart';
import 'provisioning_screen.dart';
import 'router_provisioning_providers.dart';
import 'router_provisioning_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Step 4 of 5 -- the "intelligent" step (2026-12-11): every port picker
/// here is populated from what HardwareDetectionScreen actually found on
/// this specific router, not a blind text field, and the whole Wi-Fi
/// section only appears at all when a wireless radio was genuinely
/// detected. This is also where the Router row finally gets created --
/// the one POST /router-provisioning call now carries the real detected
/// ports plus whatever the admin picked here.
///
/// Port pickers mutually exclude each other's current selection (a role's
/// own dropdown never offers a port another role is already using) --
/// this is what actually prevents port conflicts here, rather than a
/// validation error after submitting; there's no server-side conflict
/// check on this specific endpoint the way the web wizard's full form has,
/// so keeping the UI itself from ever producing a conflicting selection is
/// the whole safety net.
class WifiAndPortsScreen extends ConsumerStatefulWidget {
  const WifiAndPortsScreen({
    super.key,
    required this.shopId,
    required this.name,
    required this.tunnelMode,
    required this.routerAdminPassword,
    required this.hardware,
    this.startedAt,
  });

  final int shopId;
  final String name;
  final String tunnelMode;
  final String routerAdminPassword;
  final DetectedRouterHardware hardware;

  /// See ZeroTouchElapsedBanner's own docblock.
  final DateTime? startedAt;

  @override
  ConsumerState<WifiAndPortsScreen> createState() => _WifiAndPortsScreenState();
}

class _WifiAndPortsScreenState extends ConsumerState<WifiAndPortsScreen> {
  late String? _wan1Port;
  late String? _piPort;
  late Set<String> _extraHotspotPorts;

  late bool _enableBuiltinWifi;
  final _hotspotSsidController = TextEditingController(text: 'MMS Hotspot');

  // 2026-12-13, direct live report on a dual-band hAP ax²: "a switch to
  // use same name for both band if on it receive on name and apply it to
  // both band if off it get separate name from the user for each band."
  // Only ever shown/used when the board genuinely has a second radio --
  // see hardware.wirelessInterfaceNames. true (default) means both bands
  // broadcast the identical SSID typed above; false asks for a second,
  // independent name via _secondBandSsidController.
  bool _mergeSecondBandSsid = true;
  final _secondBandSsidController = TextEditingController();

  bool _enableMgmtWifi = true;
  final _mgmtSsidController = TextEditingController(text: 'MMS Mgmt');
  final _mgmtPasswordController = TextEditingController();

  // "if management would work on wifi not need for physical port by
  // default" + "access ports for easy setup of access point and
  // extending there network" (2026-12-13, direct request) -- free up
  // ports on a compact/small router. Both default off, matching the web
  // wizard's own default-safe shape; _skipWiredMgmtPort can only ever be
  // offered while _enableMgmtWifi is genuinely on (no Wi-Fi fallback, no
  // reason to lose the wired one too), the backend's own
  // RouterManagementService::create() enforces this regardless.
  bool _skipWiredMgmtPort = false;
  bool _skipVlanTrunk = false;

  // 2026-12-11, direct live report: "on the mobile app, i notice it's
  // missing in the last setup" -- these four optional networks were never
  // reachable from this wizard at all. All start off; routerProvisioningFeaturesProvider
  // below decides which toggles actually render.
  bool _enableLan = false;
  bool _enableStaff = false;
  bool _enablePos = false;
  bool _enablePppoe = false;

  // "when a feature is checked it should appear to be mapped to a port
  // before proceeding" (2026-12-13, direct live report) -- each of these
  // four networks needs at least one physical port before it can do
  // anything on the router; _submit() blocks on an enabled-but-unmapped
  // one rather than silently creating a non-functional network.
  final Set<String> _extraLanPorts = {};
  final Set<String> _extraStaffPorts = {};
  final Set<String> _extraPosPorts = {};
  final Set<String> _extraPppoePorts = {};
  // Trunk ports are a multi-select like LAN/POS/PPPoE (2026-12-31): the
  // first picked is the main trunk, the rest go up as extra trunk ports
  // for a second access point or switch.
  late Set<String> _trunkPorts;
  final _posSsidController = TextEditingController(text: 'MMS POS');
  final _posPasswordController = TextEditingController();

  bool _submitting = false;
  String? _error;

  @override
  void initState() {
    super.initState();

    final names = widget.hardware.ports.map((p) => p.name).toList();
    _wan1Port = _pick(names, 0);
    final second = _pick(names, 1);
    _trunkPorts = second != null ? {second} : {};
    _piPort = _pick(names, 2);
    final fourth = _pick(names, 3);
    _extraHotspotPorts = fourth != null ? {fourth} : {};

    _enableBuiltinWifi = widget.hardware.hasBuiltinWireless;
    _mgmtPasswordController.text = _generatePassword();
    _posPasswordController.text = _generatePassword(offset: 5);
  }

  @override
  void dispose() {
    _hotspotSsidController.dispose();
    _secondBandSsidController.dispose();
    _mgmtSsidController.dispose();
    _mgmtPasswordController.dispose();
    _posSsidController.dispose();
    _posPasswordController.dispose();
    super.dispose();
  }

  String? _pick(List<String> names, int index) =>
      index < names.length ? names[index] : null;

  String _generatePassword({int offset = 0}) {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    final random = DateTime.now().microsecondsSinceEpoch + offset * 7919;
    return List.generate(
      12,
      (i) => chars[(random + i * 37) % chars.length],
    ).join();
  }

  /// Every port claimed by any role on this screen, singular or
  /// multi-select alike -- the one shared source of truth for "is this
  /// port already spoken for," so a port can never be double-assigned
  /// across WAN/trunk/management/hotspot/LAN/Staff/POS/PPPoE.
  Set<String> _allAssignedPorts() => {
    if (_wan1Port != null) _wan1Port!,
    if (!_skipVlanTrunk) ..._trunkPorts,
    if (!_skipWiredMgmtPort && _piPort != null) _piPort!,
    ..._extraHotspotPorts,
    ..._extraLanPorts,
    ..._extraStaffPorts,
    ..._extraPosPorts,
    ..._extraPppoePorts,
  };

  /// Every detected port name minus whichever role(s) are currently
  /// claiming one, so a dropdown never offers a port another role
  /// already has.
  List<String> _availableFor(String? excludingCurrent) {
    final taken = _allAssignedPorts()..remove(excludingCurrent);

    return widget.hardware.ports
        .map((p) => p.name)
        .where((name) => name == excludingCurrent || !taken.contains(name))
        .toList();
  }

  /// Shared by every multi-select port-chip group (hotspot/LAN/Staff/
  /// POS/PPPoE) -- toggles [portName] in [assigned], refusing to add one
  /// already claimed by a different role.
  void _toggleExtraPort(Set<String> assigned, String portName, bool selected) {
    setState(() {
      if (selected) {
        if (!_allAssignedPorts().contains(portName)) assigned.add(portName);
      } else {
        assigned.remove(portName);
      }
    });
  }

  /// "when a feature is checked it should appear to be mapped to a port
  /// before proceeding" -- blocks _submit() outright rather than letting
  /// a network reach the backend enabled with nothing actually carrying
  /// its traffic.
  String? _missingPortsError() {
    final missing = <String>[
      if (!_skipVlanTrunk && _trunkPorts.isEmpty) tr('Trunk uplink'),
      if (_enableLan && _extraLanPorts.isEmpty) 'LAN',
      if (_enableStaff && _extraStaffPorts.isEmpty) tr('Staff & Management'),
      if (_enablePos && _extraPosPorts.isEmpty) 'POS',
      if (_enablePppoe && _extraPppoePorts.isEmpty) 'PPPoE',
    ];
    if (missing.isEmpty) return null;
    return 'Assign at least one port to: ${missing.join(', ')} before continuing.';
  }

  /// Client-side mirror of RouterManagementService::
  /// assertTrunkSkipHasAlternativePaths() -- a clear in-app message
  /// before ever hitting the server's own 422 rejection. PPPoE/LAN are
  /// always wired-only (no Wi-Fi equivalent at all), while Hotspot/
  /// Staff/POS can rely on the built-in radio instead of a dedicated
  /// port.
  String? _trunkSkipAlternativePathsError() {
    if (!_skipVlanTrunk) return null;

    final unreachable = <String>[
      if (!_enableBuiltinWifi && _extraHotspotPorts.isEmpty) tr('Hotspot'),
      if (_enablePppoe && _extraPppoePorts.isEmpty) 'PPPoE',
      if (_enableLan && _extraLanPorts.isEmpty) 'LAN',
      if (_enableStaff && !_enableBuiltinWifi && _extraStaffPorts.isEmpty)
        tr('Staff & Management'),
      if (_enablePos && !_enableBuiltinWifi && _extraPosPorts.isEmpty) 'POS',
    ];
    if (unreachable.isEmpty) return null;
    return 'With no VLAN trunk uplink, these networks need their own dedicated '
        'access port first: ${unreachable.join(', ')}.';
  }

  /// Shows exactly what detection found, by name -- 2026-12-13, direct live
  /// report on a hAP ax²: the dual-band switch never appeared even though
  /// two real radios existed on the board, and there was no way to tell
  /// from this screen alone whether detection genuinely only found one
  /// radio or something else went wrong. Self-diagnosing going forward:
  /// the next report of "no dual-band switch" can be settled by reading
  /// this one line instead of guessing at REST response shapes.
  String _wirelessSummary(List<String> names) {
    if (names.isEmpty) return tr(' • no built-in wireless radio');
    if (names.length == 1)
      return tr(' • wireless radio detected: :value', {'value': names[0]});
    return ' • ${names.length} wireless radios detected: ${names.join(', ')}';
  }

  /// A dual-band router's second radio always gets used once built-in
  /// Wi-Fi is on (either merged into the primary SSID or given its own
  /// name) -- "separate" mode just needs that second name typed in before
  /// continuing, the same "block, don't silently create something
  /// half-configured" shape _missingPortsError() already established.
  bool get _hasSecondBand =>
      _enableBuiltinWifi && widget.hardware.hasUsableSecondRadio;

  String? _missingSecondBandSsidError() {
    if (_hasSecondBand &&
        !_mergeSecondBandSsid &&
        _secondBandSsidController.text.trim().isEmpty) {
      return tr(
        'Enter a Wi-Fi name for the second band, or switch "Use the same name on both bands" back on.',
      );
    }
    return null;
  }

  Future<void> _submit() async {
    final missingPortsError = _missingPortsError();
    if (missingPortsError != null) {
      setState(() => _error = missingPortsError);
      return;
    }

    final missingSecondBandSsidError = _missingSecondBandSsidError();
    if (missingSecondBandSsidError != null) {
      setState(() => _error = missingSecondBandSsidError);
      return;
    }

    if (_enablePos &&
        _enableBuiltinWifi &&
        (_posSsidController.text.trim().isEmpty ||
            _posPasswordController.text.trim().length < 8)) {
      setState(
        () => _error = tr(
          'Enter a POS Wi-Fi name and a password of at least 8 characters.',
        ),
      );
      return;
    }

    final trunkSkipError = _trunkSkipAlternativePathsError();
    if (trunkSkipError != null) {
      setState(() => _error = trunkSkipError);
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      final result = await ref
          .read(routerProvisioningRepositoryProvider)
          .createRouter(
            shopId: widget.shopId,
            name: widget.name,
            tunnelMode: widget.tunnelMode,
            rosVersion: '7',
            enableBuiltinWifi: _enableBuiltinWifi,
            builtinWifiInterface: _enableBuiltinWifi
                ? widget.hardware.wirelessInterfaceName
                : null,
            wirelessDriver: _enableBuiltinWifi
                ? widget.hardware.wirelessDriver
                : null,
            hotspotSsid: _enableBuiltinWifi
                ? _hotspotSsidController.text.trim()
                : null,
            secondBuiltinWifiInterface: _hasSecondBand
                ? widget.hardware.wirelessInterfaceNames[1]
                : null,
            hotspotSsid2: (_hasSecondBand && !_mergeSecondBandSsid)
                ? _secondBandSsidController.text.trim()
                : null,
            wan1Port: _wan1Port,
            trunkPort: _skipVlanTrunk || _trunkPorts.isEmpty
                ? null
                : _trunkPorts.first,
            piPort: _skipWiredMgmtPort ? null : _piPort,
            extraHotspotPorts: _extraHotspotPorts.toList(),
            enableMgmtWifi: _enableBuiltinWifi && _enableMgmtWifi,
            mgmtWifiSsid: (_enableBuiltinWifi && _enableMgmtWifi)
                ? _mgmtSsidController.text.trim()
                : null,
            mgmtWifiPassword: (_enableBuiltinWifi && _enableMgmtWifi)
                ? _mgmtPasswordController.text.trim()
                : null,
            enableLan: _enableLan,
            enableStaff: _enableStaff,
            enablePos: _enablePos,
            enablePppoe: _enablePppoe,
            extraLanPorts: _extraLanPorts.toList(),
            extraStaffPorts: _extraStaffPorts.toList(),
            extraPosPorts: _extraPosPorts.toList(),
            extraPppoePorts: _extraPppoePorts.toList(),
            extraTrunkPorts: _skipVlanTrunk ? [] : _trunkPorts.skip(1).toList(),
            posSsid: (_enablePos && _enableBuiltinWifi)
                ? _posSsidController.text.trim()
                : null,
            posWifiPassword: (_enablePos && _enableBuiltinWifi)
                ? _posPasswordController.text.trim()
                : null,
            skipWiredMgmtPort: _skipWiredMgmtPort,
            skipVlanTrunk: _skipVlanTrunk,
          );

      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => ProvisioningScreen(
            provisioningResult: result,
            routerAdminPassword: widget.routerAdminPassword,
            startedAt: widget.startedAt,
            // Only the primary radio and, when genuinely configured above,
            // a second band -- never a third-plus radio this flow has no
            // way to actually set up, which must still be disabled outright
            // for the same security reason the very first version of this
            // fix existed for.
            keepWirelessInterfaceNames: _enableBuiltinWifi
                ? [
                    widget.hardware.wirelessInterfaceNames[0],
                    if (_hasSecondBand)
                      widget.hardware.wirelessInterfaceNames[1],
                  ]
                : const [],
          ),
        ),
      );
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final hardware = widget.hardware;
    final hasSwitchChip = hardware.ports.any((p) => p.hasSwitchChip);

    return Scaffold(
      appBar: AppBar(title: Text(tr('Set up ports & Wi-Fi'))),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                tr('Step 4 of 5 -- confirm what we found'),
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              if (widget.startedAt != null) ...[
                const SizedBox(height: 4),
                ZeroTouchElapsedBanner(startedAt: widget.startedAt),
              ],
              const SizedBox(height: 8),
              _CatalogMatchCard(boardName: hardware.boardName),
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr(':boardName (RouterOS :version)', {
                          'boardName': hardware.boardName,
                          'version': hardware.version,
                        }),
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                      Text(
                        tr(':length Ethernet port(s) found:value', {
                          'length': hardware.ports.length,
                          'value': _wirelessSummary(
                            hardware.wirelessInterfaceNames,
                          ),
                        }),
                      ),
                      // 2026-12-13, direct follow-up live report: when
                      // device-mode already allows Hotspot, no dialog is
                      // needed at all (the one in _resolveDeviceModeRestriction
                      // never even runs for this case) -- just a passive
                      // confirmation here, matching the self-diagnosing
                      // style _wirelessSummary() already established. A
                      // restricted board is still surfaced here too, since
                      // by the time this screen renders the admin has
                      // already been through that dialog flow -- this is a
                      // plain status recap, not a second warning.
                      Text(
                        hardware.deviceModeAllowsHotspot
                            ? tr(' • device mode: OK')
                            : tr(' • device mode: still restricts Hotspot'),
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                      if (hasSwitchChip) ...[
                        const SizedBox(height: 6),
                        Text(
                          tr(
                            'Some ports share a hardware switch chip -- avoid manually removing/'
                            're-adding bridge ports on this router later, since that can silently '
                            'break other ports.',
                          ),
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ],
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 20),
              Text(
                tr('Port roles'),
                style: TextStyle(fontWeight: FontWeight.w600),
              ),
              const SizedBox(height: 8),
              _PortDropdown(
                label: tr('Internet / WAN port'),
                value: _wan1Port,
                options: _availableFor(_wan1Port),
                onChanged: (v) => setState(() => _wan1Port = v),
              ),
              const SizedBox(height: 12),
              // "access ports for easy setup of access point and
              // extending there network" (2026-12-13) -- a compact router
              // can free this port when every enabled network instead has
              // its own dedicated access port or the built-in radio.
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                title: Text(tr('No VLAN trunk uplink')),
                subtitle: Text(
                  tr(
                    'Frees this port. Every enabled network needs its own dedicated '
                    'access port or built-in Wi-Fi first.',
                  ),
                ),
                value: _skipVlanTrunk,
                onChanged: (value) => setState(() {
                  _skipVlanTrunk = value;
                  if (value) {
                    _trunkPorts.clear();
                  }
                }),
              ),
              if (!_skipVlanTrunk) ...[
                const SizedBox(height: 4),
                Text(
                  tr('Trunk / external AP uplink ports'),
                  style: Theme.of(context).textTheme.titleSmall,
                ),
                const SizedBox(height: 4),
                _ExtraPortsPicker(
                  keyPrefix: 'trunk',
                  ports: hardware.ports.map((p) => p.name).toList(),
                  assigned: _trunkPorts,
                  onToggle: _toggleExtraPort,
                  optionalLabel: tr(
                    'The first port you pick is the main uplink. Add more for another access point or switch.',
                  ),
                ),
              ],
              const SizedBox(height: 12),
              if (!_skipWiredMgmtPort)
                _PortDropdown(
                  label: tr('Management port (this phone\'s own tunnel)'),
                  value: _piPort,
                  options: _availableFor(_piPort),
                  onChanged: (v) => setState(() => _piPort = v),
                )
              else
                Text(
                  tr('Wi-Fi-only management -- no wired port reserved.'),
                  style: Theme.of(context).textTheme.bodySmall,
                ),
              const SizedBox(height: 12),
              Text(
                tr('Extra wired hotspot port(s) -- optional'),
                style: Theme.of(context).textTheme.bodySmall,
              ),
              Wrap(
                spacing: 8,
                children: hardware.ports
                    .map(
                      (port) => FilterChip(
                        key: Key('extra_port_chip_hotspot_${port.name}'),
                        label: Text(port.name),
                        selected: _extraHotspotPorts.contains(port.name),
                        onSelected: (selected) => _toggleExtraPort(
                          _extraHotspotPorts,
                          port.name,
                          selected,
                        ),
                      ),
                    )
                    .toList(),
              ),
              const SizedBox(height: 24),
              if (hardware.hasBuiltinWireless) ...[
                Text(
                  tr('Customer hotspot Wi-Fi'),
                  style: TextStyle(fontWeight: FontWeight.w600),
                ),
                const SizedBox(height: 8),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(
                    tr('Turn on the wireless radio for customers'),
                  ),
                  value: _enableBuiltinWifi,
                  onChanged: (value) => setState(() {
                    _enableBuiltinWifi = value;
                    // Turning the radio off hides "Wi-Fi-only management"
                    // further down (it lives inside this section) --
                    // self-heal so a stale `true` never silently survives
                    // and gets rejected server-side with no visible
                    // toggle left to explain why.
                    if (!value) _skipWiredMgmtPort = false;
                  }),
                ),
                if (_enableBuiltinWifi) ...[
                  TextFormField(
                    controller: _hotspotSsidController,
                    decoration: InputDecoration(
                      labelText: tr('Wi-Fi network name customers will see'),
                    ),
                    maxLength: 32,
                  ),
                  if (_hasSecondBand) ...[
                    const SizedBox(height: 8),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              tr(
                                'A second wireless radio was found (:value2) alongside the primary one (:value2).',
                                {
                                  'value': hardware.wirelessInterfaceNames[1],
                                  'value2': hardware.wirelessInterfaceNames[0],
                                },
                              ),
                              style: Theme.of(context).textTheme.bodySmall,
                            ),
                            SwitchListTile(
                              contentPadding: EdgeInsets.zero,
                              title: Text(
                                tr('Use the same name on both bands'),
                              ),
                              subtitle: Text(
                                tr(
                                  'On: customers see one Wi-Fi network and roam between bands. '
                                  'Off: give the second band its own name.',
                                ),
                              ),
                              value: _mergeSecondBandSsid,
                              onChanged: (value) =>
                                  setState(() => _mergeSecondBandSsid = value),
                            ),
                            if (!_mergeSecondBandSsid)
                              TextFormField(
                                controller: _secondBandSsidController,
                                decoration: InputDecoration(
                                  labelText: tr('Second band Wi-Fi name'),
                                ),
                                maxLength: 32,
                              ),
                          ],
                        ),
                      ),
                    ),
                  ],
                  const SizedBox(height: 8),
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(
                      tr('Also set up a management Wi-Fi fallback'),
                    ),
                    subtitle: Text(
                      tr(
                        'A second, password-protected network you can use to reach this '
                        'router if its wired management port ever has an issue.',
                      ),
                    ),
                    value: _enableMgmtWifi,
                    onChanged: (value) => setState(() {
                      _enableMgmtWifi = value;
                      // Same self-heal as _enableBuiltinWifi above -- this
                      // toggle hides "Wi-Fi-only management" too.
                      if (!value) _skipWiredMgmtPort = false;
                    }),
                  ),
                  if (_enableMgmtWifi) ...[
                    TextFormField(
                      controller: _mgmtSsidController,
                      decoration: InputDecoration(
                        labelText: tr('Management Wi-Fi name'),
                      ),
                      maxLength: 32,
                    ),
                    const SizedBox(height: 8),
                    TextFormField(
                      controller: _mgmtPasswordController,
                      decoration: InputDecoration(
                        labelText: tr('Management Wi-Fi password'),
                        suffixIcon: IconButton(
                          icon: const Icon(Icons.refresh),
                          tooltip: tr('Generate a new password'),
                          onPressed: () => setState(
                            () => _mgmtPasswordController.text =
                                _generatePassword(),
                          ),
                        ),
                      ),
                    ),
                    const SizedBox(height: 8),
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(tr('Wi-Fi-only management')),
                      subtitle: Text(
                        tr(
                          'Frees the wired management port -- you reach this router over '
                          'the management Wi-Fi above instead. If that radio ever fails, '
                          'there\'s no wired fallback short of a factory reset.',
                        ),
                      ),
                      value: _skipWiredMgmtPort,
                      onChanged: (value) => setState(() {
                        _skipWiredMgmtPort = value;
                        if (value) _piPort = null;
                      }),
                    ),
                  ],
                ],
              ] else
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Text(
                      tr(
                        'No built-in wireless radio was detected on this router -- if customers '
                        'need Wi-Fi, connect an external access point to the trunk port above.',
                      ),
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                  ),
                ),
              const SizedBox(height: 24),
              _AdditionalNetworksSection(
                ports: hardware.ports.map((p) => p.name).toList(),
                enableLan: _enableLan,
                enableStaff: _enableStaff,
                enablePos: _enablePos,
                enablePppoe: _enablePppoe,
                onLanChanged: (v) => setState(() => _enableLan = v),
                onStaffChanged: (v) => setState(() => _enableStaff = v),
                onPosChanged: (v) => setState(() => _enablePos = v),
                onPppoeChanged: (v) => setState(() => _enablePppoe = v),
                extraLanPorts: _extraLanPorts,
                extraStaffPorts: _extraStaffPorts,
                extraPosPorts: _extraPosPorts,
                extraPppoePorts: _extraPppoePorts,
                onToggleExtraPort: _toggleExtraPort,
              ),
              if (_enablePos && _enableBuiltinWifi) ...[
                const SizedBox(height: 8),
                TextFormField(
                  controller: _posSsidController,
                  decoration: InputDecoration(
                    labelText: tr('POS Wi-Fi name'),
                  ),
                  maxLength: 32,
                ),
                const SizedBox(height: 8),
                TextFormField(
                  controller: _posPasswordController,
                  decoration: InputDecoration(
                    labelText: tr('POS Wi-Fi password'),
                    helperText: tr(
                      'Only registered POS devices get internet, even with the password.',
                    ),
                    suffixIcon: IconButton(
                      icon: const Icon(Icons.refresh),
                      tooltip: tr('Generate a new password'),
                      onPressed: () => setState(
                        () => _posPasswordController.text = _generatePassword(
                          offset: 5,
                        ),
                      ),
                    ),
                  ),
                ),
              ],
              if (_error != null) ...[
                const SizedBox(height: 16),
                Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              ],
              const SizedBox(height: 24),
              ElevatedButton(
                onPressed: _submitting ? null : _submit,
                child: _submitting
                    ? const SizedBox(
                        height: 20,
                        width: 20,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Colors.white,
                        ),
                      )
                    : Text(tr('Create router & continue')),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _PortDropdown extends StatelessWidget {
  const _PortDropdown({
    required this.label,
    required this.value,
    required this.options,
    required this.onChanged,
  });

  final String label;
  final String? value;
  final List<String> options;
  final ValueChanged<String?> onChanged;

  @override
  Widget build(BuildContext context) {
    // The currently-selected value for THIS picker is always a valid menu
    // item even though _availableFor() excludes every OTHER role's
    // selection -- it always re-includes whatever this picker itself is
    // currently set to.
    return DropdownButtonFormField<String>(
      initialValue: value,
      decoration: InputDecoration(labelText: label),
      items: options
          .map((name) => DropdownMenuItem(value: name, child: Text(name)))
          .toList(),
      onChanged: onChanged,
    );
  }
}

/// 2026-12-11, direct live report: "on the mobile app, i notice it's
/// missing in the last setup" -- mirrors the web wizard's own Features
/// step toggles (LAN / Staff & Management Wi-Fi / POS / PPPoE), gated the
/// same way by routerProvisioningFeaturesProvider (the mobile sibling of
/// RoutersIndex::render()'s planFeatures array): a toggle this tenant's
/// plan doesn't include simply isn't shown, rather than offered and then
/// rejected by RouterManagementService::create() on submit.
class _AdditionalNetworksSection extends ConsumerWidget {
  const _AdditionalNetworksSection({
    required this.ports,
    required this.enableLan,
    required this.enableStaff,
    required this.enablePos,
    required this.enablePppoe,
    required this.onLanChanged,
    required this.onStaffChanged,
    required this.onPosChanged,
    required this.onPppoeChanged,
    required this.extraLanPorts,
    required this.extraStaffPorts,
    required this.extraPosPorts,
    required this.extraPppoePorts,
    required this.onToggleExtraPort,
  });

  final List<String> ports;
  final bool enableLan;
  final bool enableStaff;
  final bool enablePos;
  final bool enablePppoe;
  final ValueChanged<bool> onLanChanged;
  final ValueChanged<bool> onStaffChanged;
  final ValueChanged<bool> onPosChanged;
  final ValueChanged<bool> onPppoeChanged;

  // "when a feature is checked it should appear to be mapped to a port
  // before proceeding" (2026-12-13) -- each network's own currently
  // assigned ports, plus a shared toggle callback (the parent owns the
  // cross-role conflict check via _allAssignedPorts()).
  final Set<String> extraLanPorts;
  final Set<String> extraStaffPorts;
  final Set<String> extraPosPorts;
  final Set<String> extraPppoePorts;
  final void Function(Set<String> assigned, String portName, bool selected)
  onToggleExtraPort;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final featuresAsync = ref.watch(routerProvisioningFeaturesProvider);

    return featuresAsync.when(
      loading: () => const SizedBox(
        height: 24,
        width: 24,
        child: CircularProgressIndicator(strokeWidth: 2),
      ),
      // fetchPlanFeatures() itself fails open (returns allAllowed()), so
      // this branch is unreachable in practice -- kept only because
      // AsyncValue.when() requires it.
      error: (_, _) =>
          _networks(context, RouterProvisioningFeatures.allAllowed()),
      data: (features) => _networks(context, features),
    );
  }

  Widget _networks(BuildContext context, RouterProvisioningFeatures features) {
    final anyHidden =
        !features.lan ||
        !features.staffWifi ||
        !features.pos ||
        !features.pppoe;

    if (!features.lan &&
        !features.staffWifi &&
        !features.pos &&
        !features.pppoe) {
      return const SizedBox.shrink();
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          tr('Additional networks (optional)'),
          style: TextStyle(fontWeight: FontWeight.w600),
        ),
        if (anyHidden)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text(
              tr(
                'Some networks aren\'t included in this router\'s current plan.',
              ),
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ),
        if (features.lan) ...[
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('LAN'),
            subtitle: Text(
              tr(
                'A wired network for other routers/devices to plug straight into.',
              ),
            ),
            value: enableLan,
            onChanged: onLanChanged,
          ),
          if (enableLan)
            _ExtraPortsPicker(
              keyPrefix: 'lan',
              ports: ports,
              assigned: extraLanPorts,
              onToggle: onToggleExtraPort,
            ),
        ],
        if (features.staffWifi) ...[
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: Text(tr('Staff & Management network')),
            subtitle: Text(
              tr(
                'A separate, trusted-device-only network for staff and management access.',
              ),
            ),
            value: enableStaff,
            onChanged: onStaffChanged,
          ),
          if (enableStaff)
            _ExtraPortsPicker(
              keyPrefix: 'staff',
              ports: ports,
              assigned: extraStaffPorts,
              onToggle: onToggleExtraPort,
            ),
        ],
        if (features.pos) ...[
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('POS'),
            subtitle: Text(
              tr(
                'A registered-devices-only network for point-of-sale terminals.',
              ),
            ),
            value: enablePos,
            onChanged: onPosChanged,
          ),
          if (enablePos)
            _ExtraPortsPicker(
              keyPrefix: 'pos',
              ports: ports,
              assigned: extraPosPorts,
              onToggle: onToggleExtraPort,
            ),
        ],
        if (features.pppoe) ...[
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('PPPoE'),
            subtitle: Text(
              tr(
                'Wired dial-in subscribers, authenticated the same way as hotspot customers.',
              ),
            ),
            value: enablePppoe,
            onChanged: onPppoeChanged,
          ),
          if (enablePppoe)
            _ExtraPortsPicker(
              keyPrefix: 'pppoe',
              ports: ports,
              assigned: extraPppoePorts,
              onToggle: onToggleExtraPort,
            ),
        ],
      ],
    );
  }
}

/// Shown right under a just-enabled network's own toggle -- the direct
/// answer to "when a feature is checked it should appear to be mapped to
/// a port before proceeding." A port already assigned to another role
/// (WAN/trunk/management, the customer hotspot, or a different one of
/// these four) still renders its own chip here, just can't be selected
/// into *this* set too -- onToggle (WifiAndPortsScreen._toggleExtraPort)
/// is what actually refuses the cross-role conflict.
class _ExtraPortsPicker extends StatelessWidget {
  const _ExtraPortsPicker({
    required this.keyPrefix,
    required this.ports,
    required this.assigned,
    required this.onToggle,
    this.optionalLabel,
  });

  /// Set for an optional picker (extra trunk ports): shown instead of the
  /// red "pick at least one port" prompt.
  final String? optionalLabel;

  /// Disambiguates this picker's chips from every other port-picker on
  /// the same screen (the hotspot-extra-ports chips, and the other three
  /// of these four) that would otherwise share identical FilterChip
  /// labels -- 'lan'/'staff'/'pos'/'pppoe'.
  final String keyPrefix;
  final List<String> ports;
  final Set<String> assigned;
  final void Function(Set<String> assigned, String portName, bool selected)
  onToggle;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            optionalLabel ??
                (assigned.isEmpty
                    ? tr('Pick at least one port for this network')
                    : tr('Port(s) assigned')),
            style: Theme.of(context).textTheme.bodySmall?.copyWith(
              color: assigned.isEmpty && optionalLabel == null
                  ? Theme.of(context).colorScheme.error
                  : null,
            ),
          ),
          const SizedBox(height: 4),
          Wrap(
            spacing: 8,
            children: ports
                .map(
                  (port) => FilterChip(
                    key: Key('extra_port_chip_${keyPrefix}_$port'),
                    label: Text(port),
                    selected: assigned.contains(port),
                    onSelected: (selected) =>
                        onToggle(assigned, port, selected),
                  ),
                )
                .toList(),
          ),
        ],
      ),
    );
  }
}

/// Phase 2 (2026-12-18): when the detected board is in the super-admin
/// router catalog, show its photo and any model-specific warnings before
/// setup pushes anything. Renders nothing for an unlisted model or a
/// failed lookup.
class _CatalogMatchCard extends ConsumerStatefulWidget {
  const _CatalogMatchCard({required this.boardName});

  final String boardName;

  @override
  ConsumerState<_CatalogMatchCard> createState() => _CatalogMatchCardState();
}

class _CatalogMatchCardState extends ConsumerState<_CatalogMatchCard> {
  late final Future<RouterCatalogMatch?> _future = ref
      .read(routerProvisioningRepositoryProvider)
      .fetchCatalogMatch(widget.boardName);

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<RouterCatalogMatch?>(
      future: _future,
      builder: (context, snapshot) {
        final match = snapshot.data;
        if (match == null) return const SizedBox.shrink();
        final theme = Theme.of(context);

        return Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (match.imageUrl != null) ...[
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Image.network(
                      match.imageUrl!,
                      width: 64,
                      height: 64,
                      fit: BoxFit.contain,
                      errorBuilder: (_, _, _) => const SizedBox(width: 64),
                    ),
                  ),
                  const SizedBox(width: 12),
                ],
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('Recognised: :name', {'name': match.name}),
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                      for (final warning in match.warnings)
                        Padding(
                          padding: const EdgeInsets.only(top: 4),
                          child: Row(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Icon(
                                Icons.info_outline,
                                size: 16,
                                color: theme.colorScheme.tertiary,
                              ),
                              const SizedBox(width: 6),
                              Expanded(
                                child: Text(
                                  warning,
                                  style: theme.textTheme.bodySmall,
                                ),
                              ),
                            ],
                          ),
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        );
      },
    );
  }
}
