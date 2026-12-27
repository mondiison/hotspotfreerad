import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../auth/remembered_user_storage.dart';
import '../../theming/app_theme.dart';

/// Operator sign-in (redesigned 2026-12-27 to match the web sign-in pages):
/// a dark brand header, then a plain white form with show/hide password,
/// one error banner and a "Forgot password?" link to the web reset page.
class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key});

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> {
  static const _night = Color(0xFF0B1110);
  static const _teal = Color(0xFF0F766E);
  static const _mint = Color(0xFF2EE9C9);

  final _formKey = GlobalKey<FormState>();
  final _emailController = TextEditingController();
  final _passwordController = TextEditingController();
  bool _submitting = false;
  bool _showPassword = false;
  String? _error;

  // Direct report (2026-12-12): "it should remember the last user ... or
  // when the user said not me then it login as new user" -- null while
  // this is still loading or once "Not you?" has been tapped.
  RememberedUser? _rememberedUser;

  @override
  void initState() {
    super.initState();
    _loadRememberedUser();
  }

  Future<void> _loadRememberedUser() async {
    final remembered = await ref.read(rememberedUserStorageProvider).read();
    if (!mounted) return;
    setState(() {
      _rememberedUser = remembered;
      if (remembered != null) _emailController.text = remembered.email;
    });
  }

  Future<void> _useDifferentAccount() async {
    await ref.read(rememberedUserStorageProvider).clear();
    if (!mounted) return;
    setState(() {
      _rememberedUser = null;
      _emailController.clear();
      _passwordController.clear();
      _error = null;
    });
  }

  @override
  void dispose() {
    _emailController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;

    setState(() {
      _submitting = true;
      _error = null;
    });

    try {
      await ref
          .read(authControllerProvider.notifier)
          .login(
            _emailController.text.trim(),
            _passwordController.text,
            // A stable per-install label, not something the user types --
            // see AuthController.login()/the backend's own docblock for why
            // this replaces (rather than accumulates) a token per device.
            Platform.isAndroid ? 'Android device' : 'Mobile device',
          );
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  /// The web "forgot password" page on the same server the app talks to.
  Future<void> _openForgotPassword() async {
    var site = ApiClient.baseUrl;
    if (site.endsWith('/')) site = site.substring(0, site.length - 1);
    if (site.endsWith('/api')) site = site.substring(0, site.length - 4);
    await launchUrl(
      Uri.parse('$site/forgot-password'),
      mode: LaunchMode.externalApplication,
    );
  }

  @override
  Widget build(BuildContext context) {
    final remembered = _rememberedUser;
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Scaffold(
      backgroundColor: Colors.white,
      body: SingleChildScrollView(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _BrandHeader(night: _night, teal: _teal, mint: _mint),
            SafeArea(
              top: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(24, 28, 24, 24),
                child: Form(
                  key: _formKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (remembered != null) ...[
                        Row(
                          children: [
                            CircleAvatar(
                              radius: 24,
                              backgroundColor: _teal.withValues(alpha: 0.12),
                              foregroundColor: _teal,
                              child: Text(
                                remembered.name.isNotEmpty
                                    ? remembered.name[0].toUpperCase()
                                    : '?',
                                style: const TextStyle(
                                  fontFamily: AppTheme.displayFont,
                                  fontSize: 20,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ),
                            const SizedBox(width: 14),
                            Expanded(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    'Welcome back, ${remembered.name}',
                                    style: theme.textTheme.titleLarge,
                                  ),
                                  const SizedBox(height: 2),
                                  Text(
                                    remembered.email,
                                    style: theme.textTheme.bodyMedium?.copyWith(
                                      color: muted,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ],
                        ),
                      ] else ...[
                        Text('Welcome', style: theme.textTheme.headlineSmall),
                        const SizedBox(height: 4),
                        Text(
                          'Sign in to manage your Wi-Fi business.',
                          style: theme.textTheme.bodyMedium?.copyWith(
                            color: muted,
                          ),
                        ),
                      ],
                      const SizedBox(height: 24),
                      if (_error != null) ...[
                        _ErrorBanner(message: _error!),
                        const SizedBox(height: 16),
                      ],
                      if (remembered == null) ...[
                        TextFormField(
                          controller: _emailController,
                          keyboardType: TextInputType.emailAddress,
                          autofillHints: const [AutofillHints.email],
                          textInputAction: TextInputAction.next,
                          decoration: const InputDecoration(
                            labelText: 'Email',
                            prefixIcon: Icon(Icons.mail_outline),
                          ),
                          validator: (value) => (value == null || value.isEmpty)
                              ? 'Enter your email'
                              : null,
                        ),
                        const SizedBox(height: 16),
                      ],
                      TextFormField(
                        controller: _passwordController,
                        obscureText: !_showPassword,
                        autofocus: remembered != null,
                        autofillHints: const [AutofillHints.password],
                        decoration: InputDecoration(
                          labelText: 'Password',
                          prefixIcon: const Icon(Icons.lock_outline),
                          suffixIcon: IconButton(
                            tooltip: _showPassword
                                ? 'Hide password'
                                : 'Show password',
                            icon: Icon(
                              _showPassword
                                  ? Icons.visibility_off_outlined
                                  : Icons.visibility_outlined,
                            ),
                            onPressed: () =>
                                setState(() => _showPassword = !_showPassword),
                          ),
                        ),
                        validator: (value) => (value == null || value.isEmpty)
                            ? 'Enter your password'
                            : null,
                        onFieldSubmitted: (_) => _submit(),
                      ),
                      Align(
                        alignment: Alignment.centerRight,
                        child: TextButton(
                          onPressed: _openForgotPassword,
                          child: const Text('Forgot password?'),
                        ),
                      ),
                      const SizedBox(height: 8),
                      ElevatedButton(
                        onPressed: _submitting ? null : _submit,
                        child: _submitting
                            ? const SizedBox(
                                height: 20,
                                width: 20,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2,
                                  color: Colors.white,
                                ),
                              )
                            : Text(remembered != null ? 'Continue' : 'Sign in'),
                      ),
                      if (remembered != null) ...[
                        const SizedBox(height: 8),
                        TextButton(
                          onPressed: _submitting ? null : _useDifferentAccount,
                          child: const Text('Not you? Use a different account'),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Dark brand band at the top: logo, "MMS Radius" and the tagline.
class _BrandHeader extends StatelessWidget {
  const _BrandHeader({
    required this.night,
    required this.teal,
    required this.mint,
  });

  final Color night;
  final Color teal;
  final Color mint;

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: BoxDecoration(
        borderRadius: const BorderRadius.vertical(bottom: Radius.circular(28)),
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [teal.withValues(alpha: 0.95), night, night],
          stops: const [0, 0.55, 1],
        ),
      ),
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(24, 28, 24, 32),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(6),
                    decoration: BoxDecoration(
                      color: Colors.white,
                      borderRadius: BorderRadius.circular(12),
                    ),
                    child: Image.asset(
                      'assets/brand/mms-radius-symbol.png',
                      height: 32,
                      semanticLabel: 'MMS Radius logo',
                    ),
                  ),
                  const SizedBox(width: 12),
                  Text.rich(
                    const TextSpan(
                      children: [
                        TextSpan(
                          text: 'MMS',
                          style: TextStyle(fontWeight: FontWeight.w700),
                        ),
                        TextSpan(text: ' Radius'),
                      ],
                    ),
                    style: const TextStyle(
                      fontFamily: AppTheme.displayFont,
                      fontSize: 20,
                      letterSpacing: 1.4,
                      color: Colors.white,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 28),
              const Text(
                'Sell Wi-Fi. Get paid.',
                style: TextStyle(
                  fontFamily: AppTheme.displayFont,
                  fontSize: 26,
                  height: 1.15,
                  fontWeight: FontWeight.w700,
                  color: Colors.white,
                ),
              ),
              Text(
                'Run it from your phone.',
                style: TextStyle(
                  fontFamily: AppTheme.displayFont,
                  fontSize: 26,
                  height: 1.15,
                  fontWeight: FontWeight.w700,
                  color: mint,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _ErrorBanner extends StatelessWidget {
  const _ErrorBanner({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    final error = Theme.of(context).colorScheme.error;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: error.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: error.withValues(alpha: 0.3)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(Icons.error_outline, color: error, size: 20),
          const SizedBox(width: 10),
          Expanded(
            child: Text(message, style: TextStyle(color: error)),
          ),
        ],
      ),
    );
  }
}
