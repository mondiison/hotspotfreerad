import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../models/client_support.dart';
import 'support_repository.dart';

final clientSupportProvider = FutureProvider.autoDispose<ClientSupportInfo>((
  ref,
) {
  return ref.read(supportRepositoryProvider).fetch();
});
