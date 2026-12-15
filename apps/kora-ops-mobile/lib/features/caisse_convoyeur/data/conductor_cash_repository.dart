import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart' show ApiException;

import '../../../core/constants/api_constants.dart';
import '../../../core/errors/failures.dart';
import '../../../core/result/result.dart';
import '../domain/conductor_cash.dart';

/// Trésorerie du convoyeur sur `ops/conductor-cash` — jamais hors ligne :
/// une confirmation de remise n'a de sens que si le serveur l'enregistre.
class ConductorCashRepository {
  ConductorCashRepository(this._dio, {this.demo = false});

  final Dio _dio;

  /// Démo : aucune somme due, sans appel au serveur.
  final bool demo;

  Future<Result<ConductorCash>> load() async {
    if (demo) return const Result<ConductorCash>.success(ConductorCash.empty());

    return _guard(() async {
      final Response<dynamic> response = await _dio.get<dynamic>(
        ApiConstants.opsConductorCash,
      );

      return ConductorCashDtos.report(response.data);
    }, 'Impossible de lire votre caisse.');
  }

  /// Le convoyeur atteste avoir remis [amount] à l'agence.
  Future<Result<void>> confirm(String remittanceUuid, int amount) =>
      _guard(() async {
        await _dio.post<dynamic>(
          ApiConstants.opsConductorRemittanceConfirm(remittanceUuid),
          data: <String, dynamic>{'amount': amount},
        );
      }, 'Impossible de confirmer cette remise.');

  /// Le convoyeur conteste la remise déclarée par l'agence.
  Future<Result<void>> reject(String remittanceUuid, String reason) =>
      _guard(() async {
        await _dio.post<dynamic>(
          ApiConstants.opsConductorRemittanceReject(remittanceUuid),
          data: <String, dynamic>{'reason': reason},
        );
      }, 'Impossible de contester cette remise.');

  Future<Result<T>> _guard<T>(
    Future<T> Function() call,
    String fallback,
  ) async {
    try {
      return Result<T>.success(await call());
    } on DioException catch (error) {
      final Object? apiError = error.error;
      final String? message = apiError is ApiException
          ? apiError.message
          : null;

      return Result<T>.failure(ServerFailure(message ?? fallback));
    }
  }
}

/// Lecture de `BuildConductorCashReportAction`.
abstract final class ConductorCashDtos {
  static Map<String, dynamic> _map(Object? v) =>
      v is Map<String, dynamic> ? v : const <String, dynamic>{};

  static List<Map<String, dynamic>> _list(Object? v) => v is List
      ? v.whereType<Map<String, dynamic>>().toList()
      : const <Map<String, dynamic>>[];

  static int _int(Object? v) => switch (v) {
    final num n => n.toInt(),
    final String s => int.tryParse(s) ?? 0,
    _ => 0,
  };

  static DateTime? _date(Object? v) =>
      v is String ? DateTime.tryParse(v)?.toLocal() : null;

  static ConductorCash report(Object? body) {
    final Map<String, dynamic> data = _map(_map(body)['data']);
    final Map<String, dynamic> sales = _map(data['sales']);
    final Map<String, dynamic> cash = _map(data['cash']);

    return ConductorCash(
      currency: '${data['currency'] ?? 'XOF'}',
      collected: _int(cash['collected']),
      remittedConfirmed: _int(cash['remitted_confirmed']),
      declaredPending: _int(cash['declared_pending']),
      dueToAgency: _int(cash['due_to_agency']),
      momoDeclared: _int(sales['momo_declared']),
      salesCount: _int(sales['count']),
      agencyName: _map(data['agency'])['name'] as String?,
      departures: <ConductorCashDeparture>[
        for (final Map<String, dynamic> d in _list(sales['by_departure']))
          ConductorCashDeparture(
            lineCode: '${d['line_code'] ?? '—'}',
            departsOn: _date(d['departure_date']),
            departureTime: d['departure_time'] as String?,
            salesCount: _int(d['sales_count']),
            collected: _int(d['cash_collected']),
            outstanding: _int(d['outstanding_amount']),
          ),
      ],
      remittances: <ConductorRemittance>[
        for (final Map<String, dynamic> r in _list(data['remittances']))
          ConductorRemittance(
            uuid: '${r['uuid'] ?? ''}',
            amount: _int(r['amount']),
            status: '${r['status'] ?? ''}',
            statusLabel: '${r['status_label'] ?? r['status'] ?? ''}',
            reference: r['reference'] as String?,
            declaredAt: _date(r['declared_at']),
            declaredBy: _map(r['declared_by'])['name'] as String?,
            awaiting: <String>[
              for (final Object? a
                  in (r['awaiting'] as List<dynamic>? ?? <dynamic>[]))
                '$a',
            ],
            rejectionReason: r['rejection_reason'] as String?,
          ),
      ],
    );
  }
}
