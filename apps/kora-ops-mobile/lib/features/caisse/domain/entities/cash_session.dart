import 'package:equatable/equatable.dart';

/// Couche DOMAIN — caisse du convoyeur au guichet, sur le modèle de la
/// caisse du guichet web : une session ouverte pour la journée, avec un
/// compte **espèces** et un compte par **Mobile Money** de l'agence.
///
/// Chaque compte s'ouvre sur un fond compté et photographié, et se ferme
/// sur le montant réellement compté, photographié lui aussi ; l'agence
/// valide ensuite l'écart.
enum CashLedgerKind {
  cash('cash'),
  mobileMoney('mobile_money');

  const CashLedgerKind(this.value);

  /// Valeur échangée avec le serveur.
  final String value;

  static CashLedgerKind? fromValue(String? value) {
    for (final CashLedgerKind kind in values) {
      if (kind.value == value) return kind;
    }

    return null;
  }
}

/// Un compte Mobile Money de l'agence, sur lequel le client paie.
class CashAccount extends Equatable {
  const CashAccount({
    required this.uuid,
    required this.network,
    required this.label,
    this.maskedIdentifier,
  });

  final String uuid;

  /// `mtn_momo`, `moov_flooz`, `celtiis_cash`…
  final String network;
  final String label;

  /// Numéro du compte, masqué par le serveur (`01 97 •• •• 12`).
  final String? maskedIdentifier;

  @override
  List<Object?> get props => <Object?>[uuid, network, label, maskedIdentifier];
}

/// Une caisse de l'agence que l'agent peut ouvrir.
class CashRegisterOption extends Equatable {
  const CashRegisterOption({
    required this.uuid,
    required this.code,
    required this.label,
  });

  final String uuid;
  final String code;
  final String label;

  @override
  List<Object?> get props => <Object?>[uuid, code, label];
}

/// Un compte de la session : espèces, ou un compte Mobile Money.
class CashLedger extends Equatable {
  const CashLedger({
    required this.uuid,
    required this.kind,
    required this.openingBalance,
    this.account,
    this.inflows = 0,
    this.outflows = 0,
    this.actualBalance,
  });

  final String uuid;
  final CashLedgerKind kind;

  /// Le compte Mobile Money, `null` pour les espèces.
  final CashAccount? account;

  final int openingBalance;
  final int inflows;
  final int outflows;

  /// Montant compté à la fermeture ; `null` tant que la caisse est ouverte.
  final int? actualBalance;

  /// Ce que le compte devrait contenir : fond + encaissements − sorties.
  int get expectedBalance => openingBalance + inflows - outflows;

  String get label => switch (kind) {
    CashLedgerKind.cash => 'Espèces',
    CashLedgerKind.mobileMoney => account?.label ?? 'Mobile Money',
  };

  CashLedger copyWith({int? inflows, int? actualBalance}) => CashLedger(
    uuid: uuid,
    kind: kind,
    account: account,
    openingBalance: openingBalance,
    inflows: inflows ?? this.inflows,
    outflows: outflows,
    actualBalance: actualBalance ?? this.actualBalance,
  );

  @override
  List<Object?> get props => <Object?>[
    uuid,
    kind,
    account,
    openingBalance,
    inflows,
    outflows,
    actualBalance,
  ];
}

/// `open` : on encaisse. `pendingApproval` : fermée par l'agent, l'agence
/// doit valider. `closed` : validée.
enum CashSessionStatus {
  open('open'),
  pendingApproval('pending_approval'),
  closed('closed');

  const CashSessionStatus(this.value);

  final String value;

  static CashSessionStatus fromValue(String? value) {
    for (final CashSessionStatus status in values) {
      if (status.value == value) return status;
    }

    return CashSessionStatus.closed;
  }
}

class CashSession extends Equatable {
  const CashSession({
    required this.uuid,
    required this.status,
    required this.businessDate,
    required this.ledgers,
    this.openedAt,
    this.submittedAt,
    this.registerLabel,
  });

  final String uuid;
  final CashSessionStatus status;

  /// Journée comptable de la session.
  final DateTime businessDate;
  final DateTime? openedAt;
  final DateTime? submittedAt;
  final String? registerLabel;
  final List<CashLedger> ledgers;

  bool get isOpen => status == CashSessionStatus.open;
  bool get isPendingApproval => status == CashSessionStatus.pendingApproval;

  /// Ouverte un jour précédent et jamais fermée : à fermer avant de vendre.
  bool isStale(DateTime now) =>
      isOpen &&
      DateTime(
        businessDate.year,
        businessDate.month,
        businessDate.day,
      ).isBefore(DateTime(now.year, now.month, now.day));

  CashLedger? get cashLedger {
    for (final CashLedger ledger in ledgers) {
      if (ledger.kind == CashLedgerKind.cash) return ledger;
    }

    return null;
  }

  List<CashAccount> get mobileMoneyAccounts => <CashAccount>[
    for (final CashLedger ledger in ledgers)
      if (ledger.kind == CashLedgerKind.mobileMoney && ledger.account != null)
        ledger.account!,
  ];

  int get totalCash => cashLedger?.expectedBalance ?? 0;

  int get totalMobileMoney => ledgers
      .where((CashLedger l) => l.kind == CashLedgerKind.mobileMoney)
      .fold(0, (int sum, CashLedger l) => sum + l.expectedBalance);

  @override
  List<Object?> get props => <Object?>[
    uuid,
    status,
    businessDate,
    openedAt,
    submittedAt,
    registerLabel,
    ledgers,
  ];
}

/// Ce que le serveur dit de la caisse de l'agent : la session en cours (ou
/// en attente de validation) et de quoi en ouvrir une.
class CashOverview extends Equatable {
  const CashOverview({
    this.session,
    this.accounts = const <CashAccount>[],
    this.registers = const <CashRegisterOption>[],
    this.canOpen = true,
    this.available = true,
  });

  /// Le serveur ne propose pas encore la caisse mobile (route inconnue) :
  /// l'app garde le paiement Mobile Money existant en attendant.
  const CashOverview.unavailable()
    : session = null,
      accounts = const <CashAccount>[],
      registers = const <CashRegisterOption>[],
      canOpen = false,
      available = false;

  final CashSession? session;

  /// Comptes Mobile Money actifs de l'agence, chacun ouvert dans la
  /// session à côté des espèces.
  final List<CashAccount> accounts;
  final List<CashRegisterOption> registers;
  final bool canOpen;

  /// `false` tant que le serveur n'a pas les routes de caisse.
  final bool available;

  @override
  List<Object?> get props => <Object?>[
    session,
    accounts,
    registers,
    canOpen,
    available,
  ];
}

/// Photo prise à l'instant par l'appareil photo — le serveur refuse une
/// photo trop ancienne, comme au guichet web.
class CashEvidence extends Equatable {
  const CashEvidence({required this.path, required this.capturedAt});

  final String path;
  final DateTime capturedAt;

  @override
  List<Object?> get props => <Object?>[path, capturedAt];
}

/// Un compte à ouvrir : son fond et la photo qui le prouve.
class CashOpeningLine extends Equatable {
  const CashOpeningLine({
    required this.kind,
    required this.openingBalance,
    required this.evidence,
    this.account,
    this.comment,
  });

  final CashLedgerKind kind;
  final CashAccount? account;
  final int openingBalance;
  final CashEvidence evidence;
  final String? comment;

  @override
  List<Object?> get props => <Object?>[
    kind,
    account,
    openingBalance,
    evidence,
    comment,
  ];
}

/// Un compte à fermer : le montant compté et la photo qui le prouve.
class CashClosingLine extends Equatable {
  const CashClosingLine({
    required this.ledgerUuid,
    required this.actualBalance,
    required this.evidence,
    this.comment,
  });

  final String ledgerUuid;
  final int actualBalance;
  final CashEvidence evidence;
  final String? comment;

  @override
  List<Object?> get props => <Object?>[
    ledgerUuid,
    actualBalance,
    evidence,
    comment,
  ];
}
