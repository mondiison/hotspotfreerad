import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../api/api_client.dart' show ApiException;
import '../../auth/customer_auth_controller.dart';

import 'package:mobile/i18n/i18n.dart';

class CustomerVerifyOtpScreen extends ConsumerStatefulWidget {
  const CustomerVerifyOtpScreen({super.key, required this.phone});

  final String phone;

  @override
  ConsumerState<CustomerVerifyOtpScreen> createState() =>
      _CustomerVerifyOtpScreenState();
}

class _CustomerVerifyOtpScreenState
    extends ConsumerState<CustomerVerifyOtpScreen> {
  final _formKey = GlobalKey<FormState>();
  final _otpController = TextEditingController();
  final _pinController = TextEditingController();
  final _pinConfirmController = TextEditingController();
  bool _submitting = false;
  bool _resending = false;
  String? _error;
  String? _info;

  @override
  void dispose() {
    _otpController.dispose();
    _pinController.dispose();
    _pinConfirmController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;

    if (_pinController.text != _pinConfirmController.text) {
      setState(() => _error = tr('PINs do not match.'));
      return;
    }

    setState(() {
      _submitting = true;
      _error = null;
      _info = null;
    });

    try {
      await ref
          .read(customerAuthControllerProvider.notifier)
          .completeRegistration(
            phone: widget.phone,
            otp: _otpController.text.trim(),
            pin: _pinController.text,
            deviceName: Platform.isAndroid
                ? tr('Android device')
                : tr('Mobile device'),
          );

      // CustomerAuthController's state flips to authenticated here, which
      // reactively changes what MaterialApp.home resolves to -- but this
      // screen was reached via Navigator.push (it's not the home route
      // itself), so it would otherwise stay visible on top regardless of
      // what home now resolves to underneath. Popping back to the root
      // route is what actually reveals the new home (CustomerShell).
      if (mounted) {
        Navigator.of(context).popUntil((route) => route.isFirst);
      }
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  Future<void> _resend() async {
    setState(() {
      _resending = true;
      _error = null;
      _info = null;
    });

    try {
      await ref
          .read(customerAuthControllerProvider.notifier)
          .resendOtp(widget.phone);
      if (mounted)
        setState(() => _info = tr('A new code has been sent to your email.'));
    } on ApiException catch (e) {
      setState(() => _error = e.displayMessage);
    } finally {
      if (mounted) setState(() => _resending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Verify your email'))),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: Form(
            key: _formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  tr(
                    'Enter the code we sent to your email, then choose a PIN you\'ll use to sign in from now on.',
                  ),
                  style: Theme.of(context).textTheme.bodyMedium,
                ),
                const SizedBox(height: 24),
                TextFormField(
                  controller: _otpController,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(
                    labelText: tr('Verification code'),
                  ),
                  validator: (value) => (value == null || value.isEmpty)
                      ? tr('Enter the code')
                      : null,
                ),
                const SizedBox(height: 16),
                TextFormField(
                  controller: _pinController,
                  obscureText: true,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(
                    labelText: tr('Choose a PIN'),
                  ),
                  validator: (value) => (value == null || value.length < 4)
                      ? tr('PIN must be at least 4 digits')
                      : null,
                ),
                const SizedBox(height: 16),
                TextFormField(
                  controller: _pinConfirmController,
                  obscureText: true,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(
                    labelText: tr('Confirm PIN'),
                  ),
                  validator: (value) => (value == null || value.isEmpty)
                      ? tr('Confirm your PIN')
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
                if (_info != null) ...[
                  const SizedBox(height: 16),
                  Text(
                    _info!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.primary,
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
                      : Text(tr('Verify & continue')),
                ),
                const SizedBox(height: 16),
                TextButton(
                  onPressed: _resending ? null : _resend,
                  child: Text(
                    _resending ? tr('Sending...') : tr('Resend code'),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
