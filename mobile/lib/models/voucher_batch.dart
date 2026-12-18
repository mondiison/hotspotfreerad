import 'package_plan.dart';
import 'voucher.dart';

class VoucherBatchShop {
  final int id;
  final String name;

  VoucherBatchShop({required this.id, required this.name});

  factory VoucherBatchShop.fromJson(Map<String, dynamic> json) {
    return VoucherBatchShop(
      id: json['id'] as int,
      name: json['name'] as String,
    );
  }
}

class VoucherBatch {
  final int id;
  final String name;
  final String status;
  final int quantity;
  final int codeLength;
  final String? prefix;
  final String? notes;
  final String? createdAt;
  final String? archivedAt;

  /// What a printed voucher's QR code encodes, with {code} replaced per
  /// voucher (Phase 5): the hotspot sign-in, pre-filled with the code.
  final String? qrUrlTemplate;

  String? qrUrlFor(String code) =>
      qrUrlTemplate?.replaceAll('{code}', Uri.encodeComponent(code));
  final bool isExhausted;
  final VoucherBatchShop shop;
  final PackagePlan package;
  final List<Voucher> vouchers;
  // "if it's 20 voucher batch it should show 1 of 20 used" (2026-12-14) --
  // mirrors the web admin's own per-batch Sold/Used/Unused/Voided table
  // columns (vouchers-index.blade.php), never surfaced on mobile before.
  final int usedCount;
  final int unusedCount;
  final int soldCount;
  final int voidCount;

  VoucherBatch({
    required this.id,
    required this.name,
    required this.status,
    required this.quantity,
    required this.codeLength,
    this.prefix,
    this.notes,
    this.createdAt,
    this.archivedAt,
    this.qrUrlTemplate,
    this.isExhausted = false,
    required this.shop,
    required this.package,
    required this.vouchers,
    this.usedCount = 0,
    this.unusedCount = 0,
    this.soldCount = 0,
    this.voidCount = 0,
  });

  bool get isArchived => archivedAt != null;

  factory VoucherBatch.fromJson(Map<String, dynamic> json) {
    return VoucherBatch(
      id: json['id'] as int,
      name: json['name'] as String,
      status: json['status'] as String,
      quantity: json['quantity'] as int,
      codeLength: json['code_length'] as int,
      prefix: json['prefix'] as String?,
      notes: json['notes'] as String?,
      createdAt: json['created_at'] as String?,
      archivedAt: json['archived_at'] as String?,
      qrUrlTemplate: json['qr_url_template'] as String?,
      isExhausted: json['is_exhausted'] as bool? ?? false,
      shop: VoucherBatchShop.fromJson(json['shop'] as Map<String, dynamic>),
      package: PackagePlan.fromJson(json['package'] as Map<String, dynamic>),
      vouchers: (json['vouchers'] as List<dynamic>? ?? [])
          .map((e) => Voucher.fromJson(e as Map<String, dynamic>))
          .toList(),
      usedCount: json['used_vouchers_count'] as int? ?? 0,
      unusedCount: json['unused_vouchers_count'] as int? ?? 0,
      soldCount: json['sold_vouchers_count'] as int? ?? 0,
      voidCount: json['void_vouchers_count'] as int? ?? 0,
    );
  }
}
