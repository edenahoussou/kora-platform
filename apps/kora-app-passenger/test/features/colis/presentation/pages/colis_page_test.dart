// L'accueil de l'onglet Colis — écran 01 de la maquette KORA Colis.
//
// « Envois en cours » affichait une carte figée : un colis de
// démonstration, son trajet et sa frise en trois étapes, les mêmes pour
// tout le monde. Ces tests tiennent la règle qui l'a remplacée — la
// carte vient de `GET parcels`, et quand le serveur ne répond pas,
// l'écran le dit au lieu d'inventer un envoi.

import 'package:dartz/dartz.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/di/injector.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_shipments_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_tracking_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_page.dart';
import 'package:kora_app_passenger/features/colis/presentation/widgets/colis_shipment_card.dart';

/// Le serveur de ces tests : il rend la liste des envois, et rien
/// d'autre.
///
/// `noSuchMethod` couvre les quatorze autres méthodes du contrat et fait
/// échouer bruyamment le jour où l'accueil se mettrait à en appeler une
/// — le suivi rapide, par exemple, qui n'est joué que sur demande.
class _Server implements ColisRepository {
  _Server([this.held = const []]);

  final List<ColisParcel> held;

  @override
  Future<Either<Failure, List<ColisParcel>>> parcels() async => Right(held);

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

/// Un envoi en route, tel que `GET parcels` le rend.
const _inTransit = ColisParcel(
  uuid: '00000000-0000-4000-8000-000000000010',
  status: 'in_transit',
  weightGrams: 5200,
  declaredGrams: 5000,
  inspectionState: 'accepted',
  origin: 'Cotonou',
  destination: 'Parakou',
  reference: 'KC-20261206-00042',
  senderName: 'Kévine NASSARA',
  recipientName: 'Adjo HOUNKPATIN',
);

void main() {
  setUpAll(AppLocalization.preloadAll);

  tearDown(getIt.reset);

  void register(ColisRepository server) {
    getIt
      ..registerFactory<ColisTrackingCubit>(() => ColisTrackingCubit(server))
      ..registerFactory<ColisShipmentsCubit>(() => ColisShipmentsCubit(server));
  }

  Future<void> pumpColis(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 1800 * 3);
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
        // Le point qui bat devant l'état d'un envoi tourne sans fin :
        // sans ce drapeau, `pumpAndSettle` attendrait qu'il s'arrête.
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context).copyWith(disableAnimations: true),
          child: child!,
        ),
        home: const ColisPage(),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('l’accueil ouvre sur l’envoi et le suivi', (tester) async {
    register(_Server());
    await pumpColis(tester);

    expect(find.text('Colis'), findsOneWidget);
    expect(find.text('Suivi rapide'), findsOneWidget);
    // L'action dorée de l'écran : le parcours d'envoi commence là.
    expect(find.text('Nouvel envoi'), findsOneWidget);
    // Le périmètre du ticket s'arrête au dépôt au hub : promettre une
    // collecte ou une livraison à domicile engagerait une phase qui
    // n'est pas ouverte.
    expect(find.textContaining('Dépôt au hub'), findsOneWidget);
    expect(find.textContaining('livraison'), findsNothing);
  });

  testWidgets('l’envoi en cours vient du serveur', (tester) async {
    register(_Server(const [_inTransit]));
    await pumpColis(tester);

    expect(find.text('Envois en cours (1)'), findsOneWidget);
    expect(find.text('KC-20261206-00042'), findsOneWidget);
    expect(find.text('Cotonou → Parakou'), findsOneWidget);
    // Le poids est celui que la balance du guichet a retenu.
    expect(find.textContaining('5.2'), findsOneWidget);
  });

  testWidgets('sans envoi, l’écran le dit au lieu d’en inventer un', (
    tester,
  ) async {
    register(_Server());
    await pumpColis(tester);

    expect(find.text('Envois en cours (0)'), findsOneWidget);
    expect(find.text('Aucun envoi en cours'), findsOneWidget);
    // La carte de démonstration qui s'affichait ici portait une
    // référence, un trajet et une frise que personne n'avait déposés.
    //
    // On compte les cartes et non les « KC- » : l'exemple du champ de
    // suivi rapide en porte un, et il est à sa place.
    expect(find.byType(ColisShipmentCard), findsNothing);
  });

  testWidgets('la liste refusée par le serveur ne devient pas une carte', (
    tester,
  ) async {
    final failing = _FailingServer();
    getIt
      ..registerFactory<ColisTrackingCubit>(() => ColisTrackingCubit(failing))
      ..registerFactory<ColisShipmentsCubit>(
        () => ColisShipmentsCubit(failing),
      );

    await pumpColis(tester);

    expect(find.text('Envois indisponibles'), findsOneWidget);
    expect(find.byType(ColisShipmentCard), findsNothing);
  });

  testWidgets('la référence se copie telle qu’elle se dicte', (tester) async {
    final copied = <String>[];
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied.add((call.arguments as Map)['text'] as String);
        }
        return null;
      },
    );
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        SystemChannels.platform,
        null,
      ),
    );

    register(_Server(const [_inTransit]));
    await pumpColis(tester);
    await tester.tap(find.byIcon(Icons.copy_rounded));
    await tester.pumpAndSettle();

    expect(copied, ['KC-20261206-00042']);
    expect(find.text('Référence copiée'), findsOneWidget);

    // Le toast s'efface tout seul : sans l'attendre, son minuteur reste
    // en vol et le test échoue sur un timer en suspens.
    await tester.pump(const Duration(seconds: 3));
    await tester.pumpAndSettle();
  });
}

/// Un serveur qui refuse la liste : la panne doit se voir, pas se
/// combler.
class _FailingServer implements ColisRepository {
  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('Envois indisponibles pour le moment.')),
      );
}
