import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../models/customer_subscription.dart';
import '../../auth/customer_auth_controller.dart';

final homeRepositoryProvider = Provider<HomeRepository>((ref) {
  return HomeRepository(ref);
});

class HomeRepository {
  final Ref _ref;

  HomeRepository(this._ref);

  Future<List<CustomerSubscription>> fetchSubscriptions() async {
    final client = _ref.read(customerApiClientProvider);
    final response = await client.get('/subscriptions');
    final data = response['subscriptions'] as List<dynamic>;
    return data
        .map((e) => CustomerSubscription.fromJson(e as Map<String, dynamic>))
        .toList();
  }
}
