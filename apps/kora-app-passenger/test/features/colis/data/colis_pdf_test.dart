// Le PDF officiel d'un colis, tel que le serveur le rend.
//
// `GET parcels/{uuid}/receipt.pdf` et `label.pdf` (MEZ-192) livrent le
// document que le guichet imprime. L'app ne le recompose pas : elle
// vérifie que c'est bien un PDF, et garde le nom que le serveur donne.

import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/features/colis/data/datasources/colis_remote_data_source.dart';
import 'package:kora_app_passenger/features/colis/data/repositories/colis_repository_impl.dart';
import 'package:mocktail/mocktail.dart';

class _MockDio extends Mock implements Dio {}

const _parcel = 'parcel-7f3a';

/// Les cinq premiers octets d'un PDF, suivis de n'importe quoi.
List<int> _pdfBytes() => [
  ...'%PDF-1.7'.codeUnits,
  ...List<int>.filled(32, 0x20),
];

void main() {
  late _MockDio dio;
  late ColisRemoteDataSourceImpl remote;
  late ColisRepositoryImpl repository;

  setUp(() {
    dio = _MockDio();
    remote = ColisRemoteDataSourceImpl(dio);
    repository = ColisRepositoryImpl(remote);
  });

  void stub(List<int> bytes, {Map<String, List<String>> headers = const {}}) {
    when(
      () => dio.get<List<int>>(any(), options: any(named: 'options')),
    ).thenAnswer(
      (invocation) async => Response<List<int>>(
        requestOptions: RequestOptions(
          path: '${invocation.positionalArguments.first}',
        ),
        statusCode: 200,
        data: bytes,
        headers: Headers.fromMap(headers),
      ),
    );
  }

  test('le reçu arrive avec le nom du serveur', () async {
    stub(
      _pdfBytes(),
      headers: const {
        'content-disposition': ['attachment; filename="KC-20261207-11067.pdf"'],
      },
    );

    final result = await repository.documentPdf(_parcel, kind: 'receipt');

    final pdf = result.getOrElse(() => throw StateError('attendu : un PDF'));
    expect(pdf.fileName, 'KC-20261207-11067.pdf');
    expect(pdf.bytes, isA<Uint8List>());
    verify(
      () => dio.get<List<int>>(
        '/api/v1/parcels/$_parcel/receipt.pdf',
        options: any(named: 'options'),
      ),
    ).called(1);
  });

  test('l’étiquette a sa propre adresse', () async {
    stub(_pdfBytes());

    await repository.documentPdf(_parcel, kind: 'label');

    verify(
      () => dio.get<List<int>>(
        '/api/v1/parcels/$_parcel/label.pdf',
        options: any(named: 'options'),
      ),
    ).called(1);
  });

  test('sans en-tête, le nom se déduit du genre', () async {
    stub(_pdfBytes());

    final result = await repository.documentPdf(_parcel, kind: 'receipt');

    expect(
      result.getOrElse(() => throw StateError('attendu : un PDF')).fileName,
      'KORA-receipt.pdf',
    );
  });

  test('une page d’erreur servie en 200 n’est pas un reçu', () async {
    // Un proxy, un portail captif : sans ce contrôle, le voyageur
    // enregistrerait un fichier qui ne s'ouvre pas et le croirait
    // valable jusqu'au litige.
    stub('<html>Service indisponible</html>'.codeUnits);

    final result = await repository.documentPdf(_parcel, kind: 'receipt');

    expect(result.isLeft(), isTrue);
  });
}
