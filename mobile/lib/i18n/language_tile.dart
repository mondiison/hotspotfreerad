import 'package:flutter/material.dart';

import 'i18n.dart';

/// "Language" row for the Account screens of both apps. Changing it
/// reloads the app in the new language (the root MaterialApp is keyed on
/// the language code), so the user lands back on the first tab.
class LanguageTile extends StatelessWidget {
  const LanguageTile({super.key});

  @override
  Widget build(BuildContext context) {
    final lang = AppLanguage.instance;
    final current = lang.choice == null
        ? tr('Automatic (:language)', {
            'language': AppLanguage.supported[lang.code],
          })
        : AppLanguage.supported[lang.choice]!;

    return ListTile(
      leading: const Icon(Icons.translate),
      title: Text(tr('Language')),
      subtitle: Text(current),
      trailing: const Icon(Icons.chevron_right),
      onTap: () => _pick(context),
    );
  }

  Future<void> _pick(BuildContext context) async {
    final lang = AppLanguage.instance;
    final picked = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      builder: (context) => SafeArea(
        child: ListView(
          shrinkWrap: true,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(24, 0, 24, 8),
              child: Text(
                tr('Language'),
                style: Theme.of(context).textTheme.titleMedium,
              ),
            ),
            _option(
              context,
              'auto',
              tr('Automatic (follow my phone)'),
              lang.choice == null,
            ),
            for (final entry in AppLanguage.supported.entries)
              _option(
                context,
                entry.key,
                entry.value,
                lang.choice == entry.key,
              ),
          ],
        ),
      ),
    );
    if (picked == null) return;
    await lang.setChoice(picked);
  }

  Widget _option(
    BuildContext context,
    String value,
    String label,
    bool selected,
  ) {
    return ListTile(
      title: Text(label),
      trailing: selected
          ? Icon(Icons.check, color: Theme.of(context).colorScheme.primary)
          : null,
      onTap: () => Navigator.of(context).pop(value),
    );
  }
}
