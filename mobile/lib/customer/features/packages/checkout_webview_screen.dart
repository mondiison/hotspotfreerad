import 'package:flutter/material.dart';
import 'package:webview_flutter/webview_flutter.dart';
import 'package:mobile/i18n/i18n.dart';

/// Hosts a gateway's own checkout URL (Monnify/Paystack/Squad/Stripe, or
/// Flutterwave OPay) in-app. Deliberately does NOT try to detect "payment
/// finished" or scrape the resulting voucher code out of the page --
/// CheckoutController's own purchase is always `as_voucher`, so once the
/// gateway redirects through this app's existing, already-proven
/// hotspot.voucher-purchased web view, the customer reads/copies the code
/// directly off that page exactly like a web-portal customer would. The
/// AppBar's "Done" action just closes the WebView and sends the customer
/// back to check Notifications/Vouchers -- the purchase-confirmed push +
/// persisted notification (CustomerNotificationService, already wired into
/// HotspotPaymentConfirmationService) is what actually tells them it
/// completed, not anything this screen inspects.
///
/// 2026-12-11: that first viewing is no longer the only chance to get the
/// code -- the "Vouchers" tab's new "My Vouchers" section
/// (VoucherController::index()) lists every voucher this account has
/// bought, so a customer who closes this WebView without copying the code
/// can still find it afterward, directly in the app.
class CheckoutWebViewScreen extends StatefulWidget {
  const CheckoutWebViewScreen({super.key, required this.url});

  final String url;

  @override
  State<CheckoutWebViewScreen> createState() => _CheckoutWebViewScreenState();
}

class _CheckoutWebViewScreenState extends State<CheckoutWebViewScreen> {
  late final WebViewController _controller;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setNavigationDelegate(
        NavigationDelegate(
          onPageStarted: (_) => setState(() => _loading = true),
          onPageFinished: (_) => setState(() => _loading = false),
        ),
      )
      ..loadRequest(Uri.parse(widget.url));
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(tr('Complete payment')),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(),
            child: Text(
              tr('Done'),
              style: TextStyle(color: Colors.white),
            ),
          ),
        ],
      ),
      body: Stack(
        children: [
          WebViewWidget(controller: _controller),
          if (_loading) const Center(child: CircularProgressIndicator()),
        ],
      ),
    );
  }
}
