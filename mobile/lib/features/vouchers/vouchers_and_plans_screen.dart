import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../packages/packages_list_screen.dart';
import 'batch_list_screen.dart';

import 'package:mobile/i18n/i18n.dart';

/// Which half of the Vouchers tab is showing: 0 = Vouchers, 1 = Plans.
/// A provider (not local state) so Home's "Plans" tile can switch to it
/// before jumping to the Vouchers tab.
class VouchersSegmentNotifier extends Notifier<int> {
  @override
  int build() => 0;

  void show(int segment) => state = segment;
}

final vouchersSegmentProvider = NotifierProvider<VouchersSegmentNotifier, int>(
  VouchersSegmentNotifier.new,
);

/// The Vouchers tab with a [Vouchers | Plans] switch (2026-12-18, Phase 1).
/// Plans live here because most plan use happens while creating vouchers.
/// Each half keeps its own AppBar (title, search/filter actions, FAB); the
/// switch sits in the AppBar's bottom slot of whichever half is showing.
/// Both halves stay mounted (IndexedStack) so switching keeps scroll and
/// filter state.
class VouchersAndPlansScreen extends ConsumerWidget {
  const VouchersAndPlansScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final segment = ref.watch(vouchersSegmentProvider);
    final toggle = _SegmentToggle(
      segment: segment,
      onChanged: ref.read(vouchersSegmentProvider.notifier).show,
    );

    return IndexedStack(
      index: segment,
      children: [
        BatchListScreen(appBarBottom: toggle),
        PackagesListScreen(appBarBottom: toggle),
      ],
    );
  }
}

class _SegmentToggle extends StatelessWidget implements PreferredSizeWidget {
  const _SegmentToggle({required this.segment, required this.onChanged});

  final int segment;
  final ValueChanged<int> onChanged;

  @override
  Size get preferredSize => const Size.fromHeight(56);

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 10),
      child: SizedBox(
        width: double.infinity,
        child: SegmentedButton<int>(
          showSelectedIcon: false,
          segments: [
            ButtonSegment(
              value: 0,
              label: Text(tr('Vouchers')),
              icon: Icon(Icons.confirmation_number_outlined),
            ),
            ButtonSegment(
              value: 1,
              label: Text(tr('Plans')),
              icon: Icon(Icons.inventory_2_outlined),
            ),
          ],
          selected: {segment},
          onSelectionChanged: (selection) => onChanged(selection.first),
        ),
      ),
    );
  }
}
