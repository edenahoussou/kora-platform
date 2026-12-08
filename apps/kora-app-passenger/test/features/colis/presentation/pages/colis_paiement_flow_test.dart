// Le règlement d'une expédition — écrans 08 et 09 de la maquette.
//
// Ce que ces tests tiennent : les encaisseurs sont ceux du billet, le
// chemin dépend de celui qu'on touche, aucun débit n'est déclenché, et
// la référence officielle naît au paiement — jamais avant.

import 'dart:async';

import 'package:dartz/dartz.dart';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:kora_app_passenger/core/di/injector.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/core/router/app_router.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_document_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_draft_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_parcel_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_payment_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_tracking_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_checkout_args.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_gateway_page.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_momo_page.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_payment_page.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_pending_page.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_receipt_page.dart';
import 'package:kora_app_passenger/features/payment/domain/entities/payment_attempt.dart';
import 'package:kora_app_passenger/features/payment/domain/entities/payment_catalog.dart';
import 'package:kora_app_passenger/features/payment/presentation/widgets/operator_tile.dart';

/// Le dossier tel que le serveur le rendrait au pré-enregistrement :
/// un identifiant, un état, et toujours pas de référence.
const _filed = ColisParcel(
  uuid: '00000000-0000-4000-8000-000000000001',
  status: 'preregistered',
  weightGrams: 3000,
  declaredGrams: 3000,
  inspectionState: 'pending_inspection',
);

/// Le catalogue tel que le serveur le publie pour cet envoi : deux
/// encaisseurs Mobile Money, ceux-là mêmes qui encaissent un billet.
const _catalog = PaymentCatalog(
  country: 'BJ',
  currency: 'XOF',
  methods: [
    PaymentMethod(
      code: 'mobile_money',
      label: 'Mobile Money',
      enabled: true,
      providers: [
        // `interaction` décide de l'écran suivant : FedaPay pousse la
        // demande sur le téléphone et réclame donc l'opérateur et le
        // numéro d'avance, KKiaPay encaisse dans sa propre feuille et
        // ne demande rien.
        PaymentProvider(
          code: 'fedapay',
          label: 'FedaPay',
          enabled: true,
          networks: ['mtn_momo', 'moov_flooz'],
          interaction: 'push',
        ),
        PaymentProvider(
          code: 'kkiapay',
          label: 'KKiaPay',
          enabled: true,
          interaction: 'sdk_widget',
        ),
        // Un encaisseur qui ne sert qu'un réseau : le toucher, c'est
        // déjà choisir l'opérateur.
        PaymentProvider(
          code: 'mtn_momo',
          label: 'MTN MoMo',
          enabled: true,
          networks: ['mtn_momo'],
          interaction: 'push',
        ),
      ],
    ),
  ],
);

/// Le paiement tel que le serveur l'ouvre : un identifiant, et rien de
/// conclu. C'est lui, et lui seul, qui dira plus tard que c'est payé.
const _opened = PaymentAttempt(
  id: '00000000-0000-4000-8000-0000000000a1',
  status: PaymentAttemptStatus.pending,
);

/// Le même paiement, une fois l'encaisseur revenu.
const _settled = PaymentAttempt(
  id: '00000000-0000-4000-8000-0000000000a1',
  status: PaymentAttemptStatus.confirmed,
);

/// Le colis tel que le serveur le rend une fois payé : c'est là, et
/// nulle part ailleurs, que naît la référence officielle.
const _paid = ColisParcel(
  uuid: '00000000-0000-4000-8000-000000000001',
  reference: 'KC-20261207-00042',
  status: 'paid',
  weightGrams: 3400,
  declaredGrams: 3000,
  inspectionState: 'weighed',
);

/// Le dépôt Colis, réduit à ce que le règlement lui demande.
class _ColisPayments implements ColisRepository {
  const _ColisPayments();

  @override
  Future<Either<Failure, PaymentCatalog>> paymentMethods(String parcelUuid) =>
      Future.value(const Right(_catalog));

  /// Le serveur accepte la demande et rend un paiement en vol. Aucune
  /// fenêtre à ouvrir : l'encaisseur pousse sa demande lui-même, et
  /// l'app n'a plus qu'à attendre.
  @override
  Future<Either<Failure, PaymentAttempt>> pay({
    required String parcelUuid,
    required String method,
    required int amount,
    required String idempotencyKey,
    String? provider,
    String? network,
    String? payerPhone,
    int? walletAmount,
    int? pointsAmount,
  }) => Future.value(const Right(_opened));

  /// La relecture automatique de l'écran d'attente : l'encaisseur a
  /// conclu.
  @override
  Future<Either<Failure, PaymentAttempt>> paymentStatus({
    required String parcelUuid,
    required String paymentUuid,
  }) => Future.value(const Right(_settled));

  @override
  Future<Either<Failure, ColisParcel>> parcel(String uuid) =>
      Future.value(const Right(_paid));

  /// Les autres appels ne sont pas joués ici : le reste du parcours a
  /// ses propres tests, et une valeur plausible masquerait un appel
  /// qu'on n'attendait pas.
  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

void main() {
  late ColisDraftCubit draft;

  setUpAll(AppLocalization.preloadAll);

  setUp(() {
    draft = ColisDraftCubit()
      ..start(senderName: 'Koffi MENSAH', senderPhone: '+229 97 12 34 45')
      ..chooseOrigin('ctn-gare-centrale')
      ..chooseDestination('pkx-gare-nord')
      ..describe('2 pagnes')
      ..setRecipient(name: 'Amina KOTO', phone: '0195000088')
      ..preregistered(_filed)
      // Le montant se fige à la pesée : sans elle, l'écran encaisserait
      // une déclaration.
      ..confirmWeight(3.4);

    const repository = _ColisPayments();
    getIt
      ..registerFactory<ColisPaymentCubit>(() => ColisPaymentCubit(repository))
      ..registerFactory<ColisParcelCubit>(() => ColisParcelCubit(repository))
      ..registerFactory<ColisDocumentCubit>(
        () => ColisDocumentCubit(repository),
      )
      // Le reçu tient son suivi prêt : « Suivre l'acheminement » va
      // chercher le vrai, au lieu d'ouvrir la simulation.
      ..registerFactory<ColisTrackingCubit>(
        () => ColisTrackingCubit(repository),
      );
  });

  tearDown(() async {
    await draft.close();
    await getIt.reset();
  });

  Widget wrap(Widget child) =>
      BlocProvider<ColisDraftCubit>.value(value: draft, child: child);

  Future<GoRouter> pumpFlow(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 2600 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    ColisCheckoutArgs? argsOf(GoRouterState state) =>
        state.extra as ColisCheckoutArgs?;

    final router = GoRouter(
      initialLocation: AppRouter.colisPaymentPath,
      routes: [
        GoRoute(
          path: AppRouter.colisPaymentPath,
          builder: (context, state) => wrap(const ColisPaymentPage()),
        ),
        GoRoute(
          path: AppRouter.colisMomoPath,
          builder: (context, state) => wrap(ColisMomoPage(args: argsOf(state))),
        ),
        GoRoute(
          path: AppRouter.colisGatewayPath,
          builder: (context, state) =>
              wrap(ColisGatewayPage(isCard: false, args: argsOf(state))),
        ),
        GoRoute(
          path: AppRouter.colisCardPath,
          builder: (context, state) =>
              wrap(ColisGatewayPage(isCard: true, args: argsOf(state))),
        ),
        GoRoute(
          path: AppRouter.colisPendingPath,
          builder: (context, state) =>
              wrap(ColisPendingPage(args: argsOf(state))),
        ),
        GoRoute(
          path: AppRouter.colisReceiptPath,
          builder: (context, state) => wrap(const ColisReceiptPage()),
        ),
        GoRoute(
          path: '/colis',
          builder: (context, state) => const Scaffold(body: Text('accueil')),
        ),
      ],
    );
    addTearDown(router.dispose);

    await tester.pumpWidget(
      MaterialApp.router(
        theme: AppTheme.light,
        locale: const Locale('fr', 'FR'),
        supportedLocales: const [Locale('fr', 'FR')],
        localizationsDelegates: const [
          AppLocalization.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        routerConfig: router,
      ),
    );
    await tester.pumpAndSettle();

    return router;
  }

  /// Laisse la transition se jouer sans attendre l'arrêt des
  /// animations : l'écran d'attente anime une barre indéterminée, et
  /// `pumpAndSettle` l'attendrait indéfiniment.
  Future<void> settle(WidgetTester tester) async {
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));
  }

  /// Le montant dû, séparateur de milliers insécable compris.
  ///
  /// Il vaut le total entier : le solde KORA n'est plus déduit tant
  /// que le vrai compte n'est pas lu, et une part portée au Wallet
  /// était jusqu'ici un chiffre inventé.
  const due = '1 800 FCFA';

  /// Le bouton de règlement, quel que soit l'écran qui le porte.
  ///
  /// Il porte le montant groupé comme le reste de l'app : « Payer
  /// 1 800 FCFA », et non « Payer 1800 FCFA ».
  Finder payCta() => find.widgetWithText(KoraButton, 'Payer $due');

  /// Ouvrir l'écran d'un encaisseur.
  ///
  /// La carte y mène directement, comme sur « Comment souhaitez-vous
  /// payer ? » du parcours billet : le choix ne se coche plus, et le
  /// bouton de confirmation qui suivait faisait doublon avec la carte
  /// qu'on venait de toucher.

  /// Choisir un encaisseur : la maquette fait cocher, puis confirmer —
  /// l'appui sur la carte ne quitte plus l'écran à lui seul.
  Future<void> choose(WidgetTester tester, String gateway) async {
    await tester.tap(find.text(gateway));
    await tester.pumpAndSettle();
  }

  testWidgets('les encaisseurs sont ceux d’un billet', (tester) async {
    // Le colis se réglait par une liste d'opérateurs qui n'existait que
    // là : MTN, Moov, carte. Le passager a déjà payé un voyage par
    // FedaPay ou KKiaPay, et deux listes pour un même geste lui font
    // croire à deux paiements.
    await pumpFlow(tester);

    expect(find.text('FedaPay'), findsOneWidget);
    expect(find.text('KKiaPay'), findsOneWidget);
    // La carte bancaire ne se propose pas pour une expédition : le
    // règlement se fait en Mobile Money.
    expect(find.text('Carte bancaire'), findsNothing);

    // Rien ne s'encaisse sur cet écran : la carte emmène vers celui de
    // l'encaisseur, et c'est là que « Payer » apparaît.
    expect(payCta(), findsNothing);
  });

  testWidgets('FedaPay réclame l’opérateur et le numéro', (tester) async {
    // FedaPay pousse la demande sur le téléphone : sans le réseau ni le
    // numéro, il n'a personne à appeler.
    await pumpFlow(tester);

    await choose(tester, 'FedaPay');

    expect(find.text('Choisissez votre opérateur'), findsOneWidget);
    expect(tester.widget<KoraButton>(payCta()).onPressed, isNull);

    // La vignette de l'écran FedaPay, et non la carte « MTN MoMo » du
    // catalogue restée sous elle : le serveur sert aussi cet
    // encaisseur-là, qui porte le même nom que le réseau.
    await tester.tap(
      find.descendant(
        of: find.byType(OperatorTile),
        matching: find.text('MTN MoMo'),
      ),
    );
    await tester.pumpAndSettle();
    // L'opérateur seul ne suffit pas.
    expect(tester.widget<KoraButton>(payCta()).onPressed, isNull);

    await tester.enterText(find.byType(TextField).last, '0152235689');
    await tester.pumpAndSettle();
    expect(tester.widget<KoraButton>(payCta()).onPressed, isNotNull);
  });

  testWidgets('un encaisseur à réseau unique ne refait pas choisir', (
    tester,
  ) async {
    // Toucher « MTN MoMo » **est** le choix de l'opérateur : l'écran
    // suivant reposait la question, et laissait même désigner Moov ou
    // Celtiis, que cet encaisseur-là ne débite pas.
    await pumpFlow(tester);

    await choose(tester, 'MTN MoMo');

    expect(find.text('Choisissez votre opérateur'), findsNothing);
    expect(find.byType(OperatorTile), findsNothing);
    // L'opérateur se rappelle, il ne se redemande pas.
    expect(find.text('OPÉRATEUR RETENU'), findsOneWidget);

    // Le réseau étant déjà connu, le numéro suffit à rendre le bouton
    // vivant — là où il fallait auparavant cocher d'abord.
    expect(tester.widget<KoraButton>(payCta()).onPressed, isNull);
    await tester.enterText(find.byType(TextField).last, '0152235689');
    await tester.pumpAndSettle();
    expect(tester.widget<KoraButton>(payCta()).onPressed, isNotNull);
  });

  testWidgets('KKiaPay encaisse dans sa feuille, sans rien demander', (
    tester,
  ) async {
    // Rien n'est saisi ici, et c'est volontaire : la feuille du
    // prestataire recueille elle-même le numéro.
    await pumpFlow(tester);

    await choose(tester, 'KKiaPay');

    expect(find.text('Choisissez votre opérateur'), findsNothing);
    expect(find.byType(TextField), findsNothing);
    expect(tester.widget<KoraButton>(payCta()).onPressed, isNotNull);
  });

  testWidgets('l’écran carte ne saisit aucun numéro', (tester) async {
    // Aucun numéro de carte ne transite par nos écrans : les
    // obligations PCI-DSS y entreraient avec lui.
    //
    // L'écran ne s'atteint plus depuis la liste — la carte n'y figure
    // plus — mais il reste servi par le routeur, et ce qu'il garantit
    // vaut toujours d'être tenu.
    final router = await pumpFlow(tester);

    unawaited(
      router.push(
        AppRouter.colisCardPath,
        extra: const ColisCheckoutArgs(
          gatewayId: 'card',
          due: 800,
          walletApplied: 1000,
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('Paiement par carte'), findsOneWidget);
    expect(find.byType(TextField), findsNothing);
  });

  testWidgets('la référence officielle naît au paiement, pas avant', (
    tester,
  ) async {
    await pumpFlow(tester);

    await choose(tester, 'KKiaPay');
    expect(draft.state.reference, isNull);

    await tester.tap(payCta());
    // `pumpAndSettle` n'en finirait pas : le médaillon d'attente porte
    // une barre de progression indéterminée, qui tourne sans fin.
    await settle(tester);

    // Le paiement est ouvert, pas conclu : l'app attend l'encaisseur,
    // et n'a toujours aucune référence à montrer.
    expect(find.text('Paiement en attente de confirmation…'), findsOneWidget);
    expect(draft.state.reference, isNull);

    // La relecture automatique, au rythme que l'écran s'est donné. Ce
    // n'est pas l'app qui décide que c'est payé : elle relit, et c'est
    // le serveur qui conclut.
    await tester.pump(const Duration(seconds: 11));
    await settle(tester);

    expect(find.text('Paiement confirmé'), findsOneWidget);
    // La référence vient du colis relu, jamais d'un tirage local.
    expect(draft.state.reference, _paid.reference);
  });
}
