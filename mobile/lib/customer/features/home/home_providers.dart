import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../models/customer_subscription.dart';
import 'home_repository.dart';

final subscriptionsProvider =
    FutureProvider.autoDispose<List<CustomerSubscription>>((ref) {
      return ref.read(homeRepositoryProvider).fetchSubscriptions();
    });
