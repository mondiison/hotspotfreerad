import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;

import '../../models/voucher.dart';
import '../../models/voucher_batch.dart';

import 'package:mobile/i18n/i18n.dart';

/// Voucher sheet layouts -- the mobile twin of the backend's
/// App\Support\VoucherPrintLayout (2026-12-18, "compact printing": voucher
/// output wasted paper). Same three layouts and the same A4 geometry, so
/// "N per page" means the same thing on web and mobile. Fixed-height cells,
/// explicit pages with the shop line printed once per page, and outlined
/// codes rather than solid dark blocks to save toner.
enum VoucherPrintLayout {
  standard(
    'Standard',
    'Full card with plan, price, duration and instructions',
    3,
    44,
    4,
  ),
  compact('Compact', 'Code, plan, price and duration', 5, 24, 2),
  strips('Cut strips', 'Code with price and duration only', 6, 15, 1.5);

  const VoucherPrintLayout(
    this.label,
    this.description,
    this.columns,
    this.heightMm,
    this.gapMm,
  );

  final String label;
  final String description;
  final int columns;
  final double heightMm;
  final double gapMm;

  static const _pageWidthMm = 194.0;
  static const _pageHeightMm = 281.0;
  static const _headerMm = 9.0;

  int get rowsPerPage {
    final usable = _pageHeightMm - _headerMm;
    final rows = ((usable + gapMm) / (heightMm + gapMm)).floor();
    return rows < 1 ? 1 : rows;
  }

  int get perPage => rowsPerPage * columns;

  double get cellWidthMm => (_pageWidthMm - (columns - 1) * gapMm) / columns;

  int pagesFor(int count) => count == 0 ? 0 : (count / perPage).ceil();
}

class VoucherPdfBuilder {
  static Future<List<int>> build(
    VoucherBatch batch,
    List<Voucher> vouchers,
    VoucherPrintLayout layout, {
    bool withQr = false,
  }) async {
    final doc = pw.Document();
    final package = batch.package;
    final price = '${package.currency} ${package.price.toStringAsFixed(0)}';
    final duration = package.durationLabel;
    const mm = PdfPageFormat.mm;

    for (var start = 0; start < vouchers.length; start += layout.perPage) {
      final pageVouchers = vouchers.sublist(
        start,
        (start + layout.perPage).clamp(0, vouchers.length),
      );

      doc.addPage(
        pw.Page(
          pageFormat: PdfPageFormat.a4.copyWith(
            marginLeft: 8 * mm,
            marginRight: 8 * mm,
            marginTop: 8 * mm,
            marginBottom: 8 * mm,
          ),
          build: (context) => pw.Column(
            crossAxisAlignment: pw.CrossAxisAlignment.start,
            children: [
              pw.Container(
                height: 7 * mm,
                margin: const pw.EdgeInsets.only(bottom: 2 * mm),
                decoration: const pw.BoxDecoration(
                  border: pw.Border(
                    bottom: pw.BorderSide(width: 0.5, color: PdfColors.grey400),
                  ),
                ),
                child: pw.Row(
                  mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
                  children: [
                    pw.Text(
                      batch.shop.name.toUpperCase(),
                      style: pw.TextStyle(
                        fontSize: 9,
                        fontWeight: pw.FontWeight.bold,
                      ),
                    ),
                    pw.Text(
                      '${package.name} - $price - $duration',
                      style: const pw.TextStyle(fontSize: 8),
                    ),
                  ],
                ),
              ),
              // Explicit rows, each card an equal share of the row (2027-01-01).
              // A Wrap with cells sized to exactly fill the page width let
              // mm-to-point rounding push the last card of a row onto the
              // next line, so pages overflowed and came out scattered or
              // empty (Standard and Compact; Cut strips happened to round
              // the right way).
              for (
                var row = 0;
                row * layout.columns < pageVouchers.length;
                row++
              ) ...[
                if (row > 0) pw.SizedBox(height: layout.gapMm * mm),
                pw.SizedBox(
                  height: layout.heightMm * mm,
                  child: pw.Row(
                    crossAxisAlignment: pw.CrossAxisAlignment.stretch,
                    children: [
                      for (
                        var column = 0;
                        column < layout.columns;
                        column++
                      ) ...[
                        if (column > 0) pw.SizedBox(width: layout.gapMm * mm),
                        pw.Expanded(
                          child:
                              row * layout.columns + column <
                                  pageVouchers.length
                              ? _cell(
                                  layout,
                                  batch,
                                  pageVouchers[row * layout.columns + column],
                                  price,
                                  duration,
                                  // Phase 5: no room for a QR on cut strips.
                                  withQr && layout != VoucherPrintLayout.strips
                                      ? batch.qrUrlFor(
                                          pageVouchers[row * layout.columns +
                                                  column]
                                              .code,
                                        )
                                      : null,
                                )
                              : pw.SizedBox(),
                        ),
                      ],
                    ],
                  ),
                ),
              ],
            ],
          ),
        ),
      );
    }

    return doc.save();
  }

  static pw.Widget _code(String code, double fontSize, double padding) {
    return pw.Container(
      width: double.infinity,
      padding: pw.EdgeInsets.symmetric(vertical: padding, horizontal: 1),
      decoration: pw.BoxDecoration(
        border: pw.Border.all(width: 0.8),
        borderRadius: pw.BorderRadius.circular(2),
      ),
      child: pw.Text(
        code,
        textAlign: pw.TextAlign.center,
        style: pw.TextStyle(font: pw.Font.courierBold(), fontSize: fontSize),
      ),
    );
  }

  static pw.Widget _cell(
    VoucherPrintLayout layout,
    VoucherBatch batch,
    Voucher voucher,
    String price,
    String duration,
    String? qrUrl,
  ) {
    const mm = PdfPageFormat.mm;
    pw.Widget code(double fontSize, double padding) {
      final box = _code(voucher.code, fontSize, padding);
      if (qrUrl == null) return box;
      final qrSize = layout == VoucherPrintLayout.standard ? 16 * mm : 10 * mm;
      return pw.Row(
        children: [
          pw.BarcodeWidget(
            barcode: pw.Barcode.qrCode(),
            data: qrUrl,
            width: qrSize,
            height: qrSize,
            drawText: false,
          ),
          pw.SizedBox(width: 1.5 * mm),
          pw.Expanded(child: box),
        ],
      );
    }

    final statusTag = voucher.status == 'unused' ? '' : ' - ${voucher.status}';

    final children = switch (layout) {
      VoucherPrintLayout.standard => <pw.Widget>[
        pw.Text(
          batch.package.name,
          maxLines: 1,
          overflow: pw.TextOverflow.clip,
          style: pw.TextStyle(fontSize: 9, fontWeight: pw.FontWeight.bold),
        ),
        code(13, 4),
        pw.Text(
          '$price - $duration$statusTag',
          maxLines: 1,
          style: const pw.TextStyle(fontSize: 8),
        ),
        pw.Text(
          tr(
            'Connect to Wi-Fi, open the portal, choose voucher and enter this code.',
          ),
          maxLines: 2,
          style: const pw.TextStyle(fontSize: 6.5, color: PdfColors.grey700),
        ),
      ],
      VoucherPrintLayout.compact => <pw.Widget>[
        pw.Text(
          '${batch.package.name}$statusTag',
          maxLines: 1,
          style: pw.TextStyle(fontSize: 7, fontWeight: pw.FontWeight.bold),
        ),
        code(11, 2.5),
        pw.Row(
          mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
          children: [
            pw.Text(price, style: const pw.TextStyle(fontSize: 6.5)),
            pw.Text(duration, style: const pw.TextStyle(fontSize: 6.5)),
          ],
        ),
      ],
      VoucherPrintLayout.strips => <pw.Widget>[
        _code(voucher.code, 10, 1.5),
        pw.Text(
          '$price - $duration$statusTag',
          maxLines: 1,
          textAlign: pw.TextAlign.center,
          style: const pw.TextStyle(fontSize: 6),
        ),
      ],
    };

    return pw.Container(
      padding: pw.EdgeInsets.all(
        layout == VoucherPrintLayout.strips ? 1.2 * mm : 1.8 * mm,
      ),
      decoration: pw.BoxDecoration(
        border: pw.Border.all(width: 0.5, color: PdfColors.grey500),
        borderRadius: pw.BorderRadius.circular(3),
      ),
      child: pw.Column(
        mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
        crossAxisAlignment: pw.CrossAxisAlignment.stretch,
        children: children,
      ),
    );
  }
}
