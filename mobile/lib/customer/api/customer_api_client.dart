import 'dart:io';

import 'package:dio/dio.dart';
import 'package:dio/io.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../../api/api_client.dart' show ApiException;

import 'package:mobile/i18n/i18n.dart';

export '../../api/api_client.dart' show ApiException;

/// The customer app's own HTTP client -- deliberately a separate class
/// from the operator app's ApiClient rather than a shared/refactored base,
/// even though the underlying Dio setup is identical. Each flavor is a
/// genuinely separate Android app (its own package name, own OS-level
/// storage sandbox -- see the product-flavor setup), so there's no actual
/// token-collision risk to guard against by sharing code; duplicating a
/// small, already-proven class is lower risk than touching the operator
/// app's working, already-tested ApiClient to generalize it.
class CustomerApiClient {
  static const _tokenKey = 'customer_auth_token';

  // See ApiClient's own docblock for the same local-dev-vs-production
  // baseUrl swap this needs -- /api/customer is this app's own route
  // prefix (routes/api_customer.php), never /api (the operator app's).
  static const String baseUrl = 'https://mmsradius.com/api/customer';

  final Dio _dio;
  final FlutterSecureStorage _storage;
  void Function()? onUnauthorized;

  CustomerApiClient({Dio? dio, FlutterSecureStorage? storage})
    : _dio = dio ?? Dio(BaseOptions(baseUrl: baseUrl)),
      _storage = storage ?? const FlutterSecureStorage() {
    // Same keep-alive workaround as ApiClient -- see its own docblock for
    // the full "Connection: close" / idleTimeout reasoning.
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

  Future<Map<String, dynamic>> get(
    String path, {
    Map<String, dynamic>? query,
  }) async {
    final response = await _request(
      () => _dio.get(path, queryParameters: query),
    );
    return response.data as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> post(
    String path, {
    Map<String, dynamic>? data,
  }) async {
    final response = await _request(() => _dio.post(path, data: data));
    return response.data as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> delete(
    String path, {
    Map<String, dynamic>? data,
  }) async {
    final response = await _request(() => _dio.delete(path, data: data));
    return response.data as Map<String, dynamic>;
  }

  Future<Response> _request(Future<Response> Function() call) async {
    try {
      return await call();
    } on DioException catch (e) {
      final data = e.response?.data;
      final message = (data is Map && data['message'] is String)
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
