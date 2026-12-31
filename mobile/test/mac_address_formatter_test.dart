import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/widgets/mac_address_formatter.dart';

void main() {
  TextEditingValue type(String before, String after) =>
      MacAddressInputFormatter().formatEditUpdate(
        TextEditingValue(text: before),
        TextEditingValue(text: after),
      );

  test('adds colons and uppercases as you type', () {
    expect(type('', 'a').text, 'A');
    expect(type('A', 'ab').text, 'AB');
    expect(type('AB', 'ABc').text, 'AB:C');
    expect(
      MacAddressInputFormatter.format('aabbccddeeff'),
      'AA:BB:CC:DD:EE:FF',
    );
  });

  test('accepts pasted dashes and stops at 12 characters', () {
    expect(
      MacAddressInputFormatter.format('aa-bb-cc-dd-ee-ff-11'),
      'AA:BB:CC:DD:EE:FF',
    );
    expect(MacAddressInputFormatter.format('zz:aa'), 'AA');
  });

  test('backspacing over a colon removes the digit before it', () {
    expect(type('AB:C', 'AB:').text, 'AB');
    expect(type('AB:CD', 'ABCD').text, 'AB:C');
  });
}
