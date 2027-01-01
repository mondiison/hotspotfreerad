import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import 'notification_repository.dart';
import 'operator_push_service.dart';
import 'platform_email_settings_section.dart';

import 'package:mobile/i18n/i18n.dart';

/// Phase 4 (2026-12-18): which events to be told about, and quiet hours
/// (phone alerts held back; the in-app list still records everything).
class NotificationSettingsScreen extends ConsumerStatefulWidget {
  const NotificationSettingsScreen({super.key});

  @override
  ConsumerState<NotificationSettingsScreen> createState() =>
      _NotificationSettingsScreenState();
}

class _NotificationSettingsScreenState
    extends ConsumerState<NotificationSettingsScreen> {
  NotificationPreferences? _prefs;
  final Map<String, bool> _events = {};
  TimeOfDay? _quietStart;
  TimeOfDay? _quietEnd;
  bool _saving = false;
  bool _testing = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final prefs = await ref
          .read(notificationRepositoryProvider)
          .fetchPreferences();
      if (!mounted) return;
      setState(() => _apply(prefs));
    } catch (e) {
      if (mounted) setState(() => _error = tr('Could not load settings.'));
    }
  }

  void _apply(NotificationPreferences prefs) {
    _prefs = prefs;
    _events
      ..clear()
      ..addEntries(prefs.events.map((e) => MapEntry(e.key, e.enabled)));
    _quietStart = _parse(prefs.quietHoursStart);
    _quietEnd = _parse(prefs.quietHoursEnd);
  }

  TimeOfDay? _parse(String? value) {
    if (value == null || !value.contains(':')) return null;
    final parts = value.split(':');
    return TimeOfDay(hour: int.parse(parts[0]), minute: int.parse(parts[1]));
  }

  String? _format(TimeOfDay? time) => time == null
      ? null
      : '${time.hour.toString().padLeft(2, '0')}:${time.minute.toString().padLeft(2, '0')}';

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final prefs = await ref
          .read(notificationRepositoryProvider)
          .savePreferences(
            events: _events,
            quietHoursStart: _format(_quietStart),
            quietHoursEnd: _format(_quietEnd),
          );
      if (!mounted) return;
      setState(() => _apply(prefs));
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(tr('Settings saved.'))));
    } catch (e) {
      if (mounted) {
        setState(
          () => _error = e is ApiException
              ? e.displayMessage
              : tr('Could not save settings.'),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _pick(bool start) async {
    final picked = await showTimePicker(
      context: context,
      initialTime:
          (start ? _quietStart : _quietEnd) ??
          TimeOfDay(hour: start ? 22 : 7, minute: 0),
    );
    if (picked == null) return;
    setState(() {
      if (start) {
        _quietStart = picked;
        _quietEnd ??= const TimeOfDay(hour: 7, minute: 0);
      } else {
        _quietEnd = picked;
        _quietStart ??= const TimeOfDay(hour: 22, minute: 0);
      }
    });
  }

  /// Registers this phone again, sends a test notification and shows what
  /// happened at every step (2026-12-21).
  Future<void> _sendTest() async {
    setState(() => _testing = true);
    String? registerProblem;
    NotificationTestReport? report;
    String? error;
    try {
      registerProblem = await ref
          .read(operatorPushServiceProvider)
          .ensureRegistered();
      report = await ref.read(notificationRepositoryProvider).sendTest();
      ref.invalidate(unreadNotificationCountProvider);
    } catch (e) {
      error = e is ApiException ? e.displayMessage : e.toString();
    } finally {
      if (mounted) setState(() => _testing = false);
    }
    if (!mounted) return;

    final scheme = Theme.of(context).colorScheme;
    Widget line(IconData icon, Color color, String title, String detail) =>
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(icon, color: color, size: 20),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      title,
                      style: const TextStyle(fontWeight: FontWeight.w600),
                    ),
                    Text(detail),
                  ],
                ),
              ),
            ],
          ),
        );

    final delivered = report?.deliveries.any((d) => d.success) ?? false;

    await showDialog<void>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(
          error != null
              ? tr('Test failed')
              : delivered
              ? tr('Test sent')
              : tr('Not delivered to this phone'),
        ),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (error != null) Text(error),
              if (delivered)
                Padding(
                  padding: EdgeInsets.only(bottom: 12),
                  child: Text(
                    tr(
                      'A test notification should appear on this phone within a few seconds.',
                    ),
                  ),
                ),
              if (registerProblem != null)
                line(
                  Icons.error_outline,
                  scheme.error,
                  tr('This phone'),
                  registerProblem,
                ),
              for (final d in report?.deliveries ?? const [])
                line(
                  d.success ? Icons.check_circle_outline : Icons.error_outline,
                  d.success ? Colors.green : scheme.error,
                  d.device,
                  d.success ? tr('Sent') : (d.error ?? tr('Not sent')),
                ),
              for (final c in report?.checks ?? const <NotificationCheck>[])
                line(
                  switch (c.status) {
                    'ok' => Icons.check_circle_outline,
                    'warning' => Icons.warning_amber_outlined,
                    _ => Icons.error_outline,
                  },
                  switch (c.status) {
                    'ok' => Colors.green,
                    'warning' => Colors.orange,
                    _ => scheme.error,
                  },
                  c.label,
                  c.detail,
                ),
            ],
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(tr('Close')),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final prefs = _prefs;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Notification settings'))),
      body: prefs == null
          ? Center(
              child: _error == null
                  ? const CircularProgressIndicator()
                  : Text(_error!),
            )
          : ListView(
              padding: const EdgeInsets.symmetric(vertical: 8),
              children: [
                for (final event in prefs.events)
                  SwitchListTile(
                    title: Text(event.label),
                    subtitle: Text(event.description),
                    value: _events[event.key] ?? true,
                    onChanged: (value) =>
                        setState(() => _events[event.key] = value),
                  ),
                const Divider(),
                SwitchListTile(
                  title: Text(tr('Quiet hours')),
                  subtitle: Text(
                    tr(
                      'No phone alerts during these hours. Everything still shows in the app.',
                    ),
                  ),
                  value: _quietStart != null,
                  onChanged: (on) => setState(() {
                    _quietStart = on
                        ? const TimeOfDay(hour: 22, minute: 0)
                        : null;
                    _quietEnd = on ? const TimeOfDay(hour: 7, minute: 0) : null;
                  }),
                ),
                if (_quietStart != null)
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 16),
                    child: Row(
                      children: [
                        Expanded(
                          child: OutlinedButton(
                            onPressed: () => _pick(true),
                            child: Text(
                              tr('From :value', {
                                'value': _format(_quietStart),
                              }),
                            ),
                          ),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: OutlinedButton(
                            onPressed: () => _pick(false),
                            child: Text(
                              tr('Until :value', {'value': _format(_quietEnd)}),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.all(16),
                    child: Text(
                      _error!,
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ),
                Padding(
                  padding: const EdgeInsets.all(16),
                  child: FilledButton(
                    onPressed: _saving ? null : _save,
                    child: _saving
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : Text(tr('Save')),
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                  child: OutlinedButton.icon(
                    onPressed: _testing ? null : _sendTest,
                    icon: _testing
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : const Icon(Icons.notifications_active_outlined),
                    label: Text(tr('Send test notification')),
                  ),
                ),
                const PlatformEmailSettingsSection(),
                const SizedBox(height: 16),
              ],
            ),
    );
  }
}
