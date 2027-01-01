import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';

import 'package:mobile/i18n/i18n.dart';

/// Super admin: which kinds of email the platform sends, for everyone
/// (2026-12-28), from GET/PUT /api/platform/email-settings. Push and in-app
/// notifications are not affected. Each switch saves straight away.
class PlatformEmailSettingsSection extends ConsumerStatefulWidget {
  const PlatformEmailSettingsSection({super.key});

  @override
  ConsumerState<PlatformEmailSettingsSection> createState() =>
      _PlatformEmailSettingsSectionState();
}

class _PlatformEmailSettingsSectionState
    extends ConsumerState<PlatformEmailSettingsSection> {
  List<Map<String, dynamic>>? _items;
  String? _error;
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final response = await ref
          .read(apiClientProvider)
          .get('/platform/email-settings');
      if (!mounted) return;
      setState(() {
        _items = (response['data'] as List<dynamic>)
            .cast<Map<String, dynamic>>();
        _error = null;
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.displayMessage);
    } catch (_) {
      if (mounted)
        setState(() => _error = tr('Couldn\'t load email settings.'));
    }
  }

  Future<void> _toggle(String key, bool value) async {
    final previous = _items!;
    final next = [
      for (final item in previous)
        item['key'] == key ? {...item, 'enabled': value} : item,
    ];
    setState(() {
      _items = next;
      _saving = true;
    });
    try {
      final response = await ref
          .read(apiClientProvider)
          .put(
            '/platform/email-settings',
            data: {
              for (final item in next)
                item['key'] as String: item['enabled'] == true,
            },
          );
      if (!mounted) return;
      setState(
        () => _items = (response['data'] as List<dynamic>)
            .cast<Map<String, dynamic>>(),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() => _items = previous);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            e is ApiException
                ? e.displayMessage
                : tr('Couldn\'t save. Try again.'),
          ),
        ),
      );
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final isSuperAdmin =
        ref.watch(authControllerProvider).user?.isSuperAdmin ?? false;
    if (!isSuperAdmin) return const SizedBox.shrink();

    final theme = Theme.of(context);
    final items = _items;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Divider(),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
          child: Text(tr('Platform emails'), style: theme.textTheme.titleSmall),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 4, 16, 4),
          child: Text(
            tr(
              'Turn a kind of email off for everyone to send less mail. Push and in-app notifications keep working. Service alerts and account emails are always sent.',
            ),
            style: theme.textTheme.bodySmall,
          ),
        ),
        if (_saving) const LinearProgressIndicator(minHeight: 2),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              _error!,
              style: TextStyle(color: theme.colorScheme.error),
            ),
          )
        else if (items == null)
          const Padding(
            padding: EdgeInsets.all(16),
            child: Center(child: CircularProgressIndicator()),
          )
        else
          for (final item in items)
            SwitchListTile(
              title: Text(item['label'] as String? ?? ''),
              subtitle: Text(item['description'] as String? ?? ''),
              value: item['enabled'] == true,
              onChanged: _saving
                  ? null
                  : (value) => _toggle(item['key'] as String, value),
            ),
      ],
    );
  }
}
