import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../models/shop_branding.dart';
import 'branding_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Client-only (Part C) -- a shop's hotspot-portal welcome message and
/// support phone number. Mirrors resources/views/client/branding/index.blade.php's
/// text fields exactly; the banner image upload/remove pair stays web-only
/// (see BrandingRepository/BrandingController's own docblocks) -- shown
/// here read-only with a note pointing at the web dashboard.
class BrandingScreen extends ConsumerStatefulWidget {
  const BrandingScreen({
    super.key,
    required this.shopId,
    required this.shopName,
  });

  final int shopId;
  final String shopName;

  @override
  ConsumerState<BrandingScreen> createState() => _BrandingScreenState();
}

class _BrandingScreenState extends ConsumerState<BrandingScreen> {
  late Future<ShopBranding> _future;
  final _welcomeController = TextEditingController();
  final _phoneController = TextEditingController();
  bool _saving = false;
  String? _error;
  String? _successMessage;
  ShopBranding? _loaded;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref.read(brandingRepositoryProvider).fetch(widget.shopId).then((
      branding,
    ) {
      if (_loaded == null) {
        _welcomeController.text = branding.portalWelcomeMessage ?? '';
        _phoneController.text = branding.contactPhone ?? '';
      }
      _loaded = branding;
      return branding;
    });
  }

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
      _successMessage = null;
    });

    try {
      final updated = await ref
          .read(brandingRepositoryProvider)
          .save(
            widget.shopId,
            welcomeMessage: _welcomeController.text.trim(),
            contactPhone: _phoneController.text.trim(),
          );
      if (!mounted) return;
      setState(() {
        _loaded = updated;
        _successMessage = tr('Branding updated for :shopName.', {
          'shopName': widget.shopName,
        });
      });
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  void dispose() {
    _welcomeController.dispose();
    _phoneController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Branding -- :shopName', {'shopName': widget.shopName})),
      ),
      body: FutureBuilder<ShopBranding>(
        future: _future,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Text(
                  tr('Could not load branding: :error', {
                    'error': snapshot.error,
                  }),
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }

          final branding = snapshot.data!;

          return SingleChildScrollView(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  tr('What customers see on your hotspot\'s payment page.'),
                  style: Theme.of(context).textTheme.bodySmall,
                ),
                const SizedBox(height: 16),
                if (branding.bannerUrl != null) ...[
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Image.network(
                      branding.bannerUrl!,
                      height: 100,
                      fit: BoxFit.cover,
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    tr(
                      'Banner image -- change it from the web dashboard (client/branding).',
                    ),
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  const SizedBox(height: 16),
                ],
                TextFormField(
                  controller: _welcomeController,
                  maxLines: 3,
                  maxLength: 1000,
                  decoration: InputDecoration(
                    labelText: tr('Welcome message'),
                    helperText: tr(
                      'Shown above your packages on the payment page',
                    ),
                  ),
                ),
                const SizedBox(height: 16),
                TextFormField(
                  controller: _phoneController,
                  keyboardType: TextInputType.phone,
                  decoration: InputDecoration(
                    labelText: tr('Support phone number'),
                    helperText: tr('Shown to customers who need help'),
                  ),
                ),
                const SizedBox(height: 16),
                if (_error != null) ...[
                  Text(
                    _error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                  const SizedBox(height: 16),
                ],
                if (_successMessage != null) ...[
                  Text(
                    _successMessage!,
                    style: const TextStyle(color: Colors.green),
                  ),
                  const SizedBox(height: 16),
                ],
                ElevatedButton(
                  onPressed: _saving ? null : _save,
                  child: _saving
                      ? const SizedBox(
                          height: 20,
                          width: 20,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.white,
                          ),
                        )
                      : Text(tr('Save')),
                ),
              ],
            ),
          );
        },
      ),
    );
  }
}
