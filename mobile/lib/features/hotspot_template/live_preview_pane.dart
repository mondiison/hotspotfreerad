import 'package:flutter/material.dart';
import 'package:webview_flutter/webview_flutter.dart';
import 'package:mobile/i18n/i18n.dart';

/// The live preview panel on the Hotspot Template screen (2026-12-18).
///
/// Shows the real portal page (the same signed, read-only preview as the
/// full-screen Preview button, with every submit button disabled) and
/// reloads whenever [url] changes -- the screen hands it a new URL a moment
/// after each edit, unsaved changes included. The previous render stays on
/// screen while the next one loads, with a thin progress bar on top, so the
/// panel never flashes blank between edits.
class LivePreviewPane extends StatefulWidget {
  const LivePreviewPane({super.key, required this.url});

  final String? url;

  @override
  State<LivePreviewPane> createState() => _LivePreviewPaneState();
}

class _LivePreviewPaneState extends State<LivePreviewPane> {
  late final WebViewController _controller;
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    _controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setNavigationDelegate(
        NavigationDelegate(
          onPageStarted: (_) {
            if (mounted) setState(() => _loading = true);
          },
          onPageFinished: (_) {
            if (mounted) setState(() => _loading = false);
          },
          onWebResourceError: (_) {
            if (mounted) setState(() => _loading = false);
          },
        ),
      );
    _load();
  }

  @override
  void didUpdateWidget(LivePreviewPane oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.url != oldWidget.url) _load();
  }

  void _load() {
    final url = widget.url;
    if (url != null) _controller.loadRequest(Uri.parse(url));
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return DecoratedBox(
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerHighest,
        border: Border(
          bottom: BorderSide(color: theme.colorScheme.outlineVariant),
        ),
      ),
      child: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 6),
            child: Row(
              children: [
                Icon(
                  Icons.phone_android,
                  size: 16,
                  color: theme.colorScheme.onSurfaceVariant,
                ),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    tr('Live preview -- what customers will see'),
                    style: theme.textTheme.labelMedium?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                ),
                if (_loading)
                  Text(tr('Updating...'), style: theme.textTheme.labelSmall),
              ],
            ),
          ),
          Expanded(
            child: Stack(
              children: [
                if (widget.url == null)
                  const Center(child: CircularProgressIndicator())
                else
                  WebViewWidget(controller: _controller),
                if (_loading && widget.url != null)
                  const Positioned(
                    top: 0,
                    left: 0,
                    right: 0,
                    child: LinearProgressIndicator(minHeight: 2),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
