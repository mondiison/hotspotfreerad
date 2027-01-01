import 'package:flutter/material.dart';
import 'package:webview_flutter/webview_flutter.dart';
import 'package:mobile/i18n/i18n.dart';

/// "can we have preview of the template on mobile" (2026-12-12) -- hosts
/// HotspotTemplatePreviewController's own signed-URL page in-app, mirroring
/// CheckoutWebViewScreen's exact shape. The page itself disables every
/// submit button (previewMode), so nothing in this WebView can trigger a
/// real payment/voucher/trial action.
class TemplatePreviewWebViewScreen extends StatefulWidget {
  const TemplatePreviewWebViewScreen({
    super.key,
    required this.url,
    required this.templateLabel,
  });

  final String url;
  final String templateLabel;

  @override
  State<TemplatePreviewWebViewScreen> createState() =>
      _TemplatePreviewWebViewScreenState();
}

class _TemplatePreviewWebViewScreenState
    extends State<TemplatePreviewWebViewScreen> {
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
        title: Text(
          tr('Preview: :templateLabel', {
            'templateLabel': widget.templateLabel,
          }),
        ),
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
