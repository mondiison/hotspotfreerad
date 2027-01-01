import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_credentials.dart';
import 'remote_access_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// 2026-12-11, direct request ("no router details expose to clients or
/// tenants, they only see the basic settings that concerns the router
/// setup, ssid management"): the raw tunnel IP + read-only Winbox/SSH/
/// WebFig login is now shown only to super_admin -- removed entirely on
/// the backend for Client (Api\Client\RouterController no longer has a
/// credentials() method at all) and gated `abort_unless(isSuperAdmin)` on
/// the operator side (Api\RouterConsoleController::credentials()). Every
/// other role sees only the SSID/password management cards below, which
/// stay available to everyone -- a router's broadcast Wi-Fi name/password
/// is "basic settings," not a technical/security-sensitive detail the way
/// a raw RouterOS login is.
///
/// Fetching credentials only happens for a super_admin viewer -- a
/// tenant_admin/Client never even attempts the (now-forbidden, or
/// nonexistent) network call.
class RouterRemoteAccessScreen extends ConsumerStatefulWidget {
  const RouterRemoteAccessScreen({super.key, required this.router});

  final MikrotikRouter router;

  @override
  ConsumerState<RouterRemoteAccessScreen> createState() =>
      _RouterRemoteAccessScreenState();
}

class _RouterRemoteAccessScreenState
    extends ConsumerState<RouterRemoteAccessScreen> {
  Future<RouterCredentials>? _credentialsFuture;
  final _ssidController = TextEditingController();
  final _mgmtSsidController = TextEditingController();
  final _mgmtPasswordController = TextEditingController();
  bool _savingSsid = false;
  bool _savingMgmtSsid = false;
  bool _savingMgmtPassword = false;
  final _posSsidController = TextEditingController();
  final _posPasswordController = TextEditingController();
  bool _savingPosSsid = false;
  bool _savingPosPassword = false;
  late bool _preventTethering = widget.router.preventTethering;
  bool _savingTethering = false;

  Future<void> _toggleTethering(bool enabled) async {
    setState(() {
      _savingTethering = true;
      _preventTethering = enabled;
    });
    try {
      final result = await ref
          .read(remoteAccessRepositoryProvider)
          .updateAntiTethering(widget.router.id, enabled);
      _notify(result['message'] as String? ?? tr('Saved.'));
    } on ApiException catch (e) {
      setState(() => _preventTethering = !enabled);
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _savingTethering = false);
    }
  }

  @override
  void initState() {
    super.initState();
    if (ref.read(authControllerProvider).user?.isSuperAdmin ?? false) {
      _credentialsFuture = ref
          .read(remoteAccessRepositoryProvider)
          .fetchCredentials(widget.router.id);
    }
    // Direct live report: "the text field should display the current
    // name of the wireless interface, currently is blank" -- these are
    // RouterResource's own hotspot_ssid/mgmt_wifi_ssid fields (see that
    // resource's own docblock), already included in the router list
    // response this screen was built from, just never read here before.
    _ssidController.text = widget.router.hotspotSsid ?? '';
    _mgmtSsidController.text = widget.router.mgmtWifiSsid ?? '';
    _posSsidController.text = widget.router.posSsid ?? '';
  }

  @override
  void dispose() {
    _ssidController.dispose();
    _mgmtSsidController.dispose();
    _mgmtPasswordController.dispose();
    _posSsidController.dispose();
    _posPasswordController.dispose();
    super.dispose();
  }

  void _notify(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _copy(String label, String value) async {
    await Clipboard.setData(ClipboardData(text: value));
    _notify(tr(':label copied to clipboard', {'label': label}));
  }

  /// No response at all (statusCode null) almost always means this phone
  /// was on the router's own Wi-Fi: renaming it or changing its password
  /// disconnects every device on it, so the change was applied but the
  /// confirmation never arrived (live report, 2026-12-25).
  String _wifiChangeErrorMessage(ApiException e) => e.statusCode == null
      ? tr(
          'The change was sent, but the confirmation didn\x27t arrive. If this phone is on this router\x27s Wi-Fi, the change disconnected it: reconnect with the new name or password to confirm.',
        )
      : e.displayMessage;

  Future<void> _saveSsid() async {
    final ssid = _ssidController.text.trim();
    if (ssid.isEmpty) {
      _notify(tr('Enter a Wi-Fi name first.'));
      return;
    }

    setState(() => _savingSsid = true);
    try {
      final result = await ref
          .read(remoteAccessRepositoryProvider)
          .updateSsid(widget.router.id, ssid);
      final success = result['success'] as bool? ?? false;
      _notify(
        success
            ? tr('Wi-Fi name updated.')
            : (result['error'] as String? ??
                  tr('The router rejected this change.')),
      );
    } on ApiException catch (e) {
      _notify(_wifiChangeErrorMessage(e));
    } finally {
      if (mounted) setState(() => _savingSsid = false);
    }
  }

  Future<void> _saveMgmtSsid() async {
    final ssid = _mgmtSsidController.text.trim();
    if (ssid.isEmpty) {
      _notify(tr('Enter a Wi-Fi name first.'));
      return;
    }

    setState(() => _savingMgmtSsid = true);
    try {
      final result = await ref
          .read(remoteAccessRepositoryProvider)
          .updateMgmtSsid(widget.router.id, ssid);
      final success = result['success'] as bool? ?? false;
      _notify(
        success
            ? tr('Management Wi-Fi name updated.')
            : (result['error'] as String? ??
                  tr('The router rejected this change.')),
      );
    } on ApiException catch (e) {
      _notify(_wifiChangeErrorMessage(e));
    } finally {
      if (mounted) setState(() => _savingMgmtSsid = false);
    }
  }

  Future<void> _saveMgmtPassword() async {
    final password = _mgmtPasswordController.text.trim();
    if (password.length < 8) {
      _notify(tr('Password must be at least 8 characters.'));
      return;
    }

    setState(() => _savingMgmtPassword = true);
    try {
      final result = await ref
          .read(remoteAccessRepositoryProvider)
          .updateMgmtWifiPassword(widget.router.id, password);
      final success = result['success'] as bool? ?? false;
      _notify(
        success
            ? tr('Management Wi-Fi password updated.')
            : (result['error'] as String? ??
                  tr('The router rejected this change.')),
      );
    } on ApiException catch (e) {
      _notify(_wifiChangeErrorMessage(e));
    } finally {
      if (mounted) setState(() => _savingMgmtPassword = false);
    }
  }

  /// POS Wi-Fi name/password (2026-12-31) -- same flow as management.
  Future<void> _savePos({required bool password}) async {
    final value = (password ? _posPasswordController : _posSsidController).text
        .trim();
    if (password ? value.length < 8 : value.isEmpty) {
      _notify(
        password
            ? tr('Password must be at least 8 characters.')
            : tr('Enter a Wi-Fi name first.'),
      );
      return;
    }

    setState(
      () => password ? _savingPosPassword = true : _savingPosSsid = true,
    );
    try {
      final repository = ref.read(remoteAccessRepositoryProvider);
      final result = password
          ? await repository.updatePosWifiPassword(widget.router.id, value)
          : await repository.updatePosSsid(widget.router.id, value);
      final success = result['success'] as bool? ?? false;
      _notify(
        success
            ? (password
                  ? tr('POS Wi-Fi password updated.')
                  : tr('POS Wi-Fi name updated.'))
            : (result['error'] as String? ??
                  tr('The router rejected this change.')),
      );
    } on ApiException catch (e) {
      _notify(_wifiChangeErrorMessage(e));
    } catch (_) {
      _notify(tr('Something went wrong. Please try again.'));
    } finally {
      if (mounted) {
        setState(
          () => password ? _savingPosPassword = false : _savingPosSsid = false,
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    // 2026-12-11: this used to own its own Scaffold/AppBar as a
    // standalone pushed screen; it's now one tab of RouterDetailScreen
    // (the other being "Connected now"), so it's body-only -- the
    // Scaffold/AppBar/title live on the parent screen instead.
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (_credentialsFuture != null) ...[
          _CredentialsSection(future: _credentialsFuture!, onCopy: _copy),
          const SizedBox(height: 16),
        ],
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  tr('Change Wi-Fi name'),
                  style: TextStyle(fontWeight: FontWeight.bold),
                ),
                const SizedBox(height: 4),
                // Direct live report: this card was shown
                // unconditionally, even for a router with no
                // built-in Wi-Fi radio at all, matching the web
                // admin/Client pages' own enable_builtin_wifi gate
                // -- see RouterResource::has_builtin_wifi (server-
                // side, also enforced by both updateSsid()
                // controllers as defense in depth).
                if (widget.router.hasBuiltinWifi) ...[
                  Text(
                    tr(
                      'Updates the hotspot\'s broadcast SSID directly -- no Winbox needed.',
                    ),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  const SizedBox(height: 12),
                  _SsidField(
                    controller: _ssidController,
                    label: tr('Wi-Fi name'),
                    saving: _savingSsid,
                    onSave: _saveSsid,
                  ),
                ] else
                  Text(
                    tr(
                      'This router has no built-in Wi-Fi radio enabled, so there\'s no SSID to change here.',
                    ),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
              ],
            ),
          ),
        ),
        // Phase 5 (2026-12-18): tenant admins only (Clients have no
        // equivalent endpoint).
        if (!(ref.read(authControllerProvider).user?.isClient ?? true)) ...[
          const SizedBox(height: 16),
          Card(
            child: SwitchListTile(
              title: Text(tr('Stop hotspot sharing')),
              // Confirmed live 2026-12-19: with APs in router/NAT mode the AP
              // itself is the extra hop, so every customer loses internet.
              subtitle: Text(
                tr(
                  'Customers can\'t share their hotspot connection with other phones or laptops.\n\n'
                  'Only turn this on if customers connect directly to this router or through access points in bridge (AP) mode. '
                  'Access points in router/NAT mode will cut everyone off -- customers log in but get no internet.',
                ),
              ),
              isThreeLine: true,
              value: _preventTethering,
              onChanged: _savingTethering ? null : _toggleTethering,
            ),
          ),
        ],
        if (widget.router.hasMgmtWifi) ...[
          const SizedBox(height: 16),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Change management Wi-Fi'),
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    tr(
                      'Your own fallback network for reaching this router -- not the customer '
                      'hotspot.',
                    ),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  const SizedBox(height: 12),
                  _SsidField(
                    controller: _mgmtSsidController,
                    label: tr('Management Wi-Fi name'),
                    saving: _savingMgmtSsid,
                    onSave: _saveMgmtSsid,
                  ),
                  const Divider(height: 24),
                  _SsidField(
                    controller: _mgmtPasswordController,
                    label: tr('New management Wi-Fi password'),
                    helperText: tr('At least 8 characters.'),
                    obscureText: true,
                    maxLength: null,
                    saving: _savingMgmtPassword,
                    onSave: _saveMgmtPassword,
                  ),
                ],
              ),
            ),
          ),
        ],
        if (widget.router.hasPosWifi) ...[
          const SizedBox(height: 16),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Change POS Wi-Fi'),
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    tr(
                      'The network your POS terminals join. Only registered POS devices get '
                      'internet on it, even with the password.',
                    ),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  const SizedBox(height: 12),
                  _SsidField(
                    controller: _posSsidController,
                    label: tr('POS Wi-Fi name'),
                    saving: _savingPosSsid,
                    onSave: () => _savePos(password: false),
                  ),
                  const Divider(height: 24),
                  _SsidField(
                    controller: _posPasswordController,
                    label: tr('New POS Wi-Fi password'),
                    helperText: tr('At least 8 characters.'),
                    obscureText: true,
                    maxLength: null,
                    saving: _savingPosPassword,
                    onSave: () => _savePos(password: true),
                  ),
                ],
              ),
            ),
          ),
        ],
      ],
    );
  }
}

/// "the 3 save button does not look nice" (2026-12-11, direct report) --
/// replaces three stacked full-width FilledButtons (one per field) with
/// one consistent shape: the save action lives inline as the field's own
/// trailing icon, so each setting is a single compact row instead of a
/// field-plus-a-whole-separate-button-below-it pair. A saving field shows
/// a small spinner in exactly the icon's own spot rather than disabling
/// the whole card.
class _SsidField extends StatelessWidget {
  const _SsidField({
    required this.controller,
    required this.label,
    required this.saving,
    required this.onSave,
    this.helperText,
    this.obscureText = false,
    this.maxLength = 32,
  });

  final TextEditingController controller;
  final String label;
  final bool saving;
  final VoidCallback onSave;
  final String? helperText;
  final bool obscureText;
  final int? maxLength;

  @override
  Widget build(BuildContext context) {
    return TextField(
      controller: controller,
      maxLength: maxLength,
      obscureText: obscureText,
      decoration: InputDecoration(
        labelText: label,
        helperText: helperText,
        suffixIcon: saving
            ? const Padding(
                padding: EdgeInsets.all(12),
                child: SizedBox(
                  width: 20,
                  height: 20,
                  child: CircularProgressIndicator(strokeWidth: 2),
                ),
              )
            : IconButton(
                icon: const Icon(Icons.check_circle_outline),
                tooltip: tr('Save'),
                onPressed: onSave,
              ),
      ),
    );
  }
}

/// The raw-credentials reveal, super_admin-only (see the screen's own
/// docblock) -- extracted into its own widget purely so build() above
/// stays a flat ListView of independent cards rather than one giant
/// FutureBuilder wrapping everything, now that the SSID cards must render
/// unconditionally regardless of whether this section exists at all.
class _CredentialsSection extends StatelessWidget {
  const _CredentialsSection({required this.future, required this.onCopy});

  final Future<RouterCredentials> future;
  final Future<void> Function(String label, String value) onCopy;

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<RouterCredentials>(
      future: future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const Padding(
            padding: EdgeInsets.symmetric(vertical: 24),
            child: Center(child: CircularProgressIndicator()),
          );
        }
        if (snapshot.hasError) {
          final error = snapshot.error;
          return Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              error is ApiException
                  ? error.displayMessage
                  : tr('Could not load credentials: :error', {'error': error}),
              textAlign: TextAlign.center,
            ),
          );
        }

        final credentials = snapshot.data!;

        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            // Direct live report: wireguardIp/zerotierIp below are
            // internal-only -- a phone off that tunnel can never reach
            // them. This card only renders when the VPS-side SSH
            // port-forward is actually enabled for this router (see
            // RemoteSshForwardService on the backend) -- reachable from
            // any network, SSH only (Winbox/WebFig still need the
            // tunnel, shown further down).
            if (credentials.publicSshHost != null &&
                credentials.publicSshPort != null) ...[
              Card(
                color: Theme.of(context).colorScheme.primaryContainer,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Icon(
                            Icons.public,
                            size: 20,
                            color: Theme.of(context)
                                .colorScheme
                                .onPrimaryContainer,
                          ),
                          const SizedBox(width: 8),
                          Text(
                            tr('SSH -- reachable from anywhere'),
                            style: TextStyle(
                              fontWeight: FontWeight.bold,
                              color: Theme.of(context)
                                  .colorScheme
                                  .onPrimaryContainer,
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        tr(
                          'No VPN needed -- this forwards through the platform\'s own server. Use the same username/password below.',
                        ),
                        style: TextStyle(
                          color: Theme.of(context)
                              .colorScheme
                              .onPrimaryContainer,
                        ),
                      ),
                      const Divider(height: 24),
                      _CredentialRow(
                        label: tr('Host'),
                        value: credentials.publicSshHost!,
                        onCopy: () =>
                            onCopy(tr('Host'), credentials.publicSshHost!),
                      ),
                      _CredentialRow(
                        label: tr('Port'),
                        value: '${credentials.publicSshPort}',
                        onCopy: () =>
                            onCopy(tr('Port'), '${credentials.publicSshPort}'),
                      ),
                      // Confirmed live (2026-12-08): the ready-to-run
                      // command, not just the separate host/port fields --
                      // one tap/copy, paste straight into a terminal.
                      _CredentialRow(
                        label: tr('Command'),
                        value:
                            'ssh ${credentials.username}@${credentials.publicSshHost} -p ${credentials.publicSshPort}',
                        onCopy: () => onCopy(
                          tr('Command'),
                          tr('ssh :username@:publicSshHost -p :publicSshPort', {
                            'username': credentials.username,
                            'publicSshHost': credentials.publicSshHost,
                            'publicSshPort': credentials.publicSshPort,
                          }),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 16),
            ],
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Icon(Icons.visibility_outlined, size: 20),
                        SizedBox(width: 8),
                        Text(
                          tr('Read-only login'),
                          style: TextStyle(fontWeight: FontWeight.bold),
                        ),
                      ],
                    ),
                    const SizedBox(height: 4),
                    Text(
                      credentials.note,
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                    const Divider(height: 24),
                    if (credentials.wireguardIp != null)
                      _CredentialRow(
                        label: tr('IP (WireGuard)'),
                        value: credentials.wireguardIp!,
                        onCopy: () => onCopy('IP', credentials.wireguardIp!),
                      ),
                    if (credentials.zerotierIp != null)
                      _CredentialRow(
                        label: tr('IP (ZeroTier)'),
                        value: credentials.zerotierIp!,
                        onCopy: () => onCopy('IP', credentials.zerotierIp!),
                      ),
                    _CredentialRow(
                      label: tr('Winbox port'),
                      value: '${credentials.winboxPort}',
                      onCopy: () =>
                          onCopy(tr('Port'), '${credentials.winboxPort}'),
                    ),
                    _CredentialRow(
                      label: tr('SSH port'),
                      value: '${credentials.sshPort}',
                      onCopy: () =>
                          onCopy(tr('Port'), '${credentials.sshPort}'),
                    ),
                    _CredentialRow(
                      label: tr('Username'),
                      value: credentials.username,
                      onCopy: () =>
                          onCopy(tr('Username'), credentials.username),
                    ),
                    _CredentialRow(
                      label: tr('Password'),
                      value: credentials.password,
                      onCopy: () =>
                          onCopy(tr('Password'), credentials.password),
                    ),
                  ],
                ),
              ),
            ),
          ],
        );
      },
    );
  }
}

class _CredentialRow extends StatelessWidget {
  const _CredentialRow({
    required this.label,
    required this.value,
    required this.onCopy,
  });

  final String label;
  final String value;
  final VoidCallback onCopy;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        children: [
          SizedBox(
            width: 110,
            child: Text(label, style: Theme.of(context).textTheme.bodySmall),
          ),
          Expanded(
            child: SelectableText(
              value,
              style: const TextStyle(fontFamily: 'monospace'),
            ),
          ),
          IconButton(
            icon: const Icon(Icons.copy, size: 18),
            tooltip: tr('Copy :label', {'label': label}),
            onPressed: onCopy,
          ),
        ],
      ),
    );
  }
}
