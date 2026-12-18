import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/network/session_expiry_interceptor.dart';

/// Répond `session_not_opened` tant que [opened] est faux, puis 200.
class _OpsServer implements HttpClientAdapter {
  bool opened = false;
  int calls = 0;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    calls++;
    final Map<String, Object?> body = opened
        ? <String, Object?>{'ok': true}
        : <String, Object?>{
            'error': <String, Object?>{
              'code': 'session_not_opened',
              'message': 'Aucune session OPS n’est ouverte pour ce terminal.',
            },
          };
    return ResponseBody.fromString(
      jsonEncode(body),
      opened ? 200 : 401,
      headers: <String, List<String>>{
        Headers.contentTypeHeader: <String>[Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  late _OpsServer server;
  late Dio dio;
  late int expired;

  setUp(() {
    server = _OpsServer();
    expired = 0;
    dio = Dio(BaseOptions(baseUrl: 'https://ops.test'))
      ..httpClientAdapter = server;
  });

  test('session_not_opened : rouvre la session et rejoue la requête', () async {
    dio.interceptors.add(
      SessionExpiryInterceptor(
        onSessionExpired: () => expired++,
        onSessionNotOpened: () async => server.opened = true,
        retryClient: dio,
      ),
    );

    final Response<dynamic> response = await dio.get<dynamic>('/ops/cash');

    expect(response.statusCode, 200);
    expect(server.calls, 2);
    expect(expired, 0);
  });

  test(
    'session impossible à rouvrir : l’erreur remonte, sans déconnexion',
    () async {
      dio.interceptors.add(
        SessionExpiryInterceptor(
          onSessionExpired: () => expired++,
          onSessionNotOpened: () async => false,
          retryClient: dio,
        ),
      );

      await expectLater(
        dio.get<dynamic>('/ops/cash'),
        throwsA(isA<DioException>()),
      );
      expect(server.calls, 1);
      expect(expired, 0);
    },
  );

  test('rejeu une seule fois, jamais en boucle', () async {
    dio.interceptors.add(
      SessionExpiryInterceptor(
        onSessionExpired: () => expired++,
        // Le serveur refuse toujours, même après « réouverture ».
        onSessionNotOpened: () async => true,
        retryClient: dio,
      ),
    );

    await expectLater(
      dio.get<dynamic>('/ops/cash'),
      throwsA(isA<DioException>()),
    );
    expect(server.calls, 2);
  });
}
