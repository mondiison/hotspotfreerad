import 'package:flutter/material.dart';

/// One page of a list from a paginated Laravel API (2026-12-29): the rows
/// plus whether another page exists (`meta.current_page` < `meta.last_page`).
class PageResult<T> {
  final List<T> items;
  final bool hasMore;

  const PageResult(this.items, this.hasMore);

  static PageResult<T> fromResponse<T>(
    Map<String, dynamic> response,
    T Function(Map<String, dynamic>) parse,
  ) {
    final items = (response['data'] as List<dynamic>)
        .map((e) => parse(e as Map<String, dynamic>))
        .toList();
    final meta = response['meta'] as Map<String, dynamic>?;
    final current = (meta?['current_page'] as num?)?.toInt() ?? 1;
    final last = (meta?['last_page'] as num?)?.toInt() ?? 1;

    return PageResult(items, current < last);
  }
}

/// Lazy loading for long lists (2026-12-29): loads page 1, then the next
/// page whenever the list is scrolled near the bottom. A newer reload (a
/// filter change, pull to refresh) always wins over an older page still in
/// flight.
mixin PagedLoader<W extends StatefulWidget, T> on State<W> {
  final List<T> items = [];
  final ScrollController scrollController = ScrollController();
  Object? loadError;
  bool loadingFirst = true;
  bool loadingMore = false;

  /// Reloading (new filter, refresh) while old rows are still shown.
  bool reloading = false;
  bool hasMore = false;
  int _page = 0;
  int _seq = 0;

  Future<PageResult<T>> fetchPage(int page);

  @override
  void initState() {
    super.initState();
    scrollController.addListener(() {
      final position = scrollController.position;
      if (position.pixels >= position.maxScrollExtent - 400) {
        loadMore();
      }
    });
  }

  @override
  void dispose() {
    scrollController.dispose();
    super.dispose();
  }

  /// Start again from page 1 (keeps the current rows on screen until the
  /// new ones arrive).
  Future<void> reload() async {
    final seq = ++_seq;
    setState(() {
      loadingFirst = items.isEmpty;
      reloading = items.isNotEmpty;
      loadingMore = false;
      loadError = null;
    });
    try {
      final result = await fetchPage(1);
      if (!mounted || seq != _seq) return;
      setState(() {
        items
          ..clear()
          ..addAll(result.items);
        _page = 1;
        hasMore = result.hasMore;
        loadingFirst = false;
        reloading = false;
      });
      _fillScreen();
    } catch (e) {
      if (!mounted || seq != _seq) return;
      setState(() {
        loadError = e;
        loadingFirst = false;
        reloading = false;
      });
    }
  }

  /// A first page shorter than the screen can't be scrolled, so fetch the
  /// next one straight away.
  void _fillScreen() {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || !scrollController.hasClients) return;
      if (scrollController.position.maxScrollExtent <= 0) loadMore();
    });
  }

  Future<void> loadMore() async {
    if (!hasMore || loadingMore || loadingFirst) return;
    final seq = _seq;
    setState(() => loadingMore = true);
    try {
      final result = await fetchPage(_page + 1);
      if (!mounted || seq != _seq) return;
      setState(() {
        items.addAll(result.items);
        _page += 1;
        hasMore = result.hasMore;
        loadingMore = false;
      });
      _fillScreen();
    } catch (_) {
      // Leave hasMore on so scrolling again retries.
      if (mounted && seq == _seq) setState(() => loadingMore = false);
    }
  }

  /// The spinner row at the end of the list while the next page loads.
  Widget loadMoreFooter() => Padding(
    padding: const EdgeInsets.symmetric(vertical: 20),
    child: Center(
      child: loadingMore
          ? const SizedBox(
              width: 22,
              height: 22,
              child: CircularProgressIndicator(strokeWidth: 2),
            )
          : const SizedBox.shrink(),
    ),
  );
}
