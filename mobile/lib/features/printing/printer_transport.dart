import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:mobile/i18n/i18n.dart';

/// A printer the user has saved (2026-12-18, Phase 5): either a paired
/// classic-Bluetooth printer (most cheap 58/80mm receipt printers) or a
/// network printer reached over raw TCP, usually port 9100.
class SavedPrinter {
  const SavedPrinter({
    required this.id,
    required this.name,
    required this.type,
    required this.address,
    this.port = 9100,
    this.paperWidthMm = 58,
  });

  static const bluetooth = 'bluetooth';
  static const network = 'network';

  final String id;
  final String name;
  final String type;

  /// Bluetooth MAC address, or the network printer's host/IP.
  final String address;
  final int port;
  final int paperWidthMm;

  String get subtitle => type == network
      ? tr(':paperWidthMm mm · network · :address::port', {
          'paperWidthMm': paperWidthMm,
          'address': address,
          'port': port,
        })
      : tr(':paperWidthMm mm · Bluetooth · :address', {
          'paperWidthMm': paperWidthMm,
          'address': address,
        });

  Map<String, dynamic> toJson() => {
    'id': id,
    'name': name,
    'type': type,
    'address': address,
    'port': port,
    'paper': paperWidthMm,
  };

  factory SavedPrinter.fromJson(Map<String, dynamic> json) => SavedPrinter(
    id: json['id'] as String,
    name: json['name'] as String,
    type: json['type'] as String,
    address: json['address'] as String,
    port: (json['port'] as num?)?.toInt() ?? 9100,
    paperWidthMm: (json['paper'] as num?)?.toInt() ?? 58,
  );
}

class BondedBluetoothDevice {
  const BondedBluetoothDevice(this.name, this.address);

  final String name;
  final String address;
}

final printerStoreProvider = Provider<PrinterStore>((ref) => PrinterStore());

/// Saved printers live on the phone (they're specific to this device),
/// in the same secure storage the app already uses.
class PrinterStore {
  PrinterStore({FlutterSecureStorage? storage})
    : _storage = storage ?? const FlutterSecureStorage();

  static const _key = 'saved_printers_v1';
  final FlutterSecureStorage _storage;

  Future<List<SavedPrinter>> all() async {
    final raw = await _storage.read(key: _key);
    if (raw == null || raw.isEmpty) return [];
    try {
      return (jsonDecode(raw) as List<dynamic>)
          .map((e) => SavedPrinter.fromJson(e as Map<String, dynamic>))
          .toList();
    } catch (_) {
      return [];
    }
  }

  Future<void> save(SavedPrinter printer) async {
    final printers = await all()
      ..removeWhere((p) => p.id == printer.id);
    printers.add(printer);
    await _write(printers);
  }

  Future<void> remove(String id) async {
    final printers = await all()
      ..removeWhere((p) => p.id == id);
    await _write(printers);
  }

  Future<void> _write(List<SavedPrinter> printers) => _storage.write(
    key: _key,
    value: jsonEncode(printers.map((p) => p.toJson()).toList()),
  );
}

final printerTransportProvider = Provider<PrinterTransport>(
  (ref) => PrinterTransport(),
);

/// Sends raw ESC/POS bytes to a saved printer.
class PrinterTransport {
  static const _channel = MethodChannel('hotspotfreerad/classic_bluetooth');

  /// Asks for the Android 12+ "Nearby devices" permission when needed.
  Future<bool> ensureBluetoothPermission() async {
    try {
      return await _channel.invokeMethod<bool>('requestPermission') ?? false;
    } on MissingPluginException {
      return false;
    }
  }

  /// Printers already paired in the phone's Bluetooth settings.
  Future<List<BondedBluetoothDevice>> bondedDevices() async {
    final raw =
        await _channel.invokeListMethod<Map<dynamic, dynamic>>(
          'bondedDevices',
        ) ??
        [];
    return raw
        .map(
          (d) => BondedBluetoothDevice(
            d['name'] as String? ?? tr('Printer'),
            d['address'] as String,
          ),
        )
        .toList();
  }

  Future<void> send(SavedPrinter printer, List<int> bytes) async {
    if (printer.type == SavedPrinter.network) {
      final socket = await Socket.connect(
        printer.address,
        printer.port,
        timeout: const Duration(seconds: 6),
      );
      try {
        socket.add(bytes);
        await socket.flush();
      } finally {
        await socket.close();
      }
      return;
    }

    if (!await ensureBluetoothPermission()) {
      throw PrinterException(
        tr('Allow "Nearby devices" for this app to print over Bluetooth.'),
      );
    }
    try {
      await _channel.invokeMethod('print', {
        'address': printer.address,
        'bytes': Uint8List.fromList(bytes),
      });
    } on PlatformException catch (e) {
      throw PrinterException(switch (e.code) {
        'bluetooth_off' => tr('Turn on Bluetooth and try again.'),
        'no_permission' => tr(
          'Allow "Nearby devices" for this app to print over Bluetooth.',
        ),
        _ => tr(
          'Could not reach the printer. Make sure it\'s on, nearby and paired.',
        ),
      });
    }
  }
}

class PrinterException implements Exception {
  const PrinterException(this.message);

  final String message;

  @override
  String toString() => message;
}
