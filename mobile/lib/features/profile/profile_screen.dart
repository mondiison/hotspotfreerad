import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:image_picker/image_picker.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../models/app_user.dart';
import '../../widgets/user_avatar.dart';

import 'package:mobile/i18n/i18n.dart';

/// The signed-in user's own profile (2026-12-27): photo, name and password,
/// the same as the web profile page (POST /api/profile, or
/// /api/client/profile for a Client). Email can only be changed by an admin.
class ProfileScreen extends ConsumerStatefulWidget {
  const ProfileScreen({super.key});

  @override
  ConsumerState<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends ConsumerState<ProfileScreen> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _name;
  final _current = TextEditingController();
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  String? _newPhotoPath;
  bool _removePhoto = false;
  bool _saving = false;
  bool _showPasswords = false;

  @override
  void initState() {
    super.initState();
    _name = TextEditingController(
      text: ref.read(authControllerProvider).user?.name ?? '',
    );
  }

  @override
  void dispose() {
    _name.dispose();
    _current.dispose();
    _password.dispose();
    _confirm.dispose();
    super.dispose();
  }

  Future<void> _pickPhoto(ImageSource source) async {
    final picked = await ImagePicker().pickImage(
      source: source,
      maxWidth: 800,
      imageQuality: 85,
    );
    if (picked == null) return;
    setState(() {
      _newPhotoPath = picked.path;
      _removePhoto = false;
    });
  }

  Future<void> _choosePhoto(bool hasPhoto) async {
    final choice = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      builder: (sheetContext) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(
              leading: const Icon(Icons.photo_camera_outlined),
              title: Text(tr('Take a photo')),
              onTap: () => Navigator.pop(sheetContext, 'camera'),
            ),
            ListTile(
              leading: const Icon(Icons.photo_library_outlined),
              title: Text(tr('Choose from gallery')),
              onTap: () => Navigator.pop(sheetContext, 'gallery'),
            ),
            if (hasPhoto)
              ListTile(
                leading: const Icon(Icons.delete_outline),
                title: Text(tr('Remove photo')),
                onTap: () => Navigator.pop(sheetContext, 'remove'),
              ),
          ],
        ),
      ),
    );
    if (!mounted || choice == null) return;
    if (choice == 'remove') {
      setState(() {
        _newPhotoPath = null;
        _removePhoto = true;
      });
    } else {
      await _pickPhoto(
        choice == 'camera' ? ImageSource.camera : ImageSource.gallery,
      );
    }
  }

  Future<void> _save() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() => _saving = true);

    try {
      final form = FormData.fromMap({
        'name': _name.text.trim(),
        if (_removePhoto) 'remove_avatar': '1',
        if (_newPhotoPath != null)
          'avatar': await MultipartFile.fromFile(_newPhotoPath!),
        if (_password.text.isNotEmpty) ...{
          'current_password': _current.text,
          'password': _password.text,
          'password_confirmation': _confirm.text,
        },
      });
      final response = await ref
          .read(apiClientProvider)
          .postForm(
            (ref.read(authControllerProvider).user?.isClient ?? false)
                ? '/client/profile'
                : '/profile',
            form,
          );
      ref
          .read(authControllerProvider.notifier)
          .updateUser(
            AppUser.fromJson(response['data'] as Map<String, dynamic>),
          );
      if (!mounted) return;
      _current.clear();
      _password.clear();
      _confirm.clear();
      setState(() {
        _newPhotoPath = null;
        _removePhoto = false;
      });
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(tr('Profile saved'))));
    } on ApiException catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(e.displayMessage)));
    } catch (_) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(tr('Could not save. Please try again.'))),
      );
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    final theme = Theme.of(context);
    final hasPhoto =
        !_removePhoto && (_newPhotoPath != null || user?.avatarUrl != null);

    return Scaffold(
      appBar: AppBar(title: Text(tr('Profile'))),
      body: Form(
        key: _formKey,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(20, 8, 20, 32),
          children: [
            Center(
              child: Stack(
                children: [
                  UserAvatar(
                    user: user,
                    radius: 48,
                    localPhotoPath: _newPhotoPath,
                    hidePhoto: _removePhoto,
                  ),
                  Positioned(
                    right: 0,
                    bottom: 0,
                    child: Material(
                      color: theme.colorScheme.primary,
                      shape: const CircleBorder(),
                      child: IconButton(
                        tooltip: tr('Change photo'),
                        icon: const Icon(
                          Icons.photo_camera,
                          color: Colors.white,
                          size: 20,
                        ),
                        onPressed: () => _choosePhoto(hasPhoto),
                      ),
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
            Text(
              user?.email ?? '',
              textAlign: TextAlign.center,
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
            const SizedBox(height: 24),
            TextFormField(
              controller: _name,
              textCapitalization: TextCapitalization.words,
              decoration: InputDecoration(
                labelText: tr('Name'),
                prefixIcon: Icon(Icons.person_outline),
              ),
              validator: (value) => (value == null || value.trim().isEmpty)
                  ? tr('Enter your name')
                  : null,
            ),
            const SizedBox(height: 28),
            Text(tr('Change password'), style: theme.textTheme.titleSmall),
            const SizedBox(height: 4),
            Text(
              tr('Leave blank to keep your current password.'),
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _current,
              obscureText: !_showPasswords,
              decoration: InputDecoration(
                labelText: tr('Current password'),
                prefixIcon: Icon(Icons.lock_outline),
              ),
              validator: (value) =>
                  _password.text.isNotEmpty && (value == null || value.isEmpty)
                  ? tr('Enter your current password')
                  : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _password,
              obscureText: !_showPasswords,
              decoration: InputDecoration(
                labelText: tr('New password'),
                prefixIcon: Icon(Icons.lock_reset),
              ),
              validator: (value) =>
                  value != null && value.isNotEmpty && value.length < 8
                  ? tr('Use at least 8 characters')
                  : null,
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _confirm,
              obscureText: !_showPasswords,
              decoration: InputDecoration(
                labelText: tr('Confirm new password'),
                prefixIcon: Icon(Icons.lock_reset),
              ),
              validator: (value) =>
                  _password.text.isNotEmpty && value != _password.text
                  ? tr('Passwords don\'t match')
                  : null,
            ),
            CheckboxListTile(
              contentPadding: EdgeInsets.zero,
              controlAffinity: ListTileControlAffinity.leading,
              value: _showPasswords,
              onChanged: (v) => setState(() => _showPasswords = v ?? false),
              title: Text(tr('Show passwords')),
            ),
            const SizedBox(height: 12),
            FilledButton(
              onPressed: _saving ? null : _save,
              child: _saving
                  ? const SizedBox(
                      height: 20,
                      width: 20,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                        color: Colors.white,
                      ),
                    )
                  : Text(tr('Save changes')),
            ),
          ],
        ),
      ),
    );
  }
}
