import 'dart:io';

import 'package:flutter/material.dart';

import '../models/app_user.dart';
import '../theming/app_theme.dart';

/// The user's profile photo, or their initial on a brand-tinted circle
/// (2026-12-27). Used on Home, More and the Profile screen.
class UserAvatar extends StatelessWidget {
  const UserAvatar({
    super.key,
    required this.user,
    this.radius = 22,
    this.localPhotoPath,
    this.hidePhoto = false,
    this.onDark = false,
  });

  final AppUser? user;
  final double radius;

  /// A just-picked photo not uploaded yet.
  final String? localPhotoPath;

  /// Show initials even if a photo exists (photo being removed).
  final bool hidePhoto;

  /// White-on-translucent style for a dark header.
  final bool onDark;

  @override
  Widget build(BuildContext context) {
    final primary = Theme.of(context).colorScheme.primary;
    final name = user?.name ?? '';
    final initial = name.isNotEmpty ? name[0].toUpperCase() : '?';

    ImageProvider? image;
    if (!hidePhoto) {
      if (localPhotoPath != null) {
        image = FileImage(File(localPhotoPath!));
      } else if (user?.avatarUrl != null) {
        image = NetworkImage(user!.avatarUrl!);
      }
    }

    return CircleAvatar(
      radius: radius,
      backgroundColor: onDark
          ? Colors.white.withValues(alpha: 0.18)
          : primary.withValues(alpha: 0.12),
      foregroundColor: onDark ? Colors.white : primary,
      foregroundImage: image,
      onForegroundImageError: image != null ? (_, _) {} : null,
      child: Text(
        initial,
        style: TextStyle(
          fontFamily: AppTheme.displayFont,
          fontSize: radius * 0.8,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}
