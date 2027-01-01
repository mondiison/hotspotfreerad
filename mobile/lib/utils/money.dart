import 'package:intl/intl.dart';

/// Formats an amount in a given ISO currency (2027-01-01): a familiar
/// symbol for common currencies, otherwise the code itself ("KES 1,500").
String formatMoney(num? amount, String? currency, {int decimals = 0}) {
  final code = (currency == null || currency.isEmpty)
      ? 'NGN'
      : currency.toUpperCase();
  final symbol = _symbols[code] ?? '$code ';

  return NumberFormat.currency(
    symbol: symbol,
    decimalDigits: decimals,
  ).format(amount ?? 0);
}

const _symbols = {
  'NGN': '₦',
  'USD': r'$',
  'EUR': '€',
  'GBP': '£',
  'GHS': 'GH₵',
  'KES': 'KSh ',
  'ZAR': 'R ',
  'INR': '₹',
  'JPY': '¥',
  'CNY': '¥',
  'PHP': '₱',
  'UGX': 'USh ',
  'TZS': 'TSh ',
};
