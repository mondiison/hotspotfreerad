import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';

import '../../api/api_client.dart';
import '../../models/customer_contact.dart';
import '../../widgets/phone_actions_row.dart';
import 'customer_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// "Customer/subscription management" mobile gap (2026-12-12) -- the
/// mobile sibling of admin/customer-contacts: a deduplicated directory of
/// every customer-facing phone number this app has ever collected
/// (hotspot checkout, PPPoE subscribers, POS device owners), for WhatsApp
/// broadcast/follow-up on the go.
class CustomerContactsScreen extends ConsumerStatefulWidget {
  const CustomerContactsScreen({super.key});

  @override
  ConsumerState<CustomerContactsScreen> createState() =>
      _CustomerContactsScreenState();
}

class _CustomerContactsScreenState
    extends ConsumerState<CustomerContactsScreen> {
  late Future<List<CustomerContact>> _future;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref.read(customerRepositoryProvider).fetchContacts();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Customer Contacts'))),
      body: RefreshIndicator(
        onRefresh: () async => setState(_load),
        child: FutureBuilder<List<CustomerContact>>(
          future: _future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              final error = snapshot.error;
              return ListView(
                children: [
                  Padding(
                    padding: const EdgeInsets.all(24),
                    child: Center(
                      child: Text(
                        error is ApiException && error.statusCode == 403
                            ? tr(
                                'Your account does not have permission to view customer contacts. Ask an admin to grant it.',
                              )
                            : tr('Could not load contacts: :error', {
                                'error': error,
                              }),
                        textAlign: TextAlign.center,
                      ),
                    ),
                  ),
                ],
              );
            }

            final contacts = snapshot.data!;
            if (contacts.isEmpty) {
              return ListView(
                children: [
                  EmptyState(
                    icon: Icons.contacts_outlined,
                    title: tr('No customer numbers yet'),
                    message: tr(
                      'Turn on "Ask for phone number" in shop settings to collect them at checkout.',
                    ),
                  ),
                ],
              );
            }

            return ListView.separated(
              itemCount: contacts.length,
              separatorBuilder: (_, _) => const Divider(height: 1),
              itemBuilder: (context, index) {
                final contact = contacts[index];
                return ListTile(
                  dense: true,
                  title: Text(
                    contact.contactName?.isNotEmpty == true
                        ? contact.contactName!
                        : contact.phone,
                  ),
                  subtitle: Text(
                    [
                      if (contact.contactName?.isNotEmpty == true)
                        contact.phone,
                      contact.sources.join(', '),
                      if (contact.shops.isNotEmpty) contact.shops.join(', '),
                    ].join(' • '),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                  ),
                  trailing: PhoneActionsRow(phone: contact.phone),
                );
              },
            );
          },
        ),
      ),
    );
  }
}
