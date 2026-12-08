import 'package:dartz/dartz.dart';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/di/injector.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_draft_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_payment_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_checkout_args.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_momo_page.dart';
import 'package:kora_app_passenger/features/payment/presentation/widgets/operator_tile.dart';

/// Les neuf réseaux que le serveur annonce aujourd'hui pour FedaPay :
/// `networksFor('fedapay')` rend tous les cas de l'enum, donc les trois
/// pays desservis d'un coup (voir MEZ-195).
const _fedapayNetworks = [
  'mtn_momo',
  'moov_flooz',
  'celtiis_cash',
  'mtn_momo_ci',
  'moov_flooz_ci',
  'wave_ci',
  'orange_money_ci',
  'moov_flooz_tg',
  'tmoney_tg',
];

class _Payments implements ColisRepository {
  const _Payments();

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
    draft = ColisDraftCubit();
    getIt.registerFactory<ColisPaymentCubit>(
      () => ColisPaymentCubit(const _Payments()),
    );
  });

  tearDown(() async {
    await draft.close();
    await getIt.reset();
  });

  Future<void> pump(WidgetTester tester, List<String> networks) async {
    tester.view.physicalSize = const Size(390 * 3, 2600 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        locale: const Locale('fr', 'FR'),
        supportedLocales: const [Locale('fr', 'FR')],
        localizationsDelegates: const [
          AppLocalization.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: BlocProvider<ColisDraftCubit>.value(
          value: draft,
          child: ColisMomoPage(
            args: ColisCheckoutArgs(
              gatewayId: 'fedapay',
              due: 1500,
              networks: networks,
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('chaque marque n’a qu’une vignette', (tester) async {
    // Les neuf réseaux du serveur portent trois Moov et deux MTN : pris
    // tels quels, ils donnaient une grille où la même marque revenait
    // sans rien pour la distinguer, et le payeur tirait au sort.
    await pump(tester, _fedapayNetworks);

    expect(find.byType(OperatorTile), findsNWidgets(6));

    for (final brand in const [
      'MTN MoMo',
      'Moov Flooz',
      'Celtiis Cash',
      'Wave',
      'Orange Money',
      'T-Money',
    ]) {
      expect(
        find.descendant(
          of: find.byType(OperatorTile),
          matching: find.text(brand),
        ),
        findsOneWidget,
        reason: '$brand doit apparaître une seule fois',
      );
    }
  });

  testWidgets('une marque étrangère accorde l’indicatif', (tester) async {
    // Wave est ivoirien : le choisir sous l'indicatif béninois ne menait
    // nulle part — le serveur refuse en 422 tout réseau dont le pays
    // diffère de celui du hub de départ.
    await pump(tester, _fedapayNetworks);

    expect(find.textContaining('+229'), findsOneWidget);

    await tester.tap(
      find.descendant(
        of: find.byType(OperatorTile),
        matching: find.text('Wave'),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.textContaining('+225'), findsOneWidget);
    expect(find.textContaining('+229'), findsNothing);
  });

  testWidgets('une marque servie ici garde l’indicatif', (tester) async {
    // MTN est annoncé au Bénin : rien à corriger, et changer l'indicatif
    // sous les doigts du payeur serait pire que le laisser.
    await pump(tester, _fedapayNetworks);

    await tester.tap(
      find.descendant(
        of: find.byType(OperatorTile),
        matching: find.text('MTN MoMo'),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.textContaining('+229'), findsOneWidget);
  });

  testWidgets('un encaisseur à marque unique ne fait rien choisir', (
    tester,
  ) async {
    // MTN MoMo en direct : une seule marque, donc plus de grille — même
    // si le serveur l'annonçait sur plusieurs pays.
    await pump(tester, const ['mtn_momo', 'mtn_momo_ci']);

    expect(find.byType(OperatorTile), findsNothing);
    expect(find.text('OPÉRATEUR RETENU'), findsOneWidget);
  });
}
