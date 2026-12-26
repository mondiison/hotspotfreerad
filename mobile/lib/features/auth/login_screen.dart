import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../api/api_client.dart';
import '../../auth/auth_controller.dart';
import '../../auth/remembered_user_storage.dart';

class LoginScreen extends ConsumerStatefulWidget {
  const LoginScreen({super.key});

  @override
  ConsumerState<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends ConsumerState<LoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _emailController = TextEditingController();
  final _passwordController = TextEditingController();
  bool _submitting = false;
  String? _error;

  // Direct report (2026-12-12): "it should remember the last user ... or
  // when the user said not me then it login as new user" -- null while
  // this is still loading (shows the plain blank form for that one frame,
  // same as a device with no remembered user at all) or once "Not you?"
  // has been tapped; set once a remembered identity is actually found on
  // disk.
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

  @override
  Widget build(BuildContext context) {
    final remembered = _rememberedUser;

    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: Form(
              key: _formKey,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (remembered != null)
                    CircleAvatar(
                      radius: 32,
                      child: Text(
                        remembered.name.isNotEmpty
                            ? remembered.name[0].toUpperCase()
                            : '?',
                        style: const TextStyle(fontSize: 24),
                      ),
                    )
                  else
                    Image.asset(
                      'assets/brand/mms-radius-symbol.png',
                      height: 72,
                      semanticLabel: 'MMS Radius',
                    ),
                  const SizedBox(height: 16),
                  Text(
                    remembered != null
                        ? 'Welcome back, ${remembered.name}'
                        : 'MMS Radius',
                    textAlign: TextAlign.center,
                    style: Theme.of(context).textTheme.headlineSmall,
                  ),
                  if (remembered != null) ...[
                    const SizedBox(height: 4),
                    Text(
                      remembered.email,
                      textAlign: TextAlign.center,
                      style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                        color: Theme.of(context).colorScheme.onSurfaceVariant,
                      ),
                    ),
                  ],
                  const SizedBox(height: 32),
                  if (remembered == null)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 16),
                      child: TextFormField(
                        controller: _emailController,
                        keyboardType: TextInputType.emailAddress,
                        decoration: const InputDecoration(
                          labelText: 'Email',
                          border: OutlineInputBorder(),
                        ),
                        validator: (value) => (value == null || value.isEmpty)
                            ? 'Enter your email'
                            : null,
                      ),
                    ),
                  TextFormField(
                    controller: _passwordController,
                    obscureText: true,
                    autofocus: remembered != null,
                    decoration: const InputDecoration(
                      labelText: 'Password',
                      border: OutlineInputBorder(),
                    ),
                    validator: (value) => (value == null || value.isEmpty)
                        ? 'Enter your password'
                        : null,
                    onFieldSubmitted: (_) => _submit(),
                  ),
                  if (_error != null) ...[
                    const SizedBox(height: 16),
                    Text(
                      _error!,
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ],
                  const SizedBox(height: 24),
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
                    const SizedBox(height: 12),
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
      ),
    );
  }
}
