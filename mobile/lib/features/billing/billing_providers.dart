import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_billing.dart';
import 'billing_repository.dart';

final clientBillingPlansProvider =
    FutureProvider.autoDispose<List<ClientBillingPlanOption>>((ref) {
      return ref.read(billingRepositoryProvider).fetchPlans();
    });

final clientBillingStatusProvider =
    FutureProvider.autoDispose<ClientBillingStatus>((ref) {
      return ref.read(billingRepositoryProvider).fetchStatus();
    });
