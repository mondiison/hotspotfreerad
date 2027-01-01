import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:printing/printing.dart';

import '../../api/api_client.dart';
import '../../models/mikrotik_router.dart';
import '../../models/router_network_doc.dart';
import 'remote_access_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Super-admin-only router documentation: a port faceplate, networks
/// (VLANs) with access/trunk ports, a port table, Wi-Fi networks, a live
/// check against the router and a PDF to share.
final routerNetworkDocProvider = FutureProvider.autoDispose
    .family<RouterNetworkDoc, int>((ref, routerId) {
      return ref.read(remoteAccessRepositoryProvider).fetchNetworkDoc(routerId);
    });

Color docColor(String name) => switch (name) {
  'orange' => const Color(0xFFEA580C),
  'indigo' => const Color(0xFF4F46E5),
  'purple' => const Color(0xFF9333EA),
  'green' => const Color(0xFF16A34A),
  'blue' => const Color(0xFF2563EB),
  'pink' => const Color(0xFFDB2777),
  'cyan' => const Color(0xFF0891B2),
  'lime' => const Color(0xFF65A30D),
  _ => const Color(0xFF71717A),
};

class RouterNetworkDocsTab extends ConsumerStatefulWidget {
  const RouterNetworkDocsTab({super.key, required this.router});

  final MikrotikRouter router;

  @override
  ConsumerState<RouterNetworkDocsTab> createState() =>
      _RouterNetworkDocsTabState();
}

class _RouterNetworkDocsTabState extends ConsumerState<RouterNetworkDocsTab> {
  NetworkLiveCheck? _liveCheck;
  bool _checking = false;
  bool _sharing = false;

  Future<void> _runLiveCheck() async {
    setState(() => _checking = true);
    try {
      final result = await ref
          .read(remoteAccessRepositoryProvider)
          .runNetworkLiveCheck(widget.router.id);
      if (mounted) setState(() => _liveCheck = result);
    } catch (e) {
      _snack(
        e is ApiException
            ? e.displayMessage
            : tr('Live check failed: :e', {'e': e}),
      );
    } finally {
      if (mounted) setState(() => _checking = false);
    }
  }

  Future<void> _sharePdf() async {
    setState(() => _sharing = true);
    try {
      final bytes = await ref
          .read(remoteAccessRepositoryProvider)
          .downloadNetworkDocPdf(widget.router.id, live: _liveCheck != null);
      await Printing.sharePdf(
        bytes: Uint8List.fromList(bytes),
        filename: 'network-doc-${widget.router.name}.pdf',
      );
    } catch (e) {
      _snack(
        e is ApiException
            ? e.displayMessage
            : tr('Could not get the PDF: :e', {'e': e}),
      );
    } finally {
      if (mounted) setState(() => _sharing = false);
    }
  }

  void _snack(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) {
    final docAsync = ref.watch(routerNetworkDocProvider(widget.router.id));

    return RefreshIndicator(
      onRefresh: () async =>
          ref.invalidate(routerNetworkDocProvider(widget.router.id)),
      child: docAsync.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (error, _) => ListView(
          padding: const EdgeInsets.all(24),
          children: [
            Text(
              error is ApiException
                  ? error.displayMessage
                  : tr('Could not load the documentation: :error', {
                      'error': error,
                    }),
              textAlign: TextAlign.center,
            ),
          ],
        ),
        data: (doc) => ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Row(
              children: [
                Expanded(
                  child: FilledButton.icon(
                    onPressed: _checking ? null : _runLiveCheck,
                    icon: _checking
                        ? const SizedBox.square(
                            dimension: 16,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : const Icon(Icons.fact_check_outlined),
                    label: Text(tr('Live check')),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: _sharing ? null : _sharePdf,
                    icon: _sharing
                        ? const SizedBox.square(
                            dimension: 16,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : const Icon(Icons.picture_as_pdf_outlined),
                    label: Text(tr('Share PDF')),
                  ),
                ),
              ],
            ),
            if (_liveCheck != null) ...[
              const SizedBox(height: 16),
              _LiveCheckCard(result: _liveCheck!),
            ],
            const SizedBox(height: 16),
            _SummaryCard(doc: doc),
            const SizedBox(height: 16),
            _Faceplate(ports: doc.ports),
            const SizedBox(height: 16),
            _SectionTitle(tr('Networks (VLANs)')),
            for (final network in doc.networks) _NetworkCard(network: network),
            const SizedBox(height: 8),
            _SectionTitle(tr('Ports')),
            Card(
              child: Column(
                children: [
                  for (final port in doc.ports)
                    ListTile(
                      dense: true,
                      leading: CircleAvatar(
                        radius: 14,
                        backgroundColor: docColor(port.color),
                        child: Text(
                          port.interface.replaceAll(RegExp(r'[^0-9]'), ''),
                          style: const TextStyle(
                            color: Colors.white,
                            fontSize: 11,
                          ),
                        ),
                      ),
                      title: Text('${port.interface} - ${port.label}'),
                      subtitle: Text(
                        port.mode == 'trunk'
                            ? 'Trunk, tagged ${port.taggedVlans.join(', ')}'
                            : port.mode == 'access'
                            ? tr('Access, untagged VLAN :pvid', {
                                'pvid': port.pvid,
                              })
                            : port.description,
                      ),
                      trailing: Text(port.modeLabel),
                    ),
                ],
              ),
            ),
            if (doc.wifi.isNotEmpty) ...[
              const SizedBox(height: 8),
              _SectionTitle(tr('Wi-Fi networks')),
              Card(
                child: Column(
                  children: [
                    for (final wifi in doc.wifi)
                      ListTile(
                        dense: true,
                        leading: const Icon(Icons.wifi),
                        title: Text(wifi.ssid),
                        subtitle: Text(
                          '${wifi.network}, VLAN ${wifi.vlanId} - ${wifi.security}',
                        ),
                        trailing: Text(
                          wifi.interface,
                          style: const TextStyle(fontFamily: 'monospace'),
                        ),
                      ),
                  ],
                ),
              ),
            ],
            const SizedBox(height: 12),
            Text(
              tr('Passwords and secrets are never shown here or in the PDF.'),
              style: Theme.of(context).textTheme.bodySmall,
              textAlign: TextAlign.center,
            ),
          ],
        ),
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(4, 8, 4, 8),
    child: Text(text, style: Theme.of(context).textTheme.titleMedium),
  );
}

class _SummaryCard extends StatelessWidget {
  const _SummaryCard({required this.doc});

  final RouterNetworkDoc doc;

  @override
  Widget build(BuildContext context) {
    final tunnel = [
      if (doc.wireguardIp != null) 'WG ${doc.wireguardIp}',
      if (doc.zerotierIp != null) 'ZT ${doc.zerotierIp}',
    ].join(' / ');

    Widget row(String label, String value) => Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 110,
            child: Text(label, style: Theme.of(context).textTheme.bodySmall),
          ),
          Expanded(child: Text(value)),
        ],
      ),
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          children: [
            row(tr('Shop'), doc.shop ?? '-'),
            row(tr('Model'), doc.model ?? tr('Not detected yet')),
            row(tr('NAS identifier'), doc.nasIdentifier ?? '-'),
            row(tr('Tunnel'), tunnel.isEmpty ? '-' : tunnel),
            row(
              tr('Bridge'),
              tr(':bridge (VLAN filtering)', {'bridge': doc.bridge}),
            ),
          ],
        ),
      ),
    );
  }
}

/// A router front panel: one tile per port, coloured by role.
class _Faceplate extends StatelessWidget {
  const _Faceplate({required this.ports});

  final List<DocPort> ports;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: const Color(0xFF27272A),
        borderRadius: BorderRadius.circular(16),
      ),
      child: Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final port in ports)
            Tooltip(
              message: '${port.interface}: ${port.label}. ${port.description}',
              triggerMode: TooltipTriggerMode.tap,
              child: Container(
                width: 64,
                padding: const EdgeInsets.symmetric(vertical: 8, horizontal: 4),
                decoration: BoxDecoration(
                  color: docColor(port.color),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Column(
                  children: [
                    Text(
                      port.interface,
                      style: const TextStyle(
                        color: Colors.white,
                        fontWeight: FontWeight.w700,
                        fontSize: 11,
                      ),
                      overflow: TextOverflow.ellipsis,
                    ),
                    Text(
                      port.label,
                      style: const TextStyle(color: Colors.white, fontSize: 10),
                      overflow: TextOverflow.ellipsis,
                    ),
                    Text(
                      port.shortVlan,
                      style: const TextStyle(
                        color: Colors.white70,
                        fontSize: 10,
                      ),
                    ),
                  ],
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class _NetworkCard extends StatelessWidget {
  const _NetworkCard({required this.network});

  final DocNetwork network;

  @override
  Widget build(BuildContext context) {
    final small = Theme.of(context).textTheme.bodySmall;

    Widget line(String label, String value) => Padding(
      padding: const EdgeInsets.only(top: 4),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(width: 96, child: Text(label, style: small)),
          Expanded(child: Text(value.isEmpty ? '-' : value)),
        ],
      ),
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Container(
                  width: 10,
                  height: 10,
                  decoration: BoxDecoration(
                    color: docColor(network.color),
                    shape: BoxShape.circle,
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    network.name,
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                ),
                Text('VLAN ${network.vlanId}'),
              ],
            ),
            line(tr('Gateway'), network.gateway),
            line(tr('Addresses'), '${network.pool} (${network.addressing})'),
            line(tr('Access ports'), network.accessPorts.join(', ')),
            line(tr('Tagged on'), network.taggedPorts.join(', ')),
            if (network.wifiInterfaces.isNotEmpty)
              line('Wi-Fi', network.wifiInterfaces.join(', ')),
            line(tr('Who can join'), network.access),
          ],
        ),
      ),
    );
  }
}

class _LiveCheckCard extends StatelessWidget {
  const _LiveCheckCard({required this.result});

  final NetworkLiveCheck result;

  @override
  Widget build(BuildContext context) {
    if (!result.success) {
      return Card(
        color: Theme.of(context).colorScheme.errorContainer,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Text(
            'Could not read the router: ${result.error ?? 'unknown error'}',
          ),
        ),
      );
    }

    final issues = result.checks.where((c) => c.status != 'ok').toList();

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              tr('Live check'),
              style: Theme.of(context).textTheme.titleSmall,
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                Chip(
                  avatar: const Icon(
                    Icons.check_circle,
                    color: Colors.green,
                    size: 18,
                  ),
                  label: Text(tr(':ok match', {'ok': result.ok})),
                ),
                Chip(
                  avatar: const Icon(
                    Icons.warning_amber,
                    color: Colors.orange,
                    size: 18,
                  ),
                  label: Text(
                    tr(':warnings warning', {'warnings': result.warnings}),
                  ),
                ),
                Chip(
                  avatar: const Icon(Icons.error, color: Colors.red, size: 18),
                  label: Text(
                    tr(':problems different', {'problems': result.problems}),
                  ),
                ),
              ],
            ),
            if (issues.isEmpty)
              Padding(
                padding: EdgeInsets.only(top: 8),
                child: Text(tr('The router matches its documentation.')),
              ),
            for (final issue in issues)
              ListTile(
                contentPadding: EdgeInsets.zero,
                dense: true,
                leading: Icon(
                  issue.status == 'warning' ? Icons.warning_amber : Icons.error,
                  color: issue.status == 'warning' ? Colors.orange : Colors.red,
                ),
                title: Text('${issue.area}: ${issue.check}'),
                subtitle: Text(
                  tr('Expected :expected, router has :actual', {
                    'expected': issue.expected,
                    'actual': issue.actual,
                  }),
                ),
              ),
          ],
        ),
      ),
    );
  }
}
