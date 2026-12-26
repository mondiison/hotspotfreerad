import 'package:flutter/material.dart';

/// Keeps every screen clear of the phone's own back/home/recents buttons
/// (2026-12-26). Recent Android versions draw apps edge to edge, so content
/// runs underneath that bar, and any list that sets its own padding loses
/// Flutter's automatic bottom space -- the last items ended up hidden behind
/// the system buttons (reported on the router pages). Wrapping the whole app
/// once fixes every screen, including ones added later. The strip is white
/// to match the bottom tab bar.
class SystemNavInset extends StatelessWidget {
  const SystemNavInset({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    return ColoredBox(
      color: Colors.white,
      child: SafeArea(top: false, left: false, right: false, child: child),
    );
  }
}
