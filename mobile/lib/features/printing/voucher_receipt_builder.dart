import 'package:esc_pos_utils_plus/esc_pos_utils_plus.dart';

import '../../models/voucher.dart';
import '../../models/voucher_batch.dart';

/// Builds the ESC/POS byte stream for one batch's vouchers -- mirrors the
/// web admin's own voucher print content (shop name, plan, code, price,
/// duration) translated into raw printer commands, not a shared template:
/// the rendering targets (raster HTML/CSS vs. a thermal printer's own
/// command language) are fundamentally different, but the same *content
/// fields* are used.
///
/// [compact] (2026-12-18, "compact printing"): the shop/plan header prints
/// once at the top, each voucher is just its code plus one price/duration
/// line, separated by a dashed tear line with no blank paper fed between
/// them. Standard mode keeps one full self-contained ticket per voucher.
/// Plain ASCII only ("-", not "•"), since many cheap printers' default
/// code page can't render bullets.
///
/// [withQr] (Phase 5) prints a QR code under each code that opens the
/// hotspot sign-in with the code filled in.
class VoucherReceiptBuilder {
  static Future<List<int>> build(
    VoucherBatch batch, {
    PaperSize paperSize = PaperSize.mm58,
    bool compact = false,
    bool withQr = false,
    List<Voucher>? vouchers,
  }) async {
    final profile = await CapabilityProfile.load();
    final generator = Generator(paperSize, profile);
    final list = vouchers ?? batch.vouchers;
    var bytes = <int>[];

    bytes += generator.reset();

    if (compact) {
      bytes += _compactHeader(generator, batch);
      for (final voucher in list) {
        bytes += _compactTicket(generator, batch, voucher, withQr);
      }
      bytes += generator.feed(1);
    } else {
      for (final voucher in list) {
        bytes += _ticket(generator, batch, voucher, withQr);
      }
    }

    bytes += generator.cut();
    return bytes;
  }

  /// A single unused voucher, for a quick test print before committing a
  /// whole batch to paper.
  static Future<List<int>> buildSample(
    VoucherBatch batch,
    Voucher voucher, {
    PaperSize paperSize = PaperSize.mm58,
    bool withQr = false,
  }) async {
    final profile = await CapabilityProfile.load();
    final generator = Generator(paperSize, profile);
    var bytes = <int>[];

    bytes += generator.reset();
    bytes += _ticket(generator, batch, voucher, withQr);
    bytes += generator.cut();
    return bytes;
  }

  static String _priceAndDuration(VoucherBatch batch) =>
      '${batch.package.currency} ${batch.package.price.toStringAsFixed(0)}'
      ' - ${batch.package.durationLabel}';

  static List<int> _compactHeader(Generator generator, VoucherBatch batch) {
    var bytes = <int>[];
    bytes += generator.text(
      batch.shop.name,
      styles: const PosStyles(align: PosAlign.center, bold: true),
    );
    bytes += generator.text(
      batch.package.name,
      styles: const PosStyles(align: PosAlign.center),
    );
    bytes += generator.hr(ch: '-');
    return bytes;
  }

  static List<int> _qr(
    Generator generator,
    VoucherBatch batch,
    Voucher voucher,
  ) {
    final url = batch.qrUrlFor(voucher.code);
    if (url == null) return [];
    return generator.qrcode(url, size: QRSize.size4);
  }

  static List<int> _compactTicket(
    Generator generator,
    VoucherBatch batch,
    Voucher voucher,
    bool withQr,
  ) {
    var bytes = <int>[];
    bytes += generator.text(
      voucher.code,
      styles: const PosStyles(
        align: PosAlign.center,
        bold: true,
        height: PosTextSize.size2,
        width: PosTextSize.size2,
      ),
    );
    bytes += generator.text(
      _priceAndDuration(batch),
      styles: const PosStyles(align: PosAlign.center),
    );
    if (withQr) bytes += _qr(generator, batch, voucher);
    bytes += generator.hr(ch: '-');
    return bytes;
  }

  static List<int> _ticket(
    Generator generator,
    VoucherBatch batch,
    Voucher voucher,
    bool withQr,
  ) {
    var bytes = <int>[];

    bytes += generator.text(
      batch.shop.name,
      styles: const PosStyles(
        align: PosAlign.center,
        bold: true,
        height: PosTextSize.size2,
        width: PosTextSize.size2,
      ),
    );
    bytes += generator.text(
      batch.package.name,
      styles: const PosStyles(align: PosAlign.center),
    );
    bytes += generator.hr();
    bytes += generator.text(
      voucher.code,
      styles: const PosStyles(
        align: PosAlign.center,
        bold: true,
        height: PosTextSize.size2,
        width: PosTextSize.size2,
      ),
    );
    bytes += generator.hr();
    bytes += generator.text(
      _priceAndDuration(batch),
      styles: const PosStyles(align: PosAlign.center),
    );
    if (withQr) bytes += _qr(generator, batch, voucher);
    bytes += generator.feed(2);

    return bytes;
  }
}
