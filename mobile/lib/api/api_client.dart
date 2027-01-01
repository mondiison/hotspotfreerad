import 'dart:io';

import 'package:dio/dio.dart';
import 'package:dio/io.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:mobile/i18n/i18n.dart';

/// Thrown for any non-2xx API response so screens can show the backend's
/// own validation/error message instead of a generic Dio exception.
class ApiException implements Exception {
  final int? statusCode;
  final String message;
  final Map<String, List<String>>? errors;

  ApiException(this.message, {this.statusCode, this.errors});

  /// The first message from Laravel's own validation error bag, if any --
  /// this is almost always more useful to show the user than the generic
  /// top-level "message" field.
  String get displayMessage {
    final firstFieldErrors = errors?.values.firstOrNull;
    return firstFieldErrors?.firstOrNull ?? message;
  }

  @override
  String toString() => displayMessage;
}

/// 2026-11-11: the Flutter app's one HTTP client, wired to the HotspotFreeRAD
/// Sanctum API (see routes/api.php). The app never holds a router credential
/// of any kind -- it only ever carries this one bearer token, issued by
/// POST /api/login, stored in flutter_secure_storage (Android's encrypted
/// keystore-backed storage, never plain prefs). A 401 here always means the
/// token is gone/invalid (logged out elsewhere, revoked, expired) -- the
/// onUnauthorized callback lets the app route back to the login screen from
/// a single place rather than every screen checking this itself.
class ApiClient {
  static const _tokenKey = 'auth_token';

  /// Points at the real production API (mmsradius.com) -- this is what a
  /// real tenant_admin's phone needs to reach regardless of which network
  /// they're on, so this is the right default to ship rather than a
  /// dev-only address. Not yet made runtime-configurable (e.g. per-build
  /// flavor) -- a clean follow-up once there's a second real environment
  /// (staging) to switch between; for now, swap this one constant locally
  /// for whichever of these a specific dev session needs:
  ///   - Android emulator against a local dev server: `http://10.0.2.2:8001/api`
  ///     (10.0.2.2 is the emulator's own alias for the host machine's
  ///     localhost; `php artisan serve --host=127.0.0.1 --port=8001` per
  ///     CLAUDE.md's documented local dev port).
  ///   - A real device on the same Wi-Fi as a local dev server: the host's
  ///     real LAN IP instead of 10.0.2.2, with the dev server bound to
  ///     `--host=0.0.0.0` (not `127.0.0.1`) so it actually accepts that
  ///     connection.
  ///
  /// Confirmed live (2026-11-13): on this project's own dev machine
  /// specifically, `php artisan serve`'s cli-server SAPI was found to be
  /// genuinely broken (random internal corruption on every request,
  /// confirmed independent of GD/opcache/host binding) -- routing local
  /// testing through XAMPP's Apache (mod_php) instead worked cleanly. Not
  /// an application bug; likely specific to that one machine's PHP
  /// install, not something every dev setup needs to work around.
  // TEMP (local testing session, 2026-11-19): pointed at the local dev
  // backend via `adb reverse tcp:8080 tcp:80`, which forwards the phone's
  // own localhost:8080 to this machine's XAMPP Apache on :80 over the USB
  // connection -- the app's self-signed TLS trust-store is irrelevant here
  // since this is plain http. Revert to the production constant below
  // before shipping.
  // static const String baseUrl = 'http://127.0.0.1:8080/HotspotFreeRAD/public/api';
  static const String baseUrl = 'https://mmsradius.com/api';

  final Dio _dio;
  final FlutterSecureStorage _storage;
  void Function()? onUnauthorized;

  ApiClient({Dio? dio, FlutterSecureStorage? storage})
    : _dio = dio ?? Dio(BaseOptions(baseUrl: baseUrl)),
      _storage = storage ?? const FlutterSecureStorage() {
    // Dio/HttpClient pools and reuses a keep-alive connection by default --
    // confirmed live against `php artisan serve` (this codebase's own local
    // dev server, CLAUDE.md: "Local dev runs on port 8001"), which closes
    // the TCP connection after every single response rather than supporting
    // HTTP keep-alive. Reusing a connection the server already closed
    // throws exactly "HttpException: Software caused connection abort" on
    // the very next request, intermittently, with no response at all --
    // not something an error-message-matching retry can safely distinguish
    // from a request that genuinely failed after reaching the server (and
    // matters most for POST, where a stale-connection retry could silently
    // double-submit).
    //
    // idleTimeout: Duration.zero alone (closing an idle connection the
    // moment it goes idle, instead of holding it open for reuse) wasn't
    // enough on its own, confirmed live: a connection can still be handed
    // to a new request in the narrow window right as the previous one
    // finishes, before dart:io's own idle bookkeeping has caught up. The
    // `Connection: close` request header below is the belt to this
    // suspenders -- it tells dart:io's HttpClient up front not to pool this
    // connection for reuse at all, so the very next request always opens a
    // fresh one rather than racing to notice a stale one.
    if (_dio.httpClientAdapter is IOHttpClientAdapter) {
      (_dio.httpClientAdapter as IOHttpClientAdapter).createHttpClient = () {
        return HttpClient()..idleTimeout = Duration.zero;
      };
    }

    _dio.interceptors.add(
      InterceptorsWrapper(
        onRequest: (options, handler) async {
          final token = await readToken();
          if (token != null) {
            options.headers['Authorization'] = 'Bearer $token';
          }
          options.headers['Accept'] = 'application/json';
          options.headers['Connection'] = 'close';
          handler.next(options);
        },
        onError: (error, handler) {
          if (error.response?.statusCode == 401) {
            onUnauthorized?.call();
          }
          handler.next(error);
        },
      ),
    );
  }

  Future<String?> readToken() => _storage.read(key: _tokenKey);

  Future<void> saveToken(String token) =>
      _storage.write(key: _tokenKey, value: token);

  Future<void> clearToken() => _storage.delete(key: _tokenKey);

  Future<Map<String, dynamic>> get(String path, {Map<String, dynamic>? query}) {
    return _request(() => _dio.get(path, queryParameters: query));
  }

  Future<Map<String, dynamic>> post(String path, {Map<String, dynamic>? data}) {
    return _request(() => _dio.post(path, data: data));
  }

  /// Multipart upload (e.g. a portal background photo).
  Future<Map<String, dynamic>> postForm(String path, FormData data) {
    return _request(() => _dio.post(path, data: data));
  }

  Future<Map<String, dynamic>> put(String path, {Map<String, dynamic>? data}) {
    return _request(() => _dio.put(path, data: data));
  }

  Future<Map<String, dynamic>> delete(String path) {
    return _request(() => _dio.delete(path));
  }

  /// Raw file download (e.g. a server-built PDF).
  Future<List<int>> getBytes(String path, {Map<String, dynamic>? query}) async {
    try {
      final response = await _dio.get<List<int>>(
        path,
        queryParameters: query,
        options: Options(responseType: ResponseType.bytes),
      );
      return response.data ?? const [];
    } on DioException catch (e) {
      throw ApiException(
        e.response?.statusCode == 403
            ? tr('You do not have access to this.')
            : tr(
                'Could not download the file. Please check your connection and try again.',
              ),
        statusCode: e.response?.statusCode,
      );
    }
  }

  /// Direct report (2026-12-13): "mark sold never marks after first
  /// click" -- confirmed the first tap showed no feedback at all (no
  /// error, no status change). Root cause found by inspection: every
  /// caller used to cast `response.data as Map<String, dynamic>` itself,
  /// OUTSIDE this method's own try/catch -- so a response whose body
  /// isn't a Map (null, a plain string, an empty 204) threw a raw,
  /// uncaught TypeError that bypassed every screen's `on ApiException
  /// catch` entirely, silently resetting the button with zero feedback.
  /// The cast now happens in here, where it's actually covered, and a
  /// bad shape becomes a real, visible ApiException instead of an
  /// invisible crash -- closing this off for every endpoint in the app,
  /// not just the one that happened to surface it.
  Future<Map<String, dynamic>> _request(
    Future<Response> Function() call,
  ) async {
    try {
      final response = await call();
      final data = response.data;
      if (data is Map<String, dynamic>) return data;
      if (data == null) return <String, dynamic>{};
      throw ApiException(
        tr(
          'Unexpected response from the server (expected JSON, got :runtimeType).',
          {'runtimeType': data.runtimeType},
        ),
        statusCode: response.statusCode,
      );
    } on DioException catch (e) {
      final data = e.response?.data;
      // 413 comes from the web server itself (no JSON body), when an upload
      // is bigger than it allows.
      final message = e.response?.statusCode == 413
          ? tr('That file is too large to upload. Try a smaller photo.')
          : (data is Map && data['message'] is String)
          ? data['message'] as String
          : tr(
              'Something went wrong. Please check your connection and try again.',
            );
      final errors = (data is Map && data['errors'] is Map)
          ? (data['errors'] as Map).map(
              (key, value) => MapEntry(
                key.toString(),
                (value as List).map((v) => v.toString()).toList(),
              ),
            )
          : null;

      throw ApiException(
        message,
        statusCode: e.response?.statusCode,
        errors: errors,
      );
    }
  }
}
