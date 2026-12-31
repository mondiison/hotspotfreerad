import 'package:flutter/services.dart';

/// Formats a MAC address as it's typed (2026-12-31): keeps only hex
/// digits, uppercases them and adds the colons, so "aabbcc" becomes
/// "AA:BB:CC". Pasting a MAC with dashes or no separators works too.
class MacAddressInputFormatter extends TextInputFormatter {
  @override
  TextEditingValue formatEditUpdate(
    TextEditingValue oldValue,
    TextEditingValue newValue,
  ) {
    var hex = newValue.text.toUpperCase().replaceAll(RegExp('[^0-9A-F]'), '');
    final oldHex = oldValue.text.replaceAll(RegExp('[^0-9A-Fa-f]'), '');

    // Backspacing over a colon removes the digit before it instead of
    // leaving the cursor stuck on the colon.
    if (newValue.text.length < oldValue.text.length &&
        hex.length == oldHex.length &&
        hex.isNotEmpty) {
      hex = hex.substring(0, hex.length - 1);
    }

    if (hex.length > 12) hex = hex.substring(0, 12);

    final pairs = <String>[];
    for (var i = 0; i < hex.length; i += 2) {
      pairs.add(hex.substring(i, i + 2 > hex.length ? hex.length : i + 2));
    }
    final text = pairs.join(':');

    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: text.length),
    );
  }

  /// Formats an already-known MAC (e.g. pre-filled from a DHCP lease).
  static String format(String value) => MacAddressInputFormatter()
      .formatEditUpdate(TextEditingValue.empty, TextEditingValue(text: value))
      .text;
}
