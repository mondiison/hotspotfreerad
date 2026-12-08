/// One entry of PaymentGatewayCatalog::credentialFields()/selectFields()
/// for a single gateway -- backs the dynamic form
/// Api\Client\PaymentSettingsController::show() drives, mirroring the web
/// PaymentSettingsCard's own field-driven rendering.
class PaymentGatewayOption {
  final String key;
  final String name;

  /// field key -> display label (e.g. "secret_key" -> "Secret Key").
  final Map<String, String> fields;

  /// Which of [fields]' keys should be masked/obscured on screen.
  final List<String> secretFields;

  /// field key -> (option value -> option label), for a field that
  /// renders as a dropdown (e.g. "environment") instead of free text.
  final Map<String, Map<String, String>> selectFields;

  PaymentGatewayOption({
    required this.key,
    required this.name,
    required this.fields,
    required this.secretFields,
    required this.selectFields,
  });

  factory PaymentGatewayOption.fromJson(Map<String, dynamic> json) {
    return PaymentGatewayOption(
      key: json['key'] as String,
      name: json['name'] as String,
      fields: (json['fields'] as Map<String, dynamic>? ?? {}).map(
        (k, v) => MapEntry(k, v as String),
      ),
      secretFields: (json['secret_fields'] as List<dynamic>? ?? [])
          .map((e) => e as String)
          .toList(),
      selectFields: (json['select_fields'] as Map<String, dynamic>? ?? {}).map(
        (k, v) => MapEntry(
          k,
          (v as Map<String, dynamic>).map(
            (ok, ov) => MapEntry(ok, ov as String),
          ),
        ),
      ),
    );
  }
}

/// One entry of PaymentGatewayCatalog::tenantReadiness() -- a plain-English
/// "is this field saved" badge, shown next to the form rather than making
/// the admin guess from a blank/filled text box alone (a saved secret
/// never round-trips back to the client, so the field itself always looks
/// empty either way).
class PaymentReadinessEntry {
  final String label;
  final String readyBadge;
  final String missingBadge;
  final bool ready;
  final String hint;

  PaymentReadinessEntry({
    required this.label,
    required this.readyBadge,
    required this.missingBadge,
    required this.ready,
    required this.hint,
  });

  factory PaymentReadinessEntry.fromJson(Map<String, dynamic> json) {
    return PaymentReadinessEntry(
      label: json['label'] as String,
      readyBadge: json['ready_badge'] as String,
      missingBadge: json['missing_badge'] as String,
      ready: json['ready'] as bool? ?? false,
      hint: json['hint'] as String,
    );
  }
}

/// Backs GET /api/client/shops/{shop}/payment-settings.
class PaymentSettingsSnapshot {
  final bool walletEnabled;
  final String? walletGatewayName;
  final String currentGateway;
  final List<PaymentGatewayOption> gateways;
  final Map<String, PaymentReadinessEntry> readiness;

  PaymentSettingsSnapshot({
    required this.walletEnabled,
    this.walletGatewayName,
    required this.currentGateway,
    required this.gateways,
    required this.readiness,
  });

  factory PaymentSettingsSnapshot.fromJson(Map<String, dynamic> json) {
    return PaymentSettingsSnapshot(
      walletEnabled: json['wallet_enabled'] as bool? ?? false,
      walletGatewayName: json['wallet_gateway_name'] as String?,
      currentGateway: json['current_gateway'] as String,
      gateways: (json['gateways'] as List<dynamic>? ?? [])
          .map((e) => PaymentGatewayOption.fromJson(e as Map<String, dynamic>))
          .toList(),
      // Laravel JSON-encodes PaymentGatewayCatalog::tenantReadiness()'s
      // associative (string-keyed) array as a JSON object, not an array --
      // a Map here, not a List.
      readiness: (json['readiness'] as Map<String, dynamic>? ?? {}).map(
        (k, v) => MapEntry(
          k,
          PaymentReadinessEntry.fromJson(v as Map<String, dynamic>),
        ),
      ),
    );
  }
}
