import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:font_awesome_flutter/font_awesome_flutter.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:mobile/i18n/i18n.dart';

/// Extracted from OperatorPaymentsScreen's own private _PhoneActionsRow
/// (2026-12-12) once a third call site (Customer Contacts) needed the
/// identical WhatsApp/SMS/copy row -- past two call sites this codebase's
/// own "small duplication over premature sharing" habit stops paying for
/// itself, so this is now the one shared copy every caller uses.
class PhoneActionsRow extends StatelessWidget {
  const PhoneActionsRow({
    super.key,
    required this.phone,
    this.message,
    this.compact = false,
  });

  final String? phone;
  final String? message;
  final bool compact;

  /// wa.me needs the international digits. Numbers are stored in
  /// international format ("+254712345678", any country) since 2027-01-01;
  /// an older local "080..." value is still read as Nigerian.
  String _whatsAppNumber(String raw) {
    final digits = raw.replaceAll(RegExp(r'\D'), '');
    if (raw.trim().startsWith('+')) return digits;
    if (digits.startsWith('234')) return digits;
    if (digits.startsWith('0')) return '234${digits.substring(1)}';
    return digits;
  }

  Future<void> _launch(Uri uri) async {
    await launchUrl(uri, mode: LaunchMode.externalApplication);
  }

  Future<void> _copy(BuildContext context) async {
    await Clipboard.setData(ClipboardData(text: message ?? phone ?? ''));
    if (!context.mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(tr('Copied to clipboard'))));
  }

  @override
  Widget build(BuildContext context) {
    final phoneValue = phone;
    if (phoneValue == null) return const SizedBox.shrink();

    final whatsAppUri = Uri.parse(
      'https://wa.me/${_whatsAppNumber(phoneValue)}'
      '${message != null ? '?text=${Uri.encodeComponent(message!)}' : ''}',
    );
    final smsUri = Uri(
      scheme: 'sms',
      path: phoneValue,
      queryParameters: message != null ? {'body': message} : null,
    );

    final buttons = [
      IconButton(
        icon: const FaIcon(FontAwesomeIcons.whatsapp, color: Colors.green),
        tooltip: 'WhatsApp',
        visualDensity: VisualDensity.compact,
        onPressed: () => _launch(whatsAppUri),
      ),
      IconButton(
        icon: const Icon(Icons.sms_outlined),
        tooltip: tr('Text message'),
        visualDensity: VisualDensity.compact,
        onPressed: () => _launch(smsUri),
      ),
      IconButton(
        icon: const Icon(Icons.copy_outlined),
        tooltip: message != null ? tr('Copy message') : tr('Copy phone number'),
        visualDensity: VisualDensity.compact,
        onPressed: () => _copy(context),
      ),
    ];

    if (compact) {
      return Row(
        children: [
          Expanded(
            child: Text(
              phoneValue,
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ),
          ...buttons,
        ],
      );
    }

    return Row(mainAxisSize: MainAxisSize.min, children: buttons);
  }
}
