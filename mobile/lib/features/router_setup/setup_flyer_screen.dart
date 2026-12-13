import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:share_plus/share_plus.dart';

import '../../models/setup_flyer_data.dart';

/// The branded, shareable "setup complete" card -- "refine the idea of
/// flier at the end to premium marketing tool but optional and can be
/// skipped" (2026-12-13, direct request, premium-plan-gated via
/// SetupFlyerResult.allowed). Deliberately built and rendered entirely
/// client-side rather than asking the backend for an image: the backend
/// (RouterProvisioningController::setupFlyerPayload()) only ever hands
/// back plain content (client/shop/router name, feature list, a website
/// URL) -- this screen is what turns that into an actual branded card,
/// via a standard Flutter technique (a RepaintBoundary wrapping the
/// card, captured to a PNG with toImage()), then handed to the native
/// share sheet via share_plus (this app's first real use of it -- every
/// prior "share" action elsewhere in the app was clipboard-copy only).
///
/// The whole point, per the request that prompted this feature, is that
/// a shared flyer drives more signups back to the platform itself --
/// the QR code and the plain website_url text both point at the same
/// platform marketing URL the backend sent, rendered client-side via
/// qr_flutter rather than asking the backend to render and transmit an
/// SVG/PNG of its own.
class SetupFlyerScreen extends StatefulWidget {
  const SetupFlyerScreen({super.key, required this.data});

  final SetupFlyerData data;

  @override
  State<SetupFlyerScreen> createState() => _SetupFlyerScreenState();
}

class _SetupFlyerScreenState extends State<SetupFlyerScreen> {
  final _cardKey = GlobalKey();
  bool _sharing = false;
  String? _error;

  Future<void> _share() async {
    setState(() {
      _sharing = true;
      _error = null;
    });

    try {
      final boundary =
          _cardKey.currentContext?.findRenderObject() as RenderRepaintBoundary?;
      if (boundary == null) {
        throw StateError('The flyer card is not ready yet -- try again.');
      }

      // pixelRatio: 3 -- a plain 1x capture of a phone-sized widget looks
      // visibly soft once actually shared/viewed full-screen on WhatsApp
      // or social; this is the standard "render at a higher density than
      // the screen itself" fix for widget-to-image capture.
      final image = await boundary.toImage(pixelRatio: 3);
      final byteData = await image.toByteData(format: ui.ImageByteFormat.png);
      final bytes = byteData!.buffer.asUint8List();

      if (!mounted) return;

      await SharePlus.instance.share(
        ShareParams(
          files: [
            XFile.fromData(
              bytes,
              name: 'setup-flyer.png',
              mimeType: 'image/png',
            ),
          ],
          text:
              '${widget.data.routerName} is live! Powered by HotspotFreeRAD -- ${widget.data.websiteUrl}',
        ),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = 'Could not share the flyer: $e');
    } finally {
      if (mounted) setState(() => _sharing = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Shareable setup flyer')),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Text(
                'Share this with your client -- every flyer links back to HotspotFreeRAD.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 16),
              Center(
                child: RepaintBoundary(
                  key: _cardKey,
                  child: _FlyerCard(data: widget.data),
                ),
              ),
              if (_error != null) ...[
                const SizedBox(height: 16),
                Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                  textAlign: TextAlign.center,
                ),
              ],
              const SizedBox(height: 24),
              ElevatedButton.icon(
                onPressed: _sharing ? null : _share,
                icon: _sharing
                    ? const SizedBox(
                        height: 18,
                        width: 18,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Colors.white,
                        ),
                      )
                    : const Icon(Icons.share),
                label: const Text('Share flyer'),
              ),
              const SizedBox(height: 8),
              TextButton(
                onPressed: () => Navigator.of(context).pop(),
                child: const Text('Maybe later'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _FlyerCard extends StatelessWidget {
  const _FlyerCard({required this.data});

  final SetupFlyerData data;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 320,
      padding: const EdgeInsets.all(24),
      decoration: BoxDecoration(
        gradient: const LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [Color(0xFF0F172A), Color(0xFF1E293B)],
        ),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.center,
        children: [
          const Icon(Icons.wifi_tethering, color: Colors.white, size: 40),
          const SizedBox(height: 12),
          Text(
            data.clientName,
            textAlign: TextAlign.center,
            style: const TextStyle(
              color: Colors.white,
              fontSize: 22,
              fontWeight: FontWeight.bold,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            data.shopName,
            textAlign: TextAlign.center,
            style: const TextStyle(color: Colors.white70, fontSize: 14),
          ),
          const SizedBox(height: 16),
          Container(
            padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 16),
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: 0.08),
              borderRadius: BorderRadius.circular(12),
            ),
            child: Column(
              children: [
                Text(
                  data.routerName,
                  textAlign: TextAlign.center,
                  style: const TextStyle(
                    color: Colors.white,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 8),
                Text(
                  'is now live!',
                  style: TextStyle(color: Colors.greenAccent.shade400),
                ),
              ],
            ),
          ),
          const SizedBox(height: 16),
          Wrap(
            alignment: WrapAlignment.center,
            spacing: 8,
            runSpacing: 8,
            children: data.features
                .map(
                  (feature) => Chip(
                    label: Text(feature, style: const TextStyle(fontSize: 11)),
                    backgroundColor: Colors.white.withValues(alpha: 0.1),
                    labelStyle: const TextStyle(color: Colors.white),
                    side: BorderSide.none,
                  ),
                )
                .toList(),
          ),
          const SizedBox(height: 20),
          Container(
            padding: const EdgeInsets.all(8),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(8),
            ),
            child: QrImageView(
              data: data.websiteUrl,
              size: 100,
              backgroundColor: Colors.white,
            ),
          ),
          const SizedBox(height: 12),
          const Text(
            'Powered by HotspotFreeRAD',
            style: TextStyle(
              color: Colors.white54,
              fontSize: 11,
              fontWeight: FontWeight.w600,
            ),
          ),
        ],
      ),
    );
  }
}
