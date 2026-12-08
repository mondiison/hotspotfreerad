import '../../models/customer_account.dart';

enum CustomerAuthStatus { bootstrapping, unauthenticated, authenticated }

class CustomerAuthState {
  final CustomerAuthStatus status;
  final CustomerAccount? account;

  const CustomerAuthState({required this.status, this.account});

  const CustomerAuthState.bootstrapping()
    : this(status: CustomerAuthStatus.bootstrapping);

  const CustomerAuthState.unauthenticated()
    : this(status: CustomerAuthStatus.unauthenticated);

  const CustomerAuthState.authenticated(CustomerAccount account)
    : this(status: CustomerAuthStatus.authenticated, account: account);
}
