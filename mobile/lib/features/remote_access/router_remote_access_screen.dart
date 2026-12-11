import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_credentials.dart';
import 'remote_access_repository.dart';

/// Shows the router's tunnel IP(s) plus a dedicated, read-only RouterOS
/// login for the admin's own Winbox/SSH/WebFig client, and a small form to
/// change the hotspot's broadcast SSID -- the one genuinely safe write this
/// feature offers (see RouterOsConnectionService::applySsid()'s docblock
/// for why this is pushed server-side rather than through the read-only
/// account).
///
/// This screen never establishes a connection to the router itself -- the
/// admin's own device still needs real network reachability to one of
/// these IPs (their own WireGuard connection, or being on-site) to
/// actually use the credentials shown here in their own Winbox/SSH/WebFig
/// client.
class RouterRemoteAccessScreen extends ConsumerStatefulWidget {
  const RouterRemoteAccessScreen({super.key, required this.router});

  final MikrotikRouter router;

  @override
  ConsumerState<RouterRemoteAccessScreen> createState() =>
      _RouterRemoteAccessScreenState();
}

class _RouterRemoteAccessScreenState
    extends ConsumerState<RouterRemoteAccessScreen> {
  late Future<RouterCredentials> _future;
  final _ssidController = TextEditingController();
  final _mgmtSsidController = TextEditingController();
  final _mgmtPasswordController = TextEditingController();
  bool _savingSsid = false;
  bool _savingMgmtSsid = false;
  bool _savingMgmtPassword = false;

  @override
  void initState() {
    super.initState();
    _future = ref
        .read(remoteAccessRepositoryProvider)
        .fetchCredentials(widget.router.id);
  }

  @override
  void dispose() {
    _ssidController.dispose();
    _mgmtSsidController.dispose();
    _mgmtPasswordController.dispose();
    super.dispose();
  }

  void _notify(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _copy(String label, String value) async {
    await Clipboard.setData(ClipboardData(text: value));
    _notify('$label copied to clipboard');
  }

  Future<void> _saveSsid() async {
    final ssid = _ssidController.text.trim();
    if (ssid.isEmpty) {
      _notify('Enter a Wi-Fi name first.');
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
            ? 'Wi-Fi name updated.'
            : (result['error'] as String? ??
                  'The router rejected this change.'),
      );
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _savingSsid = false);
    }
  }

  Future<void> _saveMgmtSsid() async {
    final ssid = _mgmtSsidController.text.trim();
    if (ssid.isEmpty) {
      _notify('Enter a Wi-Fi name first.');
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
            ? 'Management Wi-Fi name updated.'
            : (result['error'] as String? ??
                  'The router rejected this change.'),
      );
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _savingMgmtSsid = false);
    }
  }

  Future<void> _saveMgmtPassword() async {
    final password = _mgmtPasswordController.text.trim();
    if (password.length < 8) {
      _notify('Password must be at least 8 characters.');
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
            ? 'Management Wi-Fi password updated.'
            : (result['error'] as String? ??
                  'The router rejected this change.'),
      );
    } on ApiException catch (e) {
      _notify(e.displayMessage);
    } finally {
      if (mounted) setState(() => _savingMgmtPassword = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(widget.router.name)),
      body: FutureBuilder<RouterCredentials>(
        future: _future,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            final error = snapshot.error;
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Text(
                  error is ApiException
                      ? error.displayMessage
                      : 'Could not load credentials: $error',
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }

          final credentials = snapshot.data!;

          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              // Direct live report: wireguardIp/zerotierIp below are
              // internal-only -- a phone off that tunnel can never reach
              // them. This card only renders when the VPS-side SSH
              // port-forward is actually enabled for this router (see
              // RemoteSshForwardService on the backend) -- reachable
              // from any network, SSH only (Winbox/WebFig still need the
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
                              'SSH -- reachable from anywhere',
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
                          'No VPN needed -- this forwards through the platform\'s own server. Use the same username/password below.',
                          style: TextStyle(
                            color: Theme.of(context)
                                .colorScheme
                                .onPrimaryContainer,
                          ),
                        ),
                        const Divider(height: 24),
                        _CredentialRow(
                          label: 'Host',
                          value: credentials.publicSshHost!,
                          onCopy: () =>
                              _copy('Host', credentials.publicSshHost!),
                        ),
                        _CredentialRow(
                          label: 'Port',
                          value: '${credentials.publicSshPort}',
                          onCopy: () =>
                              _copy('Port', '${credentials.publicSshPort}'),
                        ),
                        // Confirmed live (2026-12-08): the ready-to-run
                        // command, not just the separate host/port fields --
                        // one tap/copy, paste straight into a terminal.
                        _CredentialRow(
                          label: 'Command',
                          value:
                              'ssh ${credentials.username}@${credentials.publicSshHost} -p ${credentials.publicSshPort}',
                          onCopy: () => _copy(
                            'Command',
                            'ssh ${credentials.username}@${credentials.publicSshHost} -p ${credentials.publicSshPort}',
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
                        children: const [
                          Icon(Icons.visibility_outlined, size: 20),
                          SizedBox(width: 8),
                          Text(
                            'Read-only login',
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
                          label: 'IP (WireGuard)',
                          value: credentials.wireguardIp!,
                          onCopy: () => _copy('IP', credentials.wireguardIp!),
                        ),
                      if (credentials.zerotierIp != null)
                        _CredentialRow(
                          label: 'IP (ZeroTier)',
                          value: credentials.zerotierIp!,
                          onCopy: () => _copy('IP', credentials.zerotierIp!),
                        ),
                      _CredentialRow(
                        label: 'Winbox port',
                        value: '${credentials.winboxPort}',
                        onCopy: () =>
                            _copy('Port', '${credentials.winboxPort}'),
                      ),
                      _CredentialRow(
                        label: 'SSH port',
                        value: '${credentials.sshPort}',
                        onCopy: () => _copy('Port', '${credentials.sshPort}'),
                      ),
                      _CredentialRow(
                        label: 'Username',
                        value: credentials.username,
                        onCopy: () => _copy('Username', credentials.username),
                      ),
                      _CredentialRow(
                        label: 'Password',
                        value: credentials.password,
                        onCopy: () => _copy('Password', credentials.password),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 16),
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Change Wi-Fi name',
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
                          'Updates the hotspot\'s broadcast SSID directly -- no Winbox needed.',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                        const SizedBox(height: 12),
                        TextField(
                          controller: _ssidController,
                          maxLength: 32,
                          decoration: const InputDecoration(
                            labelText: 'New Wi-Fi name',
                            border: OutlineInputBorder(),
                          ),
                        ),
                        const SizedBox(height: 8),
                        SizedBox(
                          width: double.infinity,
                          child: FilledButton(
                            onPressed: _savingSsid ? null : _saveSsid,
                            child: _savingSsid
                                ? const SizedBox(
                                    width: 18,
                                    height: 18,
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2,
                                    ),
                                  )
                                : const Text('Save'),
                          ),
                        ),
                      ] else
                        Text(
                          'This router has no built-in Wi-Fi radio enabled, so there\'s no SSID to change here.',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                    ],
                  ),
                ),
              ),
              if (widget.router.hasMgmtWifi) ...[
                const SizedBox(height: 16),
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'Change management Wi-Fi',
                          style: TextStyle(fontWeight: FontWeight.bold),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          'Your own fallback network for reaching this router -- not the customer '
                          'hotspot.',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                        const SizedBox(height: 12),
                        TextField(
                          controller: _mgmtSsidController,
                          maxLength: 32,
                          decoration: const InputDecoration(
                            labelText: 'New management Wi-Fi name',
                            border: OutlineInputBorder(),
                          ),
                        ),
                        const SizedBox(height: 8),
                        SizedBox(
                          width: double.infinity,
                          child: FilledButton(
                            onPressed:
                                _savingMgmtSsid ? null : _saveMgmtSsid,
                            child: _savingMgmtSsid
                                ? const SizedBox(
                                    width: 18,
                                    height: 18,
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2,
                                    ),
                                  )
                                : const Text('Save name'),
                          ),
                        ),
                        const Divider(height: 24),
                        TextField(
                          controller: _mgmtPasswordController,
                          decoration: const InputDecoration(
                            labelText: 'New management Wi-Fi password',
                            helperText: 'At least 8 characters.',
                            border: OutlineInputBorder(),
                          ),
                        ),
                        const SizedBox(height: 8),
                        SizedBox(
                          width: double.infinity,
                          child: FilledButton(
                            onPressed: _savingMgmtPassword
                                ? null
                                : _saveMgmtPassword,
                            child: _savingMgmtPassword
                                ? const SizedBox(
                                    width: 18,
                                    height: 18,
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2,
                                    ),
                                  )
                                : const Text('Save password'),
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ],
            ],
          );
        },
      ),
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
            tooltip: 'Copy $label',
            onPressed: onCopy,
          ),
        ],
      ),
    );
  }
}
