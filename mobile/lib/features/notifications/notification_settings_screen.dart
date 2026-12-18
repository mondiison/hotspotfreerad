import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import 'notification_repository.dart';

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
      if (mounted) setState(() => _error = 'Could not load settings.');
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
          .showSnackBar(const SnackBar(content: Text('Settings saved.')));
    } catch (e) {
      if (mounted) {
        setState(
          () => _error = e is ApiException
              ? e.displayMessage
              : 'Could not save settings.',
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

  @override
  Widget build(BuildContext context) {
    final prefs = _prefs;

    return Scaffold(
      appBar: AppBar(title: const Text('Notification settings')),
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
                  title: const Text('Quiet hours'),
                  subtitle: const Text(
                    'No phone alerts during these hours. Everything still shows in the app.',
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
                            child: Text('From ${_format(_quietStart)}'),
                          ),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: OutlinedButton(
                            onPressed: () => _pick(false),
                            child: Text('Until ${_format(_quietEnd)}'),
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
                        : const Text('Save'),
                  ),
                ),
              ],
            ),
    );
  }
}
