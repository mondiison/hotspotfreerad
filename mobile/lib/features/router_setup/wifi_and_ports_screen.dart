import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/detected_router_hardware.dart';
import '../../models/mikrotik_router.dart';
import 'provisioning_screen.dart';
import 'router_provisioning_providers.dart';
import 'router_provisioning_repository.dart';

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
  });

  final int shopId;
  final String name;
  final String tunnelMode;
  final String routerAdminPassword;
  final DetectedRouterHardware hardware;

  @override
  ConsumerState<WifiAndPortsScreen> createState() => _WifiAndPortsScreenState();
}

class _WifiAndPortsScreenState extends ConsumerState<WifiAndPortsScreen> {
  late String? _wan1Port;
  late String? _trunkPort;
  late String? _piPort;
  late Set<String> _extraHotspotPorts;

  late bool _enableBuiltinWifi;
  final _hotspotSsidController = TextEditingController(text: 'MMS Hotspot');
  bool _enableMgmtWifi = true;
  final _mgmtSsidController = TextEditingController(text: 'MMS Mgmt');
  final _mgmtPasswordController = TextEditingController();

  // 2026-12-11, direct live report: "on the mobile app, i notice it's
  // missing in the last setup" -- these four optional networks were never
  // reachable from this wizard at all. All start off; routerProvisioningFeaturesProvider
  // below decides which toggles actually render.
  bool _enableLan = false;
  bool _enableStaff = false;
  bool _enablePos = false;
  bool _enablePppoe = false;

  bool _submitting = false;
  String? _error;

  @override
  void initState() {
    super.initState();

    final names = widget.hardware.ports.map((p) => p.name).toList();
    _wan1Port = _pick(names, 0);
    _trunkPort = _pick(names, 1);
    _piPort = _pick(names, 2);
    final fourth = _pick(names, 3);
    _extraHotspotPorts = fourth != null ? {fourth} : {};

    _enableBuiltinWifi = widget.hardware.hasBuiltinWireless;
    _mgmtPasswordController.text = _generatePassword();
  }

  @override
  void dispose() {
    _hotspotSsidController.dispose();
    _mgmtSsidController.dispose();
    _mgmtPasswordController.dispose();
    super.dispose();
  }

  String? _pick(List<String> names, int index) =>
      index < names.length ? names[index] : null;

  String _generatePassword() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    final random = DateTime.now().microsecondsSinceEpoch;
    return List.generate(
      12,
      (i) => chars[(random + i * 37) % chars.length],
    ).join();
  }

  /// Every detected port name minus whichever single-select role(s) are
  /// currently claiming one, so a dropdown never offers a port another
  /// role already has.
  List<String> _availableFor(String? excludingCurrent) {
    final taken = {_wan1Port, _trunkPort, _piPort, ..._extraHotspotPorts}
      ..remove(excludingCurrent);

    return widget.hardware.ports
        .map((p) => p.name)
        .where((name) => name == excludingCurrent || !taken.contains(name))
        .toList();
  }

  Future<void> _submit() async {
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
            hotspotSsid: _enableBuiltinWifi
                ? _hotspotSsidController.text.trim()
                : null,
            wan1Port: _wan1Port,
            trunkPort: _trunkPort,
            piPort: _piPort,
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
          );

      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => ProvisioningScreen(
            provisioningResult: result,
            routerAdminPassword: widget.routerAdminPassword,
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
      appBar: AppBar(title: const Text('Set up ports & Wi-Fi')),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Text(
                'Step 4 of 5 -- confirm what we found',
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              const SizedBox(height: 8),
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        '${hardware.boardName} (RouterOS ${hardware.version})',
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                      Text(
                        '${hardware.ports.length} Ethernet port(s) found'
                        '${hardware.hasBuiltinWireless ? ' • built-in wireless radio detected' : ' • no built-in wireless radio'}',
                      ),
                      if (hasSwitchChip) ...[
                        const SizedBox(height: 6),
                        Text(
                          'Some ports share a hardware switch chip -- avoid manually removing/'
                          're-adding bridge ports on this router later, since that can silently '
                          'break other ports.',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ],
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 20),
              const Text(
                'Port roles',
                style: TextStyle(fontWeight: FontWeight.w600),
              ),
              const SizedBox(height: 8),
              _PortDropdown(
                label: 'Internet / WAN port',
                value: _wan1Port,
                options: _availableFor(_wan1Port),
                onChanged: (v) => setState(() => _wan1Port = v),
              ),
              const SizedBox(height: 12),
              _PortDropdown(
                label: 'Trunk / external AP uplink port',
                value: _trunkPort,
                options: _availableFor(_trunkPort),
                onChanged: (v) => setState(() => _trunkPort = v),
              ),
              const SizedBox(height: 12),
              _PortDropdown(
                label: 'Management port (this phone\'s own tunnel)',
                value: _piPort,
                options: _availableFor(_piPort),
                onChanged: (v) => setState(() => _piPort = v),
              ),
              const SizedBox(height: 12),
              Text(
                'Extra wired hotspot port(s) -- optional',
                style: Theme.of(context).textTheme.bodySmall,
              ),
              Wrap(
                spacing: 8,
                children: hardware.ports
                    .map(
                      (port) => FilterChip(
                        label: Text(port.name),
                        selected: _extraHotspotPorts.contains(port.name),
                        onSelected: (selected) => setState(() {
                          final taken = {_wan1Port, _trunkPort, _piPort};
                          if (selected && !taken.contains(port.name)) {
                            _extraHotspotPorts.add(port.name);
                          } else {
                            _extraHotspotPorts.remove(port.name);
                          }
                        }),
                      ),
                    )
                    .toList(),
              ),
              const SizedBox(height: 24),
              if (hardware.hasBuiltinWireless) ...[
                const Text(
                  'Customer hotspot Wi-Fi',
                  style: TextStyle(fontWeight: FontWeight.w600),
                ),
                const SizedBox(height: 8),
                SwitchListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('Turn on the wireless radio for customers'),
                  value: _enableBuiltinWifi,
                  onChanged: (value) =>
                      setState(() => _enableBuiltinWifi = value),
                ),
                if (_enableBuiltinWifi) ...[
                  TextFormField(
                    controller: _hotspotSsidController,
                    decoration: const InputDecoration(
                      labelText: 'Wi-Fi network name customers will see',
                      border: OutlineInputBorder(),
                    ),
                    maxLength: 32,
                  ),
                  const SizedBox(height: 8),
                  SwitchListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text(
                      'Also set up a management Wi-Fi fallback',
                    ),
                    subtitle: const Text(
                      'A second, password-protected network you can use to reach this '
                      'router if its wired management port ever has an issue.',
                    ),
                    value: _enableMgmtWifi,
                    onChanged: (value) =>
                        setState(() => _enableMgmtWifi = value),
                  ),
                  if (_enableMgmtWifi) ...[
                    TextFormField(
                      controller: _mgmtSsidController,
                      decoration: const InputDecoration(
                        labelText: 'Management Wi-Fi name',
                        border: OutlineInputBorder(),
                      ),
                      maxLength: 32,
                    ),
                    const SizedBox(height: 8),
                    TextFormField(
                      controller: _mgmtPasswordController,
                      decoration: InputDecoration(
                        labelText: 'Management Wi-Fi password',
                        border: const OutlineInputBorder(),
                        suffixIcon: IconButton(
                          icon: const Icon(Icons.refresh),
                          tooltip: 'Generate a new password',
                          onPressed: () => setState(
                            () => _mgmtPasswordController.text =
                                _generatePassword(),
                          ),
                        ),
                      ),
                    ),
                  ],
                ],
              ] else
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Text(
                      'No built-in wireless radio was detected on this router -- if customers '
                      'need Wi-Fi, connect an external access point to the trunk port above.',
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                  ),
                ),
              const SizedBox(height: 24),
              _AdditionalNetworksSection(
                enableLan: _enableLan,
                enableStaff: _enableStaff,
                enablePos: _enablePos,
                enablePppoe: _enablePppoe,
                onLanChanged: (v) => setState(() => _enableLan = v),
                onStaffChanged: (v) => setState(() => _enableStaff = v),
                onPosChanged: (v) => setState(() => _enablePos = v),
                onPppoeChanged: (v) => setState(() => _enablePppoe = v),
              ),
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
                    : const Text('Create router & continue'),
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
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
      ),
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
    required this.enableLan,
    required this.enableStaff,
    required this.enablePos,
    required this.enablePppoe,
    required this.onLanChanged,
    required this.onStaffChanged,
    required this.onPosChanged,
    required this.onPppoeChanged,
  });

  final bool enableLan;
  final bool enableStaff;
  final bool enablePos;
  final bool enablePppoe;
  final ValueChanged<bool> onLanChanged;
  final ValueChanged<bool> onStaffChanged;
  final ValueChanged<bool> onPosChanged;
  final ValueChanged<bool> onPppoeChanged;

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
        const Text(
          'Additional networks (optional)',
          style: TextStyle(fontWeight: FontWeight.w600),
        ),
        if (anyHidden)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text(
              'Some networks aren\'t included in this router\'s current plan.',
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ),
        if (features.lan)
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('LAN'),
            subtitle: const Text(
              'A wired network for other routers/devices to plug straight into.',
            ),
            value: enableLan,
            onChanged: onLanChanged,
          ),
        if (features.staffWifi)
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('Staff & Management network'),
            subtitle: const Text(
              'A separate, trusted-device-only network for staff and management access.',
            ),
            value: enableStaff,
            onChanged: onStaffChanged,
          ),
        if (features.pos)
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('POS'),
            subtitle: const Text(
              'A registered-devices-only network for point-of-sale terminals.',
            ),
            value: enablePos,
            onChanged: onPosChanged,
          ),
        if (features.pppoe)
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('PPPoE'),
            subtitle: const Text(
              'Wired dial-in subscribers, authenticated the same way as hotspot customers.',
            ),
            value: enablePppoe,
            onChanged: onPppoeChanged,
          ),
      ],
    );
  }
}
