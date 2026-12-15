import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../domain/entities/cash_session.dart';
import '../../domain/repositories/caisse_repository.dart';

/// Caisse de démonstration, en mémoire, pour dérouler ouverture, ventes
/// et fermeture sans serveur. Branchée seulement avec
/// `--dart-define=VENTE_GUICHET_DEMO=true` (refusé en production).
///
/// Les ventes démo du guichet y entrent par [recordInflow], comme au
/// guichet web où chaque encaissement alimente le compte de la session.
///
/// Chaque agent a sa propre caisse ([currentUser]), comme au serveur où
/// la session appartient à l'agent qui l'a ouverte.
class CaisseDemoRepository implements CaisseRepository {
  CaisseDemoRepository({
    DateTime Function()? now,
    String? Function()? currentUser,
  }) : _now = now ?? DateTime.now,
       _currentUser = currentUser ?? (() => null);

  final DateTime Function() _now;
  final String? Function() _currentUser;

  static const List<CashAccount> accounts = <CashAccount>[
    CashAccount(
      uuid: 'demo-account-mtn',
      network: 'mtn_momo',
      label: 'MTN MoMo agence',
      maskedIdentifier: '01 97 •• •• 12',
    ),
    CashAccount(
      uuid: 'demo-account-moov',
      network: 'moov_flooz',
      label: 'Moov Money agence',
      maskedIdentifier: '01 95 •• •• 48',
    ),
  ];

  final Map<String, CashSession> _sessions = <String, CashSession>{};
  int _sequence = 0;

  String get _user => _currentUser() ?? '';

  CashSession? get _session => _sessions[_user];

  set _session(CashSession? session) {
    if (session == null) {
      _sessions.remove(_user);
    } else {
      _sessions[_user] = session;
    }
  }

  Future<void> _latency() =>
      Future<void>.delayed(const Duration(milliseconds: 350));

  @override
  Future<Result<CashOverview>> overview() async {
    await _latency();

    return Result<CashOverview>.success(
      CashOverview(
        session: _session,
        accounts: accounts,
        registers: const <CashRegisterOption>[
          CashRegisterOption(
            uuid: 'demo-register',
            code: 'GUI-01',
            label: 'Guichet convoyeur',
          ),
        ],
      ),
    );
  }

  @override
  Future<Result<CashSession>> open({
    required List<CashOpeningLine> lines,
    String? registerUuid,
  }) async {
    await _latency();
    if (_session?.isOpen ?? false) {
      return const Result<CashSession>.failure(
        ValidationFailure('Une caisse est déjà ouverte.'),
      );
    }
    // En démo, l'agence « valide » la caisse précédente dès qu'on en
    // rouvre une : sans cela, la recette resterait bloquée.
    approve();

    final DateTime now = _now();
    _session = CashSession(
      uuid: 'demo-session-${++_sequence}',
      status: CashSessionStatus.open,
      businessDate: DateTime(now.year, now.month, now.day),
      openedAt: now,
      registerLabel: 'Guichet convoyeur',
      ledgers: <CashLedger>[
        for (final CashOpeningLine line in lines)
          CashLedger(
            uuid: 'demo-ledger-${++_sequence}',
            kind: line.kind,
            account: line.account,
            openingBalance: line.openingBalance,
          ),
      ],
    );

    return Result<CashSession>.success(_session!);
  }

  @override
  Future<Result<CashSession>> close({
    required String sessionUuid,
    required List<CashClosingLine> lines,
  }) async {
    await _latency();
    final CashSession? session = _session;
    if (session == null || session.uuid != sessionUuid || !session.isOpen) {
      return const Result<CashSession>.failure(
        ValidationFailure('Cette caisse n’est plus ouverte.'),
      );
    }

    final Map<String, int> counted = <String, int>{
      for (final CashClosingLine line in lines)
        line.ledgerUuid: line.actualBalance,
    };
    _session = CashSession(
      uuid: session.uuid,
      status: CashSessionStatus.pendingApproval,
      businessDate: session.businessDate,
      openedAt: session.openedAt,
      submittedAt: _now(),
      registerLabel: session.registerLabel,
      ledgers: <CashLedger>[
        for (final CashLedger ledger in session.ledgers)
          ledger.copyWith(actualBalance: counted[ledger.uuid]),
      ],
    );

    return Result<CashSession>.success(_session!);
  }

  /// Un encaissement démo du guichet : espèces, ou Mobile Money sur le
  /// compte [accountUuid]. Refusé sans caisse ouverte, comme au guichet
  /// web.
  bool recordInflow({
    required CashLedgerKind kind,
    required int amount,
    String? accountUuid,
  }) {
    final CashSession? session = _session;
    if (session == null || !session.isOpen) return false;

    bool recorded = false;
    _session = CashSession(
      uuid: session.uuid,
      status: session.status,
      businessDate: session.businessDate,
      openedAt: session.openedAt,
      registerLabel: session.registerLabel,
      ledgers: <CashLedger>[
        for (final CashLedger ledger in session.ledgers)
          if (!recorded &&
              ledger.kind == kind &&
              (kind == CashLedgerKind.cash ||
                  ledger.account?.uuid == accountUuid))
            () {
              recorded = true;

              return ledger.copyWith(inflows: ledger.inflows + amount);
            }()
          else
            ledger,
      ],
    );

    return recorded;
  }

  /// Pour l'agence en démo : valider la caisse fermée et permettre d'en
  /// rouvrir une.
  void approve() {
    if (_session?.isPendingApproval ?? false) _session = null;
  }
}
