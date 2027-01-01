import 'package:flutter/material.dart';
import 'package:mobile/i18n/i18n.dart';

class _OnboardingSlide {
  const _OnboardingSlide({
    required this.icon,
    required this.title,
    required this.body,
  });

  final IconData icon;
  final String title;
  final String body;
}

List<_OnboardingSlide> get _slides => [
  _OnboardingSlide(
    icon: Icons.wifi_tethering,
    title: tr('Check your plan anytime'),
    body: tr(
      'See how much time and data you have left on every active plan, at a glance.',
    ),
  ),
  _OnboardingSlide(
    icon: Icons.inventory_2_outlined,
    title: tr('Buy a package in seconds'),
    body: tr(
      'Browse shops near you, pick a package, and pay with your usual bank app or card.',
    ),
  ),
  _OnboardingSlide(
    icon: Icons.confirmation_number_outlined,
    title: tr('Redeem vouchers on any device'),
    body: tr(
      'Got a printed code or one from a friend? Redeem it here and get connected.',
    ),
  ),
  _OnboardingSlide(
    icon: Icons.notifications_outlined,
    title: tr('Never miss an expiry'),
    body: tr(
      'Get notified before your plan runs out, and whenever a payment is confirmed.',
    ),
  ),
];

/// Shown once on first launch, ahead of the login screen (see
/// OnboardingService/onboardingSeenProvider in main_customer.dart) -- a
/// short, skippable explainer, not a requirement to proceed.
class CustomerOnboardingScreen extends StatefulWidget {
  const CustomerOnboardingScreen({super.key, required this.onDone});

  final VoidCallback onDone;

  @override
  State<CustomerOnboardingScreen> createState() =>
      _CustomerOnboardingScreenState();
}

class _CustomerOnboardingScreenState extends State<CustomerOnboardingScreen> {
  final _controller = PageController();
  int _index = 0;

  bool get _isLastSlide => _index == _slides.length - 1;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  void _next() {
    if (_isLastSlide) {
      widget.onDone();
      return;
    }
    _controller.nextPage(
      duration: const Duration(milliseconds: 250),
      curve: Curves.easeOut,
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Column(
          children: [
            Align(
              alignment: Alignment.topRight,
              child: Padding(
                padding: const EdgeInsets.all(8),
                child: TextButton(
                  onPressed: widget.onDone,
                  child: Text(tr('Skip')),
                ),
              ),
            ),
            Expanded(
              child: PageView.builder(
                controller: _controller,
                itemCount: _slides.length,
                onPageChanged: (index) => setState(() => _index = index),
                itemBuilder: (context, index) =>
                    _SlideContent(slide: _slides[index]),
              ),
            ),
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 16),
              child: Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: List.generate(
                  _slides.length,
                  (dotIndex) => AnimatedContainer(
                    duration: const Duration(milliseconds: 200),
                    margin: const EdgeInsets.symmetric(horizontal: 4),
                    width: dotIndex == _index ? 20 : 8,
                    height: 8,
                    decoration: BoxDecoration(
                      color: dotIndex == _index
                          ? Theme.of(context).colorScheme.primary
                          : Theme.of(context).colorScheme.outlineVariant,
                      borderRadius: BorderRadius.circular(4),
                    ),
                  ),
                ),
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
              child: SizedBox(
                width: double.infinity,
                child: FilledButton(
                  onPressed: _next,
                  child: Text(_isLastSlide ? tr('Get started') : tr('Next')),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _SlideContent extends StatelessWidget {
  const _SlideContent({required this.slide});

  final _OnboardingSlide slide;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(32),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          Container(
            width: 148,
            height: 148,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              gradient: LinearGradient(
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
                colors: [
                  Theme.of(context).colorScheme.primary,
                  const Color(0xFF0B1110),
                ],
              ),
            ),
            child: Icon(slide.icon, size: 64, color: const Color(0xFF2EE9C9)),
          ),
          const SizedBox(height: 32),
          Text(
            slide.title,
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.headlineSmall,
          ),
          const SizedBox(height: 16),
          Text(
            slide.body,
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.bodyLarge,
          ),
        ],
      ),
    );
  }
}
