import 'package:dio/dio.dart';
import 'package:path/path.dart' as p;

import '../../../../core/constants/api_constants.dart';
import '../../domain/entities/cash_session.dart';
import '../models/caisse_dtos.dart';

/// Caisse guichet du terminal (`ops/cash/*`) : mêmes champs que
/// l'ouverture et la fermeture de caisse du guichet web, envoyés en
/// `multipart/form-data` pour joindre les photos.
abstract class CaisseRemoteDataSource {
  Future<CashOverview> overview();

  Future<CashSession> open({
    required List<CashOpeningLine> lines,
    String? registerUuid,
  });

  Future<CashSession> close({
    required String sessionUuid,
    required List<CashClosingLine> lines,
  });
}

class CaisseRemoteDataSourceImpl implements CaisseRemoteDataSource {
  CaisseRemoteDataSourceImpl(this._dio);

  final Dio _dio;

  @override
  Future<CashOverview> overview() async {
    // Le contexte (caisses, comptes, droits) et la session vivent sur deux
    // routes : on les lit ensemble.
    final List<Response<dynamic>> responses =
        await Future.wait(<Future<Response<dynamic>>>[
          _dio.get<dynamic>(ApiConstants.opsCashContext),
          _dio.get<dynamic>(ApiConstants.opsCashSession),
        ]);

    return CaisseDtos.overview(
      context: responses[0].data,
      session: responses[1].data,
    );
  }

  @override
  Future<CashSession> open({
    required List<CashOpeningLine> lines,
    String? registerUuid,
  }) async {
    final FormData form = FormData();
    if (registerUuid != null) {
      form.fields.add(
        MapEntry<String, String>('cash_register_uuid', registerUuid),
      );
    }
    for (int i = 0; i < lines.length; i++) {
      final CashOpeningLine line = lines[i];
      final String at = 'ledgers[$i]';
      form.fields.addAll(<MapEntry<String, String>>[
        MapEntry<String, String>('$at[kind]', line.kind.value),
        if (line.account != null)
          MapEntry<String, String>('$at[account_uuid]', line.account!.uuid),
        MapEntry<String, String>(
          '$at[opening_balance]',
          '${line.openingBalance}',
        ),
        if (_filled(line.comment))
          MapEntry<String, String>(
            '$at[opening_comment]',
            line.comment!.trim(),
          ),
        MapEntry<String, String>(
          '$at[evidence_captured_at]',
          line.evidence.capturedAt.toUtc().toIso8601String(),
        ),
      ]);
      form.files.add(
        MapEntry<String, MultipartFile>(
          '$at[evidence]',
          await _photo(line.evidence),
        ),
      );
    }

    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsCashSessionOpen,
      data: form,
    );

    return CaisseDtos.sessionOf(response.data);
  }

  @override
  Future<CashSession> close({
    required String sessionUuid,
    required List<CashClosingLine> lines,
  }) async {
    final FormData form = FormData();
    for (int i = 0; i < lines.length; i++) {
      final CashClosingLine line = lines[i];
      final String at = 'ledgers[$i]';
      form.fields.addAll(<MapEntry<String, String>>[
        MapEntry<String, String>('$at[uuid]', line.ledgerUuid),
        MapEntry<String, String>(
          '$at[actual_balance]',
          '${line.actualBalance}',
        ),
        if (_filled(line.comment))
          MapEntry<String, String>(
            '$at[closing_comment]',
            line.comment!.trim(),
          ),
        MapEntry<String, String>(
          '$at[evidence_captured_at]',
          line.evidence.capturedAt.toUtc().toIso8601String(),
        ),
      ]);
      form.files.add(
        MapEntry<String, MultipartFile>(
          '$at[evidence]',
          await _photo(line.evidence),
        ),
      );
    }

    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsCashSessionClose(sessionUuid),
      data: form,
    );

    return CaisseDtos.sessionOf(response.data);
  }

  Future<MultipartFile> _photo(CashEvidence evidence) => MultipartFile.fromFile(
    evidence.path,
    filename: p.basename(evidence.path),
  );

  static bool _filled(String? value) =>
      value != null && value.trim().isNotEmpty;
}
