import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../widgets/empty_state.dart';
import '../../theming/app_theme.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/voucher_batch.dart';
import '../../models/voucher_summary.dart';
import 'awaiting_redemption_screen.dart';
import 'batch_detail_screen.dart';
import 'create_voucher_screen.dart';
import 'voucher_providers.dart';
import 'voucher_repository.dart';

import 'package:mobile/i18n/i18n.dart';

/// Part C (2026-12-08): this app's "Vouchers" tab. Used to also carry
/// toolbar icons for remote access, router setup, a Packages/Billing/
/// Payment-settings popup menu, and sign out -- every one of those now
/// has its own real home (Routers tab, Packages tab, the More tab) under
/// OperatorShell, so this screen goes back to being just what its name
/// says: vouchers.
///
/// Direct feedback (2026-12): added a status filter (defaulting to
/// "Unused" -- a Client glancing here wants to know what's still
/// available to sell, not wade through fully-sold/used historical
/// batches first, mirroring the identical default-unused fix made to
/// the web Client vouchers page the same day) and the "awaiting
/// redemption" banner for vouchers bought online but never claimed.
/// Converted to a ConsumerStatefulWidget (the same late-Future +
/// setState shape BrandingScreen/PaymentSettingsScreen/ReportsScreen
/// already use) since the filter needs to re-fetch on change, bypassing
/// the plain voucherBatchesProvider (which Home's own stat tile still
/// uses, unaffected by whatever filter is selected here).
///
/// Direct follow-up feedback: the always-visible chip row (five chips,
/// permanently on screen) was replaced with a search field + a filter
/// icon that reveals the status choices in a bottom sheet -- the mobile
/// equivalent of the "collapsible filter overlay" pattern this codebase's
/// admin web pages already use (a button that opens the fields, with the
/// currently-active filter still shown as its own small, always-visible
/// chip so its state is never hidden).
class BatchListScreen extends ConsumerStatefulWidget {
  const BatchListScreen({super.key, this.appBarBottom});

  /// The [Vouchers | Plans] switch, when hosted by VouchersAndPlansScreen.
  final PreferredSizeWidget? appBarBottom;

  @override
  ConsumerState<BatchListScreen> createState() => _BatchListScreenState();
}

const _defaultStatus = 'unused';

Map<String, String> get _statusOptions => <String, String>{
  '': tr('All'),
  'unused': tr('Unused'),
  'sold': tr('Sold'),
  'used': tr('Used'),
  'void': tr('Void'),
  // tenant_admin/tenant_staff-only -- see VoucherRepository.archiveBatch()'s
  // own docblock for why this never shows for a Client.
  'archived': tr('Archived'),
};

/// What the filter sheet hands back -- either a status pick (chosen
/// non-null) or a shop pick (shopTouched true, shopId/shopName carrying
/// the new value, null meaning "All shops"). Never both at once, since
/// each chip pops the sheet immediately rather than needing an "Apply"
/// step.
class _VoucherFilterChoice {
  final String? status;
  final bool shopTouched;
  final int? shopId;
  final String? shopName;

  const _VoucherFilterChoice({this.status})
    : shopTouched = false,
      shopId = null,
      shopName = null;

  const _VoucherFilterChoice.shop({this.shopId, this.shopName})
    : status = null,
      shopTouched = true;
}

class _BatchListScreenState extends ConsumerState<BatchListScreen> {
  String _status = _defaultStatus;
  String _search = '';
  int? _shopId;
  String? _shopName;
  bool _searching = false;
  final _searchController = TextEditingController();
  late Future<VoucherBatchListResult> _future;

  // Lazy loading (2026-12-29): first page with the summary, the rest as
  // you scroll.
  final List<VoucherBatch> _batches = [];
  final _scroll = ScrollController();
  int _page = 1;
  bool _hasMore = false;
  bool _loadingMore = false;
  int _seq = 0;

  @override
  void initState() {
    super.initState();
    _scroll.addListener(() {
      if (_scroll.position.pixels >= _scroll.position.maxScrollExtent - 400) {
        _loadMore();
      }
    });
    _load();
  }

  @override
  void dispose() {
    _searchController.dispose();
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _loadMore() async {
    if (!_hasMore || _loadingMore) return;
    final seq = _seq;
    setState(() => _loadingMore = true);
    try {
      final next = await ref
          .read(voucherRepositoryProvider)
          .fetchBatchesWithSummary(
            page: _page + 1,
            status: _status,
            search: _search,
            shopId: _shopId,
          );
      if (!mounted || seq != _seq) return;
      setState(() {
        _batches.addAll(next.batches);
        _page += 1;
        _hasMore = next.hasMore;
        _loadingMore = false;
      });
    } catch (_) {
      if (mounted && seq == _seq) setState(() => _loadingMore = false);
    }
  }

  void _load() {
    final seq = ++_seq;
    _loadingMore = false;
    _future = ref
        .read(voucherRepositoryProvider)
        .fetchBatchesWithSummary(
          status: _status,
          search: _search,
          shopId: _shopId,
        )
        .then((result) {
          if (seq == _seq) {
            _batches
              ..clear()
              ..addAll(result.batches);
            _page = 1;
            _hasMore = result.hasMore;
          }
          return result;
        });
  }

  Future<void> _openFilterSheet() async {
    final isClient = ref.read(authControllerProvider).user?.isClient ?? false;
    // "If tenant has more than one shop we should have Filter for shop in
    // voucher, transaction, etc.." (2026-12-14, direct request) -- a
    // single-shop tenant/Client never sees this section at all, since
    // there's no real choice to offer.
    final shops = await ref.read(shopsProvider.future);

    if (!mounted) return;

    final chosen = await showModalBottomSheet<_VoucherFilterChoice>(
      context: context,
      showDragHandle: true,
      builder: (context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                tr('Filter by status'),
                style: Theme.of(context).textTheme.titleMedium,
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: _statusOptions.entries
                    .where((entry) => entry.key != 'archived' || !isClient)
                    .map(
                      (entry) => ChoiceChip(
                        label: Text(entry.value),
                        selected: _status == entry.key,
                        onSelected: (_) =>
                            Navigator.of(context)
                                .pop(_VoucherFilterChoice(status: entry.key)),
                      ),
                    )
                    .toList(),
              ),
              if (shops.length > 1) ...[
                const SizedBox(height: 16),
                Text(
                  tr('Shop'),
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const SizedBox(height: 12),
                Wrap(
                  spacing: 8,
                  runSpacing: 8,
                  children: [
                    ChoiceChip(
                      label: Text(tr('All shops')),
                      selected: _shopId == null,
                      onSelected: (_) =>
                          Navigator.of(context)
                              .pop(const _VoucherFilterChoice.shop()),
                    ),
                    ...shops.map(
                      (shop) => ChoiceChip(
                        label: Text(shop.name),
                        selected: _shopId == shop.id,
                        onSelected: (_) => Navigator.of(context).pop(
                          _VoucherFilterChoice.shop(
                            shopId: shop.id,
                            shopName: shop.name,
                          ),
                        ),
                      ),
                    ),
                  ],
                ),
              ],
            ],
          ),
        ),
      ),
    );

    if (chosen != null) {
      setState(() {
        if (chosen.status != null) _status = chosen.status!;
        if (chosen.shopTouched) {
          _shopId = chosen.shopId;
          _shopName = chosen.shopName;
        }
        _load();
      });
    }
  }

  void _toggleSearch() {
    setState(() {
      _searching = !_searching;
      if (!_searching) {
        _searchController.clear();
        _search = '';
        _load();
      }
    });
  }

  void _onSearchChanged(String value) {
    setState(() {
      _search = value;
      _load();
    });
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final canManageVouchers = auth.user?.canManageVouchers ?? false;
    final awaitingAsync = ref.watch(voucherAwaitingRedemptionProvider);

    return Scaffold(
      appBar: AppBar(
        title: _searching
            ? TextField(
                controller: _searchController,
                autofocus: true,
                decoration: InputDecoration(
                  hintText: tr('Search batches...'),
                  border: InputBorder.none,
                ),
                onChanged: _onSearchChanged,
              )
            : Text(tr('Vouchers')),
        bottom: widget.appBarBottom,
        actions: [
          IconButton(
            icon: Icon(_searching ? Icons.close : Icons.search),
            tooltip: _searching ? tr('Close search') : tr('Search'),
            onPressed: _toggleSearch,
          ),
          IconButton(
            icon: Badge(
              isLabelVisible: _status != _defaultStatus,
              child: const Icon(Icons.filter_list),
            ),
            tooltip: tr('Filter'),
            onPressed: _openFilterSheet,
          ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: () async {
          setState(_load);
          ref.invalidate(voucherAwaitingRedemptionProvider);
        },
        child: ListView(
          controller: _scroll,
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            awaitingAsync.maybeWhen(
              data: (vouchers) => vouchers.isEmpty
                  ? const SizedBox.shrink()
                  : Card(
                      margin: const EdgeInsets.fromLTRB(16, 8, 16, 0),
                      color: Theme.of(context).colorScheme.tertiaryContainer,
                      child: ListTile(
                        dense: true,
                        visualDensity: VisualDensity.compact,
                        leading: Icon(
                          Icons.schedule,
                          color: Theme.of(context)
                              .colorScheme
                              .onTertiaryContainer,
                        ),
                        title: Text(
                          '${vouchers.length} voucher${vouchers.length == 1 ? '' : 's'} bought but not yet claimed',
                          style: TextStyle(
                            color: Theme.of(context)
                                .colorScheme
                                .onTertiaryContainer,
                          ),
                        ),
                        subtitle: Text(
                          tr('Tap to follow up with the customer'),
                          style: TextStyle(
                            color: Theme.of(context)
                                .colorScheme
                                .onTertiaryContainer,
                          ),
                        ),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => Navigator.of(context).push(
                          MaterialPageRoute(
                            builder: (_) => const AwaitingRedemptionScreen(),
                          ),
                        ),
                      ),
                    ),
              orElse: () => const SizedBox.shrink(),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 4),
              child: Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  InputChip(
                    label: Text(
                      tr('Status: :value', {
                        'value': _statusOptions[_status] ?? _status,
                      }),
                    ),
                    onPressed: _openFilterSheet,
                    onDeleted: _status == _defaultStatus
                        ? null
                        : () => setState(() {
                            _status = _defaultStatus;
                            _load();
                          }),
                  ),
                  if (_shopId != null)
                    InputChip(
                      label: Text(
                        tr('Shop: :value', {'value': _shopName ?? _shopId}),
                      ),
                      onPressed: _openFilterSheet,
                      onDeleted: () => setState(() {
                        _shopId = null;
                        _shopName = null;
                        _load();
                      }),
                    ),
                ],
              ),
            ),
            FutureBuilder<VoucherBatchListResult>(
              future: _future,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Padding(
                    padding: EdgeInsets.all(48),
                    child: Center(child: CircularProgressIndicator()),
                  );
                }
                if (snapshot.hasError) {
                  final error = snapshot.error;
                  return Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(
                      error is ApiException && error.statusCode == 403
                          ? ((auth.user?.isClient ?? false)
                                // A Client's /api/client/* token is blocked entirely by
                                // AuthorizeClientApi once its billing subscription lapses
                                // (hasUsableBillingAccess() false) -- this is the one
                                // place a 403 here means "payment overdue," not "missing
                                // staff permission," so it needs its own message.
                                ? tr(
                                    'Your subscription payment is overdue -- settle billing to regain access.',
                                  )
                                : tr(
                                    'Your account does not have permission to manage vouchers. Ask an admin to grant it.',
                                  ))
                          : tr('Could not load batches: :error', {
                              'error': error,
                            }),
                      textAlign: TextAlign.center,
                    ),
                  );
                }

                final result = snapshot.data!;
                final batches = _batches;

                return Column(
                  children: [
                    _VoucherSummaryRow(summary: result.summary),
                    if (batches.isEmpty)
                      EmptyState(
                        icon: Icons.confirmation_number_outlined,
                        title: tr('No voucher batches here'),
                        message: canManageVouchers
                            ? tr(
                                'Tap + to create one, or try a different filter.',
                              )
                            : tr('Try a different filter.'),
                      )
                    else
                      // One rounded card holding the rows (2026-12-27):
                      // keeps the list compact but in the app's card style.
                      Card(
                        margin: const EdgeInsets.fromLTRB(16, 4, 16, 96),
                        clipBehavior: Clip.antiAlias,
                        child: ListView.separated(
                          shrinkWrap: true,
                          physics: const NeverScrollableScrollPhysics(),
                          padding: const EdgeInsets.symmetric(vertical: 6),
                          itemCount: batches.length,
                          separatorBuilder: (_, _) =>
                              const Divider(height: 1, indent: 64),
                          itemBuilder: (context, index) =>
                              _BatchTile(batch: batches[index]),
                        ),
                      ),
                    if (_loadingMore)
                      const Padding(
                        padding: EdgeInsets.only(bottom: 96),
                        child: Center(
                          child: SizedBox(
                            width: 22,
                            height: 22,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          ),
                        ),
                      ),
                  ],
                );
              },
            ),
          ],
        ),
      ),
      // heroTag: see PackagesListScreen's identical fix -- OperatorShell's
      // IndexedStack keeps every tab's FAB alive at once.
      floatingActionButton: canManageVouchers
          ? FloatingActionButton(
              heroTag: 'vouchers-fab',
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const CreateVoucherScreen()),
              ),
              child: const Icon(Icons.add),
            )
          : null,
    );
  }
}

/// "On the voucher if we can show count of redeemed and unused it be
/// great" (2026-12-14, direct request) -- mirrors the web admin's own
/// "Unused"/"Used" stat tiles (VouchersIndex, vouchers-index.blade.php).
/// Scoped by whatever shop filter is active, but deliberately NOT by the
/// status/search filter -- same as the web's own summary(), this is
/// always the true aggregate for the current shop scope, not a count of
/// what's visible in the list below it.
class _VoucherSummaryRow extends StatelessWidget {
  const _VoucherSummaryRow({required this.summary});

  final VoucherSummary summary;

  @override
  Widget build(BuildContext context) {
    final stats = <(String, int, Color)>[
      (tr('Unused'), summary.unused, Colors.blueGrey),
      (tr('Sold'), summary.sold, Colors.orange),
      (tr('Used'), summary.used, Colors.green),
      (tr('Voided'), summary.voided, Colors.redAccent),
    ];

    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
      child: Row(
        children: stats
            .map(
              (stat) => Expanded(
                child: Card(
                  margin: const EdgeInsets.symmetric(horizontal: 4),
                  child: Padding(
                    padding: const EdgeInsets.symmetric(
                      vertical: 10,
                      horizontal: 4,
                    ),
                    child: Column(
                      children: [
                        Text(
                          '${stat.$2}',
                          style: TextStyle(
                            fontFamily: AppTheme.displayFont,
                            fontSize: 20,
                            fontWeight: FontWeight.w700,
                            color: stat.$3,
                          ),
                        ),
                        Text(
                          stat.$1,
                          style: Theme.of(context).textTheme.bodySmall,
                          textAlign: TextAlign.center,
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            )
            .toList(),
      ),
    );
  }
}

class _BatchTile extends StatelessWidget {
  const _BatchTile({required this.batch});

  final VoucherBatch batch;

  @override
  Widget build(BuildContext context) {
    final isVoid = batch.status == 'void';
    final archivedAt = batch.archivedAt != null
        ? DateTime.tryParse(batch.archivedAt!)?.toLocal()
        : null;

    // "the voucher page can be more compact" (2026-12-12) -- isThreeLine's
    // reserved height plus a full-size default avatar/row padding made
    // each row noticeably tall; dense/VisualDensity.compact plus a
    // smaller avatar and a single-line subtitle (everything folded onto
    // one bullet-separated line instead of wrapping onto a reserved
    // third line) cut the per-row height meaningfully with no loss of
    // information.
    return ListTile(
      dense: true,
      visualDensity: VisualDensity.compact,
      contentPadding: const EdgeInsets.symmetric(horizontal: 16),
      leading: CircleAvatar(
        radius: 18,
        backgroundColor: archivedAt != null
            ? Theme.of(context).colorScheme.surfaceContainerHighest
            : isVoid
            ? Theme.of(context).colorScheme.surfaceContainerHighest
            : Theme.of(context).colorScheme.primaryContainer,
        child: archivedAt != null
            ? const Icon(Icons.archive_outlined, size: 16)
            : Text(
                '${batch.quantity}',
                style: const TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 13,
                ),
              ),
      ),
      title: Text(batch.name, maxLines: 1, overflow: TextOverflow.ellipsis),
      subtitle: Text(
        '${batch.shop.name} • ${batch.package.name} • ${batch.usedCount} of ${batch.quantity} used'
        '${isVoid ? ' • VOID' : ''}'
        '${archivedAt != null ? ' • Archived ${_relativeTime(archivedAt)}' : ''}',
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      trailing: const Icon(Icons.chevron_right, size: 20),
      onTap: () => Navigator.of(context).push(
        MaterialPageRoute(builder: (_) => BatchDetailScreen(batchId: batch.id)),
      ),
    );
  }
}

/// A small, dependency-free "X ago" formatter -- mirrors router_list_screen
/// .dart's own identical private helper (that one isn't importable/shared
/// from here, and this is the only other place in the app that needs one,
/// so a small duplicate was simpler than extracting a shared util for two
/// call sites).
String _relativeTime(DateTime when) {
  final diff = DateTime.now().difference(when);
  if (diff.inMinutes < 1) return tr('just now');
  if (diff.inMinutes < 60)
    return tr(':inMinutesm ago', {'inMinutes': diff.inMinutes});
  if (diff.inHours < 24) return tr(':inHoursh ago', {'inHours': diff.inHours});
  return tr(':inDaysd ago', {'inDays': diff.inDays});
}
