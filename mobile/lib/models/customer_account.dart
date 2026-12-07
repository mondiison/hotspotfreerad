class CustomerAccount {
  final int id;
  final String phone;
  final String? name;
  final String email;

  CustomerAccount({
    required this.id,
    required this.phone,
    this.name,
    required this.email,
  });

  factory CustomerAccount.fromJson(Map<String, dynamic> json) {
    return CustomerAccount(
      id: json['id'] as int,
      phone: json['phone'] as String,
      name: json['name'] as String?,
      email: json['email'] as String,
    );
  }
}
