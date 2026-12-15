import '../../domain/entities/cash_session.dart';

/// Lecture des réponses caisse du contrat proposé
/// (`docs/api/plan-api-caisse-guichet-convoyeur.md`). Les clés suivent
/// celles de la caisse du guichet web, en `snake_case` comme le reste de
/// l'API mobile.
abstract final class CaisseDtos {
  static Map<String, dynamic> _map(Object? value) =>
      value is Map<String, dynamic> ? value : const <String, dynamic>{};

  static List<Map<String, dynamic>> _list(Object? value) => value is List
      ? value.whereType<Map<String, dynamic>>().toList()
      : const <Map<String, dynamic>>[];

  static int _int(Object? value) => switch (value) {
    final int v => v,
    final num v => v.toInt(),
    final String v => int.tryParse(v) ?? 0,
    _ => 0,
  };

  static DateTime? _date(Object? value) =>
      value is String ? DateTime.tryParse(value)?.toLocal() : null;

  /// `GET ops/cash/session` → `{data: {session, accounts, registers,
  /// can_open}}`.
  static CashOverview overview(Object? body) {
    final Map<String, dynamic> data = _map(_map(body)['data']);
    final Object? session = data['session'];

    return CashOverview(
      session: session is Map<String, dynamic>
          ? CaisseDtos.session(session)
          : null,
      accounts: _list(data['accounts']).map(account).toList(),
      registers: _list(data['registers'])
          .map(
            (Map<String, dynamic> r) => CashRegisterOption(
              uuid: '${r['uuid'] ?? ''}',
              code: '${r['code'] ?? ''}',
              label: '${r['label'] ?? ''}',
            ),
          )
          .toList(),
      canOpen: data['can_open'] != false,
    );
  }

  /// Réponse d'ouverture ou de fermeture : `{data: {session}}` ou la
  /// session directement sous `data`.
  static CashSession sessionOf(Object? body) {
    final Map<String, dynamic> data = _map(_map(body)['data']);
    final Object? nested = data['session'];

    return session(nested is Map<String, dynamic> ? nested : data);
  }

  static CashAccount account(Map<String, dynamic> json) => CashAccount(
    uuid: '${json['uuid'] ?? ''}',
    network: '${json['network'] ?? ''}',
    label: '${json['label'] ?? 'Mobile Money'}',
    maskedIdentifier: json['account_identifier'] as String?,
  );

  static CashSession session(Map<String, dynamic> json) {
    final Object? register = json['cash_register'];

    return CashSession(
      uuid: '${json['uuid'] ?? ''}',
      status: CashSessionStatus.fromValue(json['status'] as String?),
      businessDate: _date(json['business_date']) ?? DateTime.now(),
      openedAt: _date(json['opened_at']),
      submittedAt: _date(json['submitted_at']),
      registerLabel: register is Map<String, dynamic>
          ? register['label'] as String?
          : null,
      ledgers: _list(
        json['ledgers'],
      ).map(ledger).whereType<CashLedger>().toList(),
    );
  }

  static CashLedger? ledger(Map<String, dynamic> json) {
    final CashLedgerKind? kind = CashLedgerKind.fromValue(
      json['kind'] as String?,
    );
    if (kind == null) return null;
    final Object? account = json['account'];

    return CashLedger(
      uuid: '${json['uuid'] ?? ''}',
      kind: kind,
      account: account is Map<String, dynamic>
          ? CaisseDtos.account(account)
          : null,
      openingBalance: _int(json['opening_balance']),
      inflows: _int(json['inflows']),
      outflows: _int(json['outflows']),
      actualBalance: json['actual_balance'] == null
          ? null
          : _int(json['actual_balance']),
    );
  }
}
