import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:font_awesome_flutter/font_awesome_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../api/api_client.dart';
import 'support_providers.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only (Part C) -- mirrors resources/views/client/support/index.blade.php
/// exactly: contact-the-tenant actions up top (only the tenant's own
/// contact_phone/contact_email is dynamic data; everything else is the
/// same static copy as the web page), a static FAQ below.
class SupportScreen extends ConsumerWidget {
  const SupportScreen({super.key});

  Future<void> _launch(Uri uri) async {
    await launchUrl(uri, mode: LaunchMode.externalApplication);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final infoAsync = ref.watch(clientSupportProvider);

    return Scaffold(
      appBar: AppBar(title: Text(tr('Support'))),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(clientSupportProvider),
        child: infoAsync.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Text(
                error is ApiException
                    ? error.displayMessage
                    : tr('Could not load support info: :error', {
                        'error': error,
                      }),
                textAlign: TextAlign.center,
              ),
            ),
          ),
          data: (info) => ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('Contact :tenantName', {
                          'tenantName': info.tenantName,
                        }),
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      const SizedBox(height: 4),
                      Text(
                        tr(
                          ':tenantName manages your account and can help with billing, packages, or your router.',
                          {'tenantName': info.tenantName},
                        ),
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                      const SizedBox(height: 12),
                      if (info.hasAnyContact)
                        Wrap(
                          spacing: 8,
                          runSpacing: 8,
                          children: [
                            if (info.contactPhone != null)
                              FilledButton.tonalIcon(
                                onPressed: () => _launch(
                                  Uri.parse(
                                    'https://wa.me/${info.contactPhone!.replaceAll(RegExp(r'\D'), '')}',
                                  ),
                                ),
                                icon: const FaIcon(
                                  FontAwesomeIcons.whatsapp,
                                  size: 18,
                                ),
                                label: const Text('WhatsApp'),
                              ),
                            if (info.contactPhone != null)
                              OutlinedButton.icon(
                                onPressed: () => _launch(
                                  Uri.parse('tel:${info.contactPhone}'),
                                ),
                                icon: const Icon(Icons.call_outlined),
                                label: Text(
                                  tr('Call :contactPhone', {
                                    'contactPhone': info.contactPhone,
                                  }),
                                ),
                              ),
                            if (info.contactEmail != null)
                              OutlinedButton.icon(
                                onPressed: () => _launch(
                                  Uri.parse('mailto:${info.contactEmail}'),
                                ),
                                icon: const Icon(Icons.email_outlined),
                                label: Text(tr('Email')),
                              ),
                          ],
                        )
                      else
                        Text(
                          tr(
                            'Your provider hasn\'t added a contact number or email yet.',
                          ),
                          style: TextStyle(
                            color: Theme.of(context).colorScheme.error,
                          ),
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
                      Text(
                        tr('Frequently asked questions'),
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      const SizedBox(height: 12),
                      _FaqItem(
                        question: tr(
                          'My subscription says "past due" and I can\'t log in. What do I do?',
                        ),
                        answer: tr(
                          'Go to Billing and pay for the current cycle. Your customers\' hotspot access is '
                          'never affected by this -- only your own dashboard login.',
                        ),
                      ),
                      _FaqItem(
                        question: tr('How do I change my Wi-Fi name?'),
                        answer: tr(
                          'Open a router from the Routers tab -- if it has built-in Wi-Fi, you\'ll see a '
                          '"Wi-Fi name" field you can edit directly.',
                        ),
                      ),
                      _FaqItem(
                        question: tr('Can I add a router myself?'),
                        answer: tr(
                          'Yes -- tap "+" on the Routers tab and follow the steps on your phone. Removing a router still needs :tenantName.',
                          {'tenantName': info.tenantName},
                        ),
                      ),
                      _FaqItem(
                        question: tr('Where do voucher sales show up?'),
                        answer: tr(
                          'Mark a voucher "sold" when you hand it to a customer, and it appears in Reports '
                          'immediately.',
                        ),
                        isLast: true,
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _FaqItem extends StatelessWidget {
  const _FaqItem({
    required this.question,
    required this.answer,
    this.isLast = false,
  });

  final String question;
  final String answer;
  final bool isLast;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.only(bottom: isLast ? 0 : 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(question, style: const TextStyle(fontWeight: FontWeight.w600)),
          const SizedBox(height: 4),
          Text(answer, style: Theme.of(context).textTheme.bodySmall),
        ],
      ),
    );
  }
}
