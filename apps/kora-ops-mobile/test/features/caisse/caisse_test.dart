import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/caisse/data/models/caisse_dtos.dart';
import 'package:kora_ops_mobile/features/caisse/data/repositories/caisse_demo_repository.dart';
import 'package:kora_ops_mobile/features/caisse/domain/entities/cash_session.dart';
import 'package:kora_ops_mobile/features/caisse/presentation/cubit/caisse_cubit.dart';

CashEvidence photo() =>
    CashEvidence(path: 'photo.jpg', capturedAt: DateTime(2026, 12, 13, 8));

List<CashOpeningLine> openingLines({int cash = 5000}) => <CashOpeningLine>[
  CashOpeningLine(
    kind: CashLedgerKind.cash,
    openingBalance: cash,
    evidence: photo(),
  ),
  for (final CashAccount account in CaisseDemoRepository.accounts)
    CashOpeningLine(
      kind: CashLedgerKind.mobileMoney,
      account: account,
      openingBalance: 0,
      evidence: photo(),
    ),
];

void main() {
  final DateTime today = DateTime(2026, 12, 13, 9);

  group('caisse démo', () {
    late CaisseDemoRepository repository;
    late CaisseCubit cubit;

    setUp(() {
      repository = CaisseDemoRepository(now: () => today);
      cubit = CaisseCubit(repository);
    });

    tearDown(() => cubit.close());

    test('sans caisse ouverte, on ne peut pas vendre', () async {
      await cubit.load();

      expect(cubit.state.loaded, isTrue);
      expect(cubit.state.session, isNull);
      expect(cubit.state.canSell(today), isFalse);
      expect(
        repository.recordInflow(kind: CashLedgerKind.cash, amount: 2600),
        isFalse,
      );
    });

    test(
      'ouverte : un compte espèces et un par Mobile Money, puis les ventes',
      () async {
        await cubit.load();
        expect(await cubit.open(lines: openingLines()), isTrue);

        final CashSession session = cubit.state.session!;
        expect(session.isOpen, isTrue);
        expect(session.ledgers, hasLength(3));
        expect(session.totalCash, 5000);
        expect(cubit.state.canSell(today), isTrue);

        expect(
          repository.recordInflow(kind: CashLedgerKind.cash, amount: 2600),
          isTrue,
        );
        expect(
          repository.recordInflow(
            kind: CashLedgerKind.mobileMoney,
            amount: 5200,
            accountUuid: 'demo-account-moov',
          ),
          isTrue,
        );
        await cubit.load();

        final CashSession after = cubit.state.session!;
        expect(after.totalCash, 7600);
        expect(after.totalMobileMoney, 5200);
        expect(
          after.ledgers
              .firstWhere(
                (CashLedger l) => l.account?.uuid == 'demo-account-moov',
              )
              .inflows,
          5200,
        );
      },
    );

    test('fermée : en attente de validation, on ne vend plus', () async {
      await cubit.load();
      await cubit.open(lines: openingLines());
      final CashSession open = cubit.state.session!;

      final bool closed = await cubit.closeSession(<CashClosingLine>[
        for (final CashLedger l in open.ledgers)
          CashClosingLine(
            ledgerUuid: l.uuid,
            actualBalance: l.kind == CashLedgerKind.cash ? 4500 : 0,
            evidence: photo(),
          ),
      ]);

      expect(closed, isTrue);
      final CashSession session = cubit.state.session!;
      expect(session.isPendingApproval, isTrue);
      expect(session.cashLedger!.actualBalance, 4500);
      expect(session.cashLedger!.expectedBalance, 5000);
      expect(cubit.state.canSell(today), isFalse);
    });

    test('une caisse d’un jour précédent bloque la vente', () async {
      final CaisseDemoRepository yesterday = CaisseDemoRepository(
        now: () => DateTime(2026, 12, 12, 18),
      );
      final CaisseCubit stale = CaisseCubit(yesterday);
      await stale.open(lines: openingLines());

      expect(stale.state.session!.isStale(today), isTrue);
      expect(stale.state.canSell(today), isFalse);
      await stale.close();
    });
  });

  group('plusieurs agents sur le même téléphone', () {
    String? agent = 'agent-a';
    late CaisseDemoRepository repository;
    late CaisseCubit cubit;

    setUp(() {
      agent = 'agent-a';
      repository = CaisseDemoRepository(
        now: () => today,
        currentUser: () => agent,
      );
      cubit = CaisseCubit(repository)..bindUser(agent);
    });

    tearDown(() => cubit.close());

    test('chaque agent a sa caisse, ses ventes et sa fermeture', () async {
      await cubit.load();
      await cubit.open(lines: openingLines(cash: 5000));
      repository.recordInflow(kind: CashLedgerKind.cash, amount: 6000);

      // L'agent A se déconnecte, l'agent B se connecte.
      agent = null;
      cubit.bindUser(null);
      expect(cubit.state.session, isNull);
      expect(cubit.state.loaded, isFalse);
      expect(cubit.state.canSell(today), isFalse);

      agent = 'agent-b';
      cubit.bindUser('agent-b');
      await cubit.load();
      expect(cubit.state.session, isNull, reason: 'B n’a pas ouvert');
      expect(
        repository.recordInflow(kind: CashLedgerKind.cash, amount: 2000),
        isFalse,
        reason: 'B ne peut pas encaisser sur la caisse de A',
      );

      await cubit.open(lines: openingLines(cash: 1000));
      repository.recordInflow(kind: CashLedgerKind.cash, amount: 2000);
      await cubit.load();
      expect(cubit.state.session!.totalCash, 3000);
      expect(await cubit.closeSession(const <CashClosingLine>[]), isTrue);

      // A revient : sa caisse est intacte, toujours ouverte.
      agent = 'agent-a';
      cubit.bindUser('agent-a');
      await cubit.load();
      expect(cubit.state.session!.isOpen, isTrue);
      expect(cubit.state.session!.totalCash, 11000);
    });

    test('une réponse demandée pour l’agent précédent est ignorée', () async {
      await cubit.load();
      await cubit.open(lines: openingLines());

      final Future<void> pending = cubit.load();
      agent = 'agent-b';
      cubit.bindUser('agent-b');
      await pending;

      expect(cubit.state.session, isNull);
      expect(cubit.state.loaded, isFalse);
    });

    test('le même agent qui se reconnecte garde son état', () async {
      await cubit.load();
      await cubit.open(lines: openingLines());

      cubit.bindUser('agent-a');

      expect(cubit.state.session!.isOpen, isTrue);
    });
  });

  group('lecture du contrat (ops/cash/context + ops/cash/session)', () {
    Map<String, dynamic> context({
      bool enabled = true,
      bool canOpen = true,
    }) => <String, dynamic>{
      'data': <String, dynamic>{
        'channel': 'counter',
        'registers': <Map<String, dynamic>>[
          <String, dynamic>{'uuid': 'r-1', 'code': 'G1', 'label': 'Guichet 1'},
        ],
        'accounts': <Map<String, dynamic>>[
          <String, dynamic>{
            'uuid': 'a-mtn',
            'network': 'mtn_momo',
            'label': 'MTN agence',
            'accountIdentifier': '••••0112',
          },
        ],
        'enabled': enabled,
        'canOpen': canOpen,
      },
    };

    test('la session, ses comptes et les comptes de l’agence', () {
      final CashOverview overview = CaisseDtos.overview(
        context: context(canOpen: false),
        session: <String, dynamic>{
          'data': <String, dynamic>{
            'uuid': 's-1',
            'status': 'open',
            'businessDate': '2026-12-13',
            'openedAt': '2026-12-13T07:30:00Z',
            'cashRegister': <String, dynamic>{'label': 'Guichet 1'},
            'ledgers': <Map<String, dynamic>>[
              <String, dynamic>{
                'uuid': 'l-cash',
                'kind': 'cash',
                'openingBalance': 5000,
                'inflows': 2600,
                'outflows': 0,
              },
              <String, dynamic>{
                'uuid': 'l-mtn',
                'kind': 'mobile_money',
                'openingBalance': 0,
                'inflows': 5200,
                'account': <String, dynamic>{
                  'uuid': 'a-mtn',
                  'network': 'mtn_momo',
                  'label': 'MTN agence',
                  'accountIdentifier': '••••0112',
                },
              },
              <String, dynamic>{'uuid': 'x', 'kind': 'card'},
            ],
          },
        },
      );

      final CashSession session = overview.session!;
      expect(session.isOpen, isTrue);
      expect(session.registerLabel, 'Guichet 1');
      // Un compte d'un type inconnu est ignoré.
      expect(session.ledgers, hasLength(2));
      expect(session.totalCash, 7600);
      expect(session.mobileMoneyAccounts.single.uuid, 'a-mtn');
      expect(session.mobileMoneyAccounts.single.maskedIdentifier, '••••0112');
      expect(overview.accounts.single.network, 'mtn_momo');
      expect(overview.registers.single.uuid, 'r-1');
      expect(overview.available, isTrue);
    });

    test('aucune session : la caisse est à ouvrir', () {
      final CashOverview overview = CaisseDtos.overview(
        context: context(),
        session: <String, dynamic>{'data': null},
      );

      expect(overview.session, isNull);
      expect(overview.canOpen, isTrue);
    });

    test('ouverture refusée par le serveur', () {
      final CashOverview overview = CaisseDtos.overview(
        context: context(canOpen: false),
        session: <String, dynamic>{'data': null},
      );

      expect(overview.canOpen, isFalse);
    });

    test('vente guichet du terminal coupée : caisse indisponible', () {
      final CashOverview overview = CaisseDtos.overview(
        context: context(enabled: false),
        session: <String, dynamic>{'data': null},
      );

      expect(overview.available, isFalse);
      expect(overview.canOpen, isFalse);
    });
  });
}
