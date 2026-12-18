import '../../domain/entities/cash_session.dart';

/// Lecture des réponses de la caisse terminal (`ops/cash/*`,
/// `SerializesCash` côté serveur). Le serveur écrit ses clés en
/// `camelCase`, comme la caisse du guichet web ; le `snake_case` reste lu
/// pour tolérer une évolution du contrat.
abstract final class CaisseDtos {
  static Map<String, dynamic> _map(Object? value) =>
      value is Map<String, dynamic> ? value : const <String, dynamic>{};

  static List<Map<String, dynamic>> _list(Object? value) => value is List
      ? value.whereType<Map<String, dynamic>>().toList()
      : const <Map<String, dynamic>>[];

  static Object? _pick(Map<String, dynamic> json, String camel, String snake) =>
      json[camel] ?? json[snake];

  static int _int(Object? value) => switch (value) {
    final int v => v,
    final num v => v.toInt(),
    final String v => int.tryParse(v) ?? 0,
    _ => 0,
  };

  static DateTime? _date(Object? value) =>
      value is String ? DateTime.tryParse(value)?.toLocal() : null;

  /// `GET ops/cash/context` → `{data: {registers, accounts, enabled,
  /// canOpen, …}}` ; `enabled` suit la permission `terminal-counter.create` et `GET ops/cash/session` → `{data: session|null}`.
  static CashOverview overview({Object? context, Object? session}) {
    final Map<String, dynamic> data = _map(_map(context)['data']);
    final Object? current = _map(session)['data'];
    final bool enabled = data['enabled'] != false;
    final CashSession? parsed = current is Map<String, dynamic>
        ? CaisseDtos.session(current)
        : null;

    return CashOverview(
      session: parsed,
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
      // Le serveur refuse l'ouverture quand une session est déjà ouverte :
      // on ne regarde son avis que s'il n'y a rien d'ouvert.
      canOpen:
          enabled &&
          (parsed?.isOpen == true ||
              _pick(data, 'canOpen', 'can_open') != false),
      available: enabled,
    );
  }

  /// Réponse d'ouverture ou de fermeture : la session sous `data`.
  static CashSession sessionOf(Object? body) {
    final Map<String, dynamic> data = _map(_map(body)['data']);
    final Object? nested = data['session'];

    return session(nested is Map<String, dynamic> ? nested : data);
  }

  static CashAccount account(Map<String, dynamic> json) => CashAccount(
    uuid: '${json['uuid'] ?? ''}',
    network: '${json['network'] ?? ''}',
    label: '${json['label'] ?? 'Mobile Money'}',
    maskedIdentifier:
        _pick(json, 'accountIdentifier', 'account_identifier') as String?,
  );

  static CashSession session(Map<String, dynamic> json) {
    final Object? register = _pick(json, 'cashRegister', 'cash_register');

    return CashSession(
      uuid: '${json['uuid'] ?? ''}',
      status: CashSessionStatus.fromValue(json['status'] as String?),
      businessDate:
          _date(_pick(json, 'businessDate', 'business_date')) ?? DateTime.now(),
      openedAt: _date(_pick(json, 'openedAt', 'opened_at')),
      submittedAt: _date(_pick(json, 'submittedAt', 'submitted_at')),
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
    final Object? actual = _pick(json, 'actualBalance', 'actual_balance');

    return CashLedger(
      uuid: '${json['uuid'] ?? ''}',
      kind: kind,
      account: account is Map<String, dynamic>
          ? CaisseDtos.account(account)
          : null,
      openingBalance: _int(_pick(json, 'openingBalance', 'opening_balance')),
      inflows: _int(json['inflows']),
      outflows: _int(json['outflows']),
      actualBalance: actual == null ? null : _int(actual),
    );
  }
}
