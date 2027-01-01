import 'package:flutter/material.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../models/setup_flyer_data.dart';

import 'package:mobile/i18n/i18n.dart';

/// The branded summary card itself -- extracted into its own reusable
/// widget (2026-12-13, direct refinement: "the flier should be like a
/// summary card for the zero touch provision, it should be auto
/// generated once setp is complete") so WaitingForRouterScreen can render
/// it directly inline the moment setup finishes, rather than behind a
/// separate "Generate" tap on a second screen. Pure presentation --
/// capturing it to an image and sharing it is the caller's job (see
/// WaitingForRouterScreen's own docblock for why that capture logic
/// lives there, wrapping this widget in a RepaintBoundary).
class FlyerCard extends StatelessWidget {
  const FlyerCard({super.key, required this.data});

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
                  tr('is now live!'),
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
          Text(
            tr('Powered by MMS Radius'),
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
