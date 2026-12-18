import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/features/printing/voucher_pdf_builder.dart';
import 'package:mobile/models/voucher_batch.dart';

VoucherBatch _batch(int count) => VoucherBatch.fromJson({
  'id': 1,
  'name': 'Batch',
  'status': 'active',
  'quantity': count,
  'code_length': 8,
  'qr_url_template': 'http://wifi.example.com/login?voucher={code}',
  'shop': {'id': 1, 'name': 'Main Shop'},
  'package': {
    'id': 1,
    'name': '1 Hour',
    'price': 200,
    'currency': 'NGN',
    'limit_uptime_seconds': 3600,
    'data_limit_bytes': null,
    'speed_limit_profile': '5M/5M',
    'service_type': 'hotspot',
  },
  'vouchers': [
    for (var i = 0; i < count; i++)
      {'id': i, 'code': 'CODE$i', 'status': i.isEven ? 'unused' : 'used'},
  ],
});

void main() {
  test('per-page counts match the web VoucherPrintLayout geometry', () {
    // Same A4 math as App\Support\VoucherPrintLayout::geometry().
    expect(VoucherPrintLayout.standard.perPage, 15);
    expect(VoucherPrintLayout.compact.perPage, 50);
    expect(VoucherPrintLayout.strips.perPage, 96);
    expect(VoucherPrintLayout.compact.pagesFor(51), 2);
    expect(VoucherPrintLayout.strips.pagesFor(0), 0);
  });

  test('QR links pre-fill the code, and QR PDFs build', () async {
    final batch = _batch(4);
    expect(
      batch.qrUrlFor('AB C'),
      'http://wifi.example.com/login?voucher=AB%20C',
    );
    for (final layout in VoucherPrintLayout.values) {
      final bytes = await VoucherPdfBuilder.build(
        batch,
        batch.vouchers,
        layout,
        withQr: true,
      );
      expect(bytes.length, greaterThan(1000), reason: layout.label);
    }
  });

  test('builds a PDF for every layout', () async {
    final batch = _batch(60);
    for (final layout in VoucherPrintLayout.values) {
      final bytes = await VoucherPdfBuilder.build(
        batch,
        batch.vouchers,
        layout,
      );
      expect(bytes.length, greaterThan(1000), reason: layout.label);
    }
  });
}
