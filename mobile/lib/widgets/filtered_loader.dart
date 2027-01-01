import 'dart:async';

import 'package:flutter/material.dart';
import 'package:mobile/i18n/i18n.dart';

/// Loading for filterable list screens (2026-12-28). Keeps the last results
/// on screen while a new filter loads (a thin progress bar shows instead of
/// wiping everything to a spinner), and ignores an older response that
/// arrives after a newer filter was picked.
mixin FilteredLoader<T extends StatefulWidget> on State<T> {
  Map<String, dynamic>? data;
  Object? loadError;
  bool loading = false;
  int _seq = 0;

  Future<Map<String, dynamic>> fetch();

  Future<void> reload() async {
    final seq = ++_seq;
    setState(() => loading = true);
    try {
      final result = await fetch();
      if (!mounted || seq != _seq) return;
      setState(() {
        data = result;
        loadError = null;
      });
    } catch (e) {
      if (!mounted || seq != _seq) return;
      setState(() => loadError = e);
    } finally {
      if (mounted && seq == _seq) setState(() => loading = false);
    }
  }
}

/// Search box that searches as you type (after a short pause) and has a
/// clear button.
class LiveSearchField extends StatefulWidget {
  const LiveSearchField({
    super.key,
    required this.hint,
    required this.onChanged,
  });

  final String hint;
  final ValueChanged<String> onChanged;

  @override
  State<LiveSearchField> createState() => _LiveSearchFieldState();
}

class _LiveSearchFieldState extends State<LiveSearchField> {
  final _controller = TextEditingController();
  Timer? _debounce;

  @override
  void dispose() {
    _debounce?.cancel();
    _controller.dispose();
    super.dispose();
  }

  void _changed(String value) {
    setState(() {});
    _debounce?.cancel();
    _debounce = Timer(
      const Duration(milliseconds: 400),
      () => widget.onChanged(value.trim()),
    );
  }

  @override
  Widget build(BuildContext context) {
    return TextField(
      controller: _controller,
      decoration: InputDecoration(
        hintText: widget.hint,
        prefixIcon: const Icon(Icons.search),
        suffixIcon: _controller.text.isEmpty
            ? null
            : IconButton(
                tooltip: tr('Clear'),
                icon: const Icon(Icons.close),
                onPressed: () {
                  _controller.clear();
                  _debounce?.cancel();
                  setState(() {});
                  widget.onChanged('');
                },
              ),
      ),
      textInputAction: TextInputAction.search,
      onChanged: _changed,
      onSubmitted: (value) {
        _debounce?.cancel();
        widget.onChanged(value.trim());
      },
    );
  }
}
